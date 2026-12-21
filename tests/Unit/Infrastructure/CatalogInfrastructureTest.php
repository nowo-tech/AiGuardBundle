<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Nowo\AiCrawlerCatalog\AiCrawlerCatalog;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CompiledSnapshotProvider;
use Nowo\AiGuardBundle\Infrastructure\Catalog\JsonFileRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Catalog\PackageCatalogData;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRangesStore;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

use function file_put_contents;
use function is_dir;
use function json_encode;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

use const JSON_THROW_ON_ERROR;

/**
 * The package catalog reader, the ranges file and the worker-cached snapshot.
 */
final class CatalogInfrastructureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/nowo-ai-guard-unit/' . uniqid('', true);
    }

    #[Test]
    public function thePackageCatalogIsReadOnce(): void
    {
        $data    = new PackageCatalogData();
        $entries = $data->entries();
        self::assertNotEmpty($entries);
        self::assertSame($entries, $data->entries());
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $data->version());
        $ids = [];
        foreach ($entries as $entry) {
            $ids[$entry->id] = $entry;
        }
        self::assertTrue($ids['openai.gptbot']->publishesRanges());
        self::assertSame('ai', $ids['openai.gptbot']->operatorGroup);
        self::assertSame('search_engine', $ids['google.googlebot']->operatorGroup);
    }

    #[Test]
    public function theRealCatalogVerifiesAndCatchesSpoofs(): void
    {
        $data       = new PackageCatalogData();
        $url        = 'https://openai.com/gptbot.json';
        $ranges     = [$url => new SourceRanges(new RangeSource($url, 'prefixes_json'), IpRangeSet::fromStrings(['192.0.2.0/24']), new DateTimeImmutable(Make::NOW), 'h')];
        $snapshot   = new CatalogSnapshot('v', new DateTimeImmutable(), $data->entries(), $ranges);
        $classifier = new RequestClassifier([], new MockClock(Make::NOW));
        $ua         = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot';
        self::assertSame(VerdictClass::VerifiedBot, $classifier->classify(Make::facts($ua, '192.0.2.4'), $snapshot, new Scoring())->class);
        self::assertSame(VerdictClass::SpoofedBot, $classifier->classify(Make::facts($ua, '203.0.113.4'), $snapshot, new Scoring())->class);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badCatalogs(): iterable
    {
        /** @var array{entries: list<array<string, mixed>&array{verification: array<string, mixed>}>} $catalog */
        $catalog = AiCrawlerCatalog::load();
        $entry   = $catalog['entries'][0];
        yield 'no operators' => [['operators' => 'x'] + $catalog];
        yield 'operator not object' => [['operators' => ['x']] + $catalog];
        yield 'unknown purpose' => [['entries' => [['purpose' => 'mining'] + $entry]] + $catalog];
        yield 'unknown operator' => [['entries' => [['operator' => 'nobody'] + $entry]] + $catalog];
        yield 'http source' => [['entries' => [['verification' => ['ranges' => [['url' => 'http://x', 'format' => 'prefixes_json']]] + $entry['verification']] + $entry]] + $catalog];
        yield 'tokens not list' => [['entries' => [['ua_tokens' => ['a' => 'b']] + $entry]] + $catalog];
        yield 'empty token' => [['entries' => [['ua_tokens' => ['']] + $entry]] + $catalog];
        yield 'control token' => [['entries' => [['control_token' => 'no'] + $entry]] + $catalog];
        yield 'signature agent' => [['entries' => [['verification' => ['signature_agent' => 5] + $entry['verification']] + $entry]] + $catalog];
        yield 'missing id' => [['entries' => [['id' => ''] + $entry]] + $catalog];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('badCatalogs')]
    public function malformedCatalogsAreRefused(array $data): void
    {
        $this->expectException(CatalogException::class);
        PackageCatalogData::map($data);
    }

    #[Test]
    public function aMissingCatalogFileIsUnreadable(): void
    {
        try {
            (new PackageCatalogData('/nope/catalog.json'))->version();
            self::fail('read');
        } catch (CatalogException $exception) {
            self::assertSame('CATALOG_UNREADABLE', $exception->errorCode());
        }
    }

    #[Test]
    public function rangesFileRoundTripsAtomically(): void
    {
        $store = new JsonFileRangesStore($this->dir . '/var/ranges.json');
        self::assertSame([], $store->load());
        self::assertNull($store->stamp());
        $store->save(Make::ranges());
        self::assertNotNull($store->stamp());
        $loaded = $store->load();
        self::assertSame([Make::TRAIN_URL, Make::SEARCH_URL, Make::AGENT_URL], array_keys($loaded));
        self::assertTrue($loaded[Make::TRAIN_URL]->ranges->contains('2001:db8:1::1'));
        self::assertSame('h1', $loaded[Make::TRAIN_URL]->contentHash);
        self::assertSame(Make::NOW, $loaded[Make::TRAIN_URL]->fetchedAt->format('Y-m-d H:i:s'));
        self::assertSame([], glob($this->dir . '/var/*.tmp') ?: []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badFiles(): iterable
    {
        yield 'not json' => ['{'];
        yield 'wrong format' => ['{"format": 2, "sources": []}'];
        yield 'source not object' => ['{"format": 1, "sources": [1]}'];
        yield 'bad date' => ['{"format": 1, "sources": [{"url": "u", "format": "f", "fetched_at": "x", "hash": "h", "prefixes": []}]}'];
        yield 'bad prefix' => ['{"format": 1, "sources": [{"url": "u", "format": "f", "fetched_at": "2026-12-17T10:00:00+00:00", "hash": "h", "prefixes": ["nope"]}]}'];
        yield 'verification times not a map' => ['{"format": 1, "sources": [{"url": "rdns:a", "format": "rdns", "fetched_at": "2026-12-17T10:00:00+00:00", "hash": "h", "prefixes": [], "verified_at": 1}]}'];
        yield 'verification time not a number' => ['{"format": 1, "sources": [{"url": "rdns:a", "format": "rdns", "fetched_at": "2026-12-17T10:00:00+00:00", "hash": "h", "prefixes": [], "verified_at": {"192.0.2.1": "x"}}]}'];
        yield 'prefix not string' => ['{"format": 1, "sources": [{"url": "u", "format": "f", "fetched_at": "2026-12-17T10:00:00+00:00", "hash": "h", "prefixes": [1]}]}'];
    }

    #[Test]
    #[DataProvider('badFiles')]
    public function brokenRangesFilesAreUnreadable(string $body): void
    {
        $path = $this->dir . '/ranges.json';
        @mkdir($this->dir, 0o777, true);
        file_put_contents($path, $body);
        $this->expectException(CatalogException::class);
        (new JsonFileRangesStore($path))->load();
    }

    #[Test]
    public function anUnwritableDirectoryFailsTheSave(): void
    {
        @mkdir($this->dir, 0o777, true);
        file_put_contents($this->dir . '/file', 'x');
        try {
            (new JsonFileRangesStore($this->dir . '/file/sub/ranges.json'))->save([]);
            self::fail('saved');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNWRITABLE', $exception->errorCode());
        }
        @mkdir($this->dir . '/ro', 0o555, true);
        try {
            (new JsonFileRangesStore($this->dir . '/ro/ranges.json'))->save([]);
            self::fail('saved');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNWRITABLE', $exception->errorCode());
        }
        self::assertTrue(is_dir($this->dir . '/ro'));
    }

    #[Test]
    public function snapshotIsCachedAndSwappedWhenTheStampChanges(): void
    {
        $clock    = new MockClock(Make::NOW);
        $store    = new InMemoryRangesStore([], null);
        $provider = new CompiledSnapshotProvider(new StaticCatalogData(), $store, $clock, 5, new NullLogger());
        $first    = $provider->current();
        self::assertNull($first->rangesOf('acme.trainbot'));
        self::assertSame($first, $provider->current());
        $store->save(Make::ranges());
        self::assertSame($first, $provider->current(), 'not checked before the refresh interval');
        $clock->sleep(5);
        $second = $provider->current();
        self::assertNotSame($first, $second);
        self::assertNotNull($second->rangesOf('acme.trainbot'));
        $clock->sleep(5);
        self::assertSame($second, $provider->current(), 'same stamp, same snapshot');
        self::assertSame(2, $store->loads);
        $store->broken = true;
        $store->stamp  = 'other';
        $clock->sleep(5);
        self::assertSame($second, $provider->current(), 'unreadable store keeps the previous snapshot');
        $fresh = new CompiledSnapshotProvider(new StaticCatalogData(), $store, $clock);
        self::assertNull($fresh->current()->rangesOf('acme.trainbot'), 'no snapshot yet: the catalog without ranges');
    }

    #[Test]
    public function rangesAreReadAgainEveryMinuteWhateverTheStamp(): void
    {
        // ZNS-I3: a new file can reuse the inode, mtime second and size of an older one (same stamp)
        $clock         = new MockClock(Make::NOW);
        $store         = new InMemoryRangesStore([], 'same');
        $provider      = new CompiledSnapshotProvider(new StaticCatalogData(), $store, $clock, 5, new NullLogger());
        $first         = $provider->current();
        $store->ranges = Make::ranges();
        $clock->sleep(5);
        self::assertSame($first, $provider->current(), 'same stamp within the reload interval');
        self::assertSame(1, $store->loads);
        $clock->sleep(CompiledSnapshotProvider::RELOAD_SECONDS - 5);
        $second = $provider->current();
        self::assertNotSame($first, $second);
        self::assertNotNull($second->rangesOf('acme.trainbot'));
        $clock->sleep(CompiledSnapshotProvider::RELOAD_SECONDS);
        self::assertSame($second, $provider->current(), 'read again, unchanged: the same snapshot');
        self::assertSame(3, $store->loads);
        $store->ranges = Make::ranges(new DateTimeImmutable('2026-12-18 10:00:00'));
        $clock->sleep(CompiledSnapshotProvider::RELOAD_SECONDS);
        $third = $provider->current();
        self::assertNotSame($second, $third, 'a re-sync of the same feeds (new fetch time) is picked up');
        self::assertEquals(new DateTimeImmutable('2026-12-18 10:00:00'), $third->rangesFetchedAt('acme.trainbot'));
    }

    #[Test]
    public function realFileStampsChange(): void
    {
        $store = new JsonFileRangesStore($this->dir . '/ranges.json');
        $store->save([]);
        $stamp = $store->stamp();
        touch($this->dir . '/ranges.json', time() + 10);
        self::assertNotSame($stamp, $store->stamp());
        self::assertSame('{"format":1,"sources":[]}', file_get_contents($this->dir . '/ranges.json'));
        self::assertSame(json_encode(['format' => 1, 'sources' => []], JSON_THROW_ON_ERROR), file_get_contents($this->dir . '/ranges.json'));
    }
}
