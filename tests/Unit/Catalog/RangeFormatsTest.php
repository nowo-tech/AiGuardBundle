<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Catalog;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\PlausibilityGate;
use Nowo\AiGuardBundle\Application\Catalog\RangesParser;
use Nowo\AiGuardBundle\Application\Catalog\TomlSubsetReader;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Infrastructure\Catalog\PackageCatalogData;
use Nowo\AiGuardBundle\Tests\Support\FakeFetcher;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRangesStore;
use Nowo\AiGuardBundle\Tests\Support\InMemoryStateStore;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_map;
use function implode;
use function str_repeat;

/**
 * 0.2.1 S6: the `sail_toml` and `cidr_text` range formats (strict TOML subset, exhaustive services only, caps), their
 * opt-in through `catalog.formats`, and the sync reading them.
 */
final class RangeFormatsTest extends TestCase
{
    /** A SAIL document like the vendors publish (two sets, two services). */
    private const SAIL = <<<'TOML'
        schema        = "draft-kelley-webbotauth-sail-00"
        modified      = 2026-12-20T05:15:13Z
        expires_after = 3600  # seconds

        [[prefix_sets]]
        name          = "agentic"
        # exclusive means all traffic from these ranges is documented here.
        exclusive     = true
        ipv4_prefixes = [
          "192.0.2.10",
          "192.0.2.11", # a comment inside the list
        ]
        ipv6_prefixes = [
          "2001:db8:5::/48",
        ]

        [[prefix_sets]]
        name          = 'crawling'
        exclusive     = false
        ipv4_prefixes = ["198.51.100.0/24"]
        ipv6_prefixes = []

        [[services]]
        name        = "Agent-X"
        exhaustive  = true
        prefix_sets = ["agentic"]

        [[services]]
        name        = "Crawler-X"
        exhaustive  = false
        prefix_sets = ["agentic", "crawling"]

        [meta]
        note = "a \"quoted\" \\ text\twith\nescapes"
        nested = [[1, 2], [3]]
        TOML;

    #[Test]
    public function sailReadsTheSetsOfTheExhaustiveServiceNamedLikeTheEntry(): void
    {
        $ranges = (new RangesParser())->parse(self::SAIL, RangeSource::SAIL_TOML, ['agent-x']);
        self::assertSame(3, $ranges->count());
        self::assertTrue($ranges->contains('192.0.2.11'));
        self::assertTrue($ranges->contains('2001:db8:5::1'));
        self::assertFalse($ranges->contains('198.51.100.7'));
    }

    #[Test]
    public function sailWithoutServicesOrTokensIsRefused(): void
    {
        $plain = "[[prefix_sets]]\nname = \"a\"\nprefixes = [\"192.0.2.0/24\"]\n[[prefix_sets]]\nname = \"b\"\nipv4_prefixes = [\"198.51.100.0/24\"]";
        foreach ([[$plain, ['Agent-X']], [self::SAIL, []]] as [$body, $tokens]) {
            try {
                (new RangesParser())->parse($body, RangeSource::SAIL_TOML, $tokens);
                self::fail('A document that names no exhaustive service for the entry was accepted.');
            } catch (CatalogException $exception) {
                self::assertSame('The SAIL document names no exhaustive service for this entry.', $exception->getMessage());
            }
        }
        self::assertSame(2, (new RangesParser())->parse($plain . "\n[[services]]\nname = \"Agent-X\"\nexhaustive = true\nprefix_sets = [\"a\", \"b\"]", RangeSource::SAIL_TOML, ['agent-x'])->count());
    }

    #[Test]
    public function sailRefusesANonExhaustiveOrUnknownService(): void
    {
        $this->expectExceptionObject(new CatalogException('RANGES_INVALID', 'The SAIL document names no exhaustive service for this entry.'));
        (new RangesParser())->parse(self::SAIL, RangeSource::SAIL_TOML, ['Crawler-X', 'Unknown']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function badSail(): iterable
    {
        yield 'no prefix sets' => ['schema = "x"'];
        yield 'prefix list not a list' => ["[[prefix_sets]]\nname = \"a\"\nprefixes = \"192.0.2.0/24\""];
        yield 'prefix not a string' => ["[[prefix_sets]]\nname = \"a\"\nprefixes = [1]"];
        yield 'set name not a string' => ["[[prefix_sets]]\nname = 1\nprefixes = []"];
        yield 'duplicate set name' => ["[[prefix_sets]]\nname = \"a\"\n[[prefix_sets]]\nname = \"a\""];
        yield 'service without name' => ["[[prefix_sets]]\nname = \"a\"\n[[services]]\nprefix_sets = [\"a\"]"];
        yield 'service with unknown set' => ["[[prefix_sets]]\nname = \"a\"\n[[services]]\nname = \"Agent-X\"\nexhaustive = true\nprefix_sets = [\"b\"]"];
        yield 'service set not a string' => ["[[prefix_sets]]\nname = \"a\"\n[[services]]\nname = \"Agent-X\"\nexhaustive = true\nprefix_sets = [1]"];
        yield 'invalid network' => ["[[prefix_sets]]\nname = \"a\"\nprefixes = [\"192.0.2.0/99\"]\n[[services]]\nname = \"Agent-X\"\nexhaustive = true\nprefix_sets = [\"a\"]"];
    }

    #[Test]
    #[DataProvider('badSail')]
    public function sailRefusesAnUnexpectedShape(string $body): void
    {
        $this->expectException(CatalogException::class);
        (new RangesParser())->parse($body, RangeSource::SAIL_TOML, ['Agent-X']);
    }

    #[Test]
    public function sailIsCappedLikeTheOtherFormats(): void
    {
        $body = "[[prefix_sets]]\nname = \"a\"\nprefixes = [\"192.0.2.1\", \"192.0.2.2\", \"192.0.2.3\"]\n[[services]]\nname = \"Agent-X\"\nexhaustive = true\nprefix_sets = [\"a\"]";
        $this->expectExceptionObject(new CatalogException('RANGES_INVALID', 'The SAIL document lists more networks than allowed.'));
        (new RangesParser(2))->parse($body, RangeSource::SAIL_TOML, ['Agent-X']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function outsideTheSubset(): iterable
    {
        yield 'inline table' => ['a = {b = 1}'];
        yield 'multi-line string' => ['a = """x"""'];
        yield 'unterminated string' => ['a = "x'];
        yield 'string over two lines' => ["a = \"x\ny\""];
        yield 'unknown escape' => ['a = "\\u0041"'];
        yield 'escape at the end' => ['a = "\\'];
        yield 'duplicate key' => ["a = 1\na = 2"];
        yield 'dotted key' => ['a.b = 1'];
        yield 'missing equals' => ['a 1'];
        yield 'bad key' => ['@ = 1'];
        yield 'no value' => ['a ='];
        yield 'two values on a line' => ['a = 1 2'];
        yield 'array too deep' => ['a = [[[1]]]'];
        yield 'array without comma' => ['a = [1 2]'];
        yield 'unterminated array' => ['a = [1,'];
        yield 'bad table header' => ['[a b]'];
        yield 'unterminated table header' => ['[[a'];
        yield 'digit-only table name (fuzzer case ZNW-L1)' => ["[123]\na = 1"];
        yield 'digit-only array of tables name' => ["[[ 7 ]]\nb = 2"];
    }

    #[Test]
    #[DataProvider('outsideTheSubset')]
    public function theTomlReaderRefusesAnythingOutsideTheSubset(string $body): void
    {
        $this->expectExceptionObject(new CatalogException('RANGES_INVALID', 'The SAIL document is not in the accepted TOML subset.'));
        (new TomlSubsetReader())->read($body);
    }

    #[Test]
    public function theTomlReaderKeepsOnlyArraysOfTables(): void
    {
        $tables = (new TomlSubsetReader())->read("top = true\n\"quoted key\" = 'x'\n[plain]\nb = -12\n[[ a.b ]]\nc = false\nd = 1.5\ne = 2026-12-20\n[[a.b]]\n# only a comment\n\r\n");
        self::assertSame(['a.b' => [['c' => false, 'd' => '1.5', 'e' => '2026-12-20'], []]], $tables);
        self::assertSame([], (new TomlSubsetReader())->read(''));
        self::assertSame(['x' => [['k' => 1]]], (new TomlSubsetReader())->read("[[x]]\nk = 1 # trailing comment"));
    }

    #[Test]
    public function cidrTextReadsOneNetworkPerLine(): void
    {
        $ranges = (new RangesParser())->parse("# vendor list\n192.0.2.0/24\r\n\n  2001:db8::/32  # v6\n198.51.100.7\n", RangeSource::CIDR_TEXT);
        self::assertSame(3, $ranges->count());
        self::assertTrue($ranges->contains('198.51.100.7'));
    }

    #[Test]
    public function cidrTextIsStrictAndCapped(): void
    {
        try {
            (new RangesParser())->parse("192.0.2.0/24\nnot a network\n", RangeSource::CIDR_TEXT);
            self::fail('An invalid line was accepted.');
        } catch (CatalogException $exception) {
            self::assertSame('RANGES_INVALID', $exception->errorCode());
        }
        $this->expectExceptionObject(new CatalogException('RANGES_INVALID', 'The ranges file lists more networks than allowed.'));
        (new RangesParser(2))->parse(implode("\n", ['192.0.2.1', '192.0.2.2', '192.0.2.3']), RangeSource::CIDR_TEXT);
    }

    #[Test]
    public function everyFormatIsCappedInSizeAndUnknownFormatsAreRefused(): void
    {
        try {
            (new RangesParser())->parse(str_repeat('#', RangesParser::MAX_BYTES + 1), RangeSource::CIDR_TEXT);
            self::fail('An oversized body was accepted.');
        } catch (CatalogException $exception) {
            self::assertSame('RANGES_INVALID', $exception->errorCode());
        }
        $this->expectExceptionObject(new CatalogException('FORMAT_NOT_SUPPORTED', 'This source format cannot be read by this version.'));
        (new RangesParser())->parse('x', RangeSource::RDNS);
    }

    #[Test]
    public function newFormatsAreReadOnlyWhenTheHostEnablesThem(): void
    {
        self::assertTrue((new RangeSource('https://x', RangeSource::PREFIXES_JSON))->isSupported());
        self::assertFalse((new RangeSource('https://x', RangeSource::SAIL_TOML))->isSupported());
        self::assertTrue((new RangeSource('https://x', RangeSource::SAIL_TOML, true))->isSupported());
        self::assertTrue((new RangeSource('https://x', RangeSource::CIDR_TEXT, true))->isSupported());
        self::assertFalse((new RangeSource('https://x', 'yaml', true))->isSupported());
        self::assertFalse((new RangeSource('https://x', RangeSource::PREFIXES_JSON, false))->isSupported());
        $rdns = RangeSource::rdns('acme.crawler');
        self::assertSame('rdns:acme.crawler', $rdns->url);
        self::assertSame('acme.crawler', $rdns->rdnsEntry());
        self::assertFalse($rdns->isSupported());
        self::assertNull((new RangeSource('rdns:acme.crawler', RangeSource::PREFIXES_JSON))->rdnsEntry());
        self::assertNull((new RangeSource('https://x', RangeSource::RDNS))->rdnsEntry());

        $data = ['catalog_version' => '9.9.9', 'operators' => [['id' => 'acme', 'group' => 'ai']], 'entries' => [[
            'id'           => 'acme.agent', 'operator' => 'acme', 'product' => 'Agent', 'purpose' => 'agent', 'ua_tokens' => ['Agent-X'], 'robots_tokens' => [], 'control_token' => false, 'honours_robots' => 'unknown',
            'verification' => ['ranges' => [['url' => 'https://a.example/sail', 'format' => 'sail_toml'], ['url' => 'https://a.example/list.txt', 'format' => 'cidr_text'], ['url' => 'https://a.example/p.json', 'format' => 'prefixes_json']], 'dns_suffixes' => [], 'signature_agent' => null],
            'source'       => ['quality' => 'vendor'],
        ]]];
        $off = PackageCatalogData::map($data)['entries'][0];
        self::assertSame([false, false, true], array_map(static fn (RangeSource $s): bool => $s->isSupported(), $off->rangeSources));
        $on = PackageCatalogData::map($data, [RangeSource::SAIL_TOML])['entries'][0];
        self::assertSame([true, false, true], array_map(static fn (RangeSource $s): bool => $s->isSupported(), $on->rangeSources));
        self::assertSame(Purpose::Agent, $on->purpose);
    }

    #[Test]
    public function theSyncReadsAnEnabledSailSourceForTheEntryTokens(): void
    {
        $url     = 'https://sail.example.org/.well-known/sail';
        $entries = [Make::entry('acme.agent', 'acme', 'ai', Purpose::Agent, ['Agent-X'], [new RangeSource($url, RangeSource::SAIL_TOML, true)])];
        $store   = new InMemoryRangesStore();
        $sync    = new CatalogSync(new StaticCatalogData($entries), $store, new FakeFetcher([$url => self::SAIL]), new InMemoryStateStore(), new RangesParser(), new PlausibilityGate(), new RecordingDispatcher(), new MockClock(Make::NOW));
        $report  = $sync->sync();
        self::assertSame(CatalogState::OK, $report->states[0]->status);
        self::assertSame(3, $report->states[0]->prefixCount);
        self::assertTrue($store->ranges[$url]->ranges->contains('192.0.2.10'));

        $import = $sync->import($url, self::SAIL, true);
        self::assertTrue($import->dryRun);
    }

    #[Test]
    public function theSyncKeepsTheReverseDnsSourcesAsStoredAtSaveTime(): void
    {
        $rdns     = RangeSource::rdns('acme.user');
        $stale    = new SourceRanges($rdns, IpRangeSet::fromStrings(['192.0.2.1']), new DateTimeImmutable(Make::NOW), 'old', ['192.0.2.1' => 1]);
        $fresh    = new SourceRanges($rdns, IpRangeSet::fromStrings(['192.0.2.2']), new DateTimeImmutable(Make::NOW), 'new', ['192.0.2.2' => 2]);
        $accepted = Make::ranges() + [$rdns->url => $stale];
        $store    = new InMemoryRangesStore([$rdns->url => $fresh]);
        $merged   = CatalogSync::withStoredRdns($accepted, $store);
        self::assertSame($fresh, $merged[$rdns->url]);
        self::assertCount(4, $merged);
        self::assertCount(3, CatalogSync::withStoredRdns(Make::ranges(), new InMemoryRangesStore()));
        $store->broken = true;
        self::assertSame($accepted, CatalogSync::withStoredRdns($accepted, $store));
    }

    #[Test]
    public function theStatusTellsWhichSourcesAreRead(): void
    {
        $status = new CatalogStatus(new StaticCatalogData(), new InMemoryRangesStore(Make::ranges()), new InMemoryStateStore(), new MockClock(Make::NOW), 86400);
        $read   = [];
        foreach ($status->sources() as $source) {
            $read[$source->url] = $source->supported;
        }
        self::assertTrue($read[Make::TRAIN_URL]);
        self::assertFalse($read['https://other.example.net/sail']);
    }
}
