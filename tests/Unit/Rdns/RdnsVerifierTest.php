<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Rdns;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Purger;
use Nowo\AiGuardBundle\Application\Rdns\RdnsAddress;
use Nowo\AiGuardBundle\Application\Rdns\RdnsCandidateCapture;
use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Event\AiRdnsVerified;
use Nowo\AiGuardBundle\Domain\Exception\RdnsException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Infrastructure\Catalog\JsonFileRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Support\FakeResolver;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRangesStore;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRdnsCandidates;
use Nowo\AiGuardBundle\Tests\Support\InMemoryStateStore;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDecisionStore;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function hash_hmac;
use function str_repeat;
use function strtotime;
use function sys_get_temp_dir;
use function uniqid;

/**
 * 0.2.1 S5: reverse-DNS verification in the sync (FCrDNS: PTR in the catalog suffixes, then forward back to the same
 * address), candidates captured after the response, keyed negatives, time and count budgets, the synthetic `rdns:`
 * source and the classifier reading it from memory.
 */
final class RdnsVerifierTest extends TestCase
{
    private const ENTRY = 'finder.crawler';

    private const SECRET = 'unit-test-secret-of-32-characters!';

    private MockClock $clock;

    private InMemoryRangesStore $ranges;

    private InMemoryRdnsCandidates $candidates;

    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $this->clock      = new MockClock(Make::NOW);
        $this->ranges     = new InMemoryRangesStore(Make::ranges());
        $this->candidates = new InMemoryRdnsCandidates();
        $this->events     = new RecordingDispatcher();
    }

    #[Test]
    public function addressesAndSuffixesAreCheckedStrictly(): void
    {
        self::assertSame('192.0.2.1', RdnsAddress::canonical('::ffff:192.0.2.1'));
        self::assertSame('2001:db8::1', RdnsAddress::canonical('2001:DB8:0::1'));
        self::assertNull(RdnsAddress::canonical(''));
        self::assertNull(RdnsAddress::canonical('nope'));
        self::assertTrue(RdnsAddress::inSuffixes('Crawl-1.CRAWL.finder.example', ['crawl.finder.example']));
        self::assertTrue(RdnsAddress::inSuffixes('crawl.finder.example', ['Crawl.Finder.Example']));
        self::assertFalse(RdnsAddress::inSuffixes('evilcrawl.finder.example', ['crawl.finder.example']));
        self::assertFalse(RdnsAddress::inSuffixes('a.crawl.finder.example.attacker.test', ['crawl.finder.example']));
        self::assertFalse(RdnsAddress::inSuffixes('a_b.crawl.finder.example', ['crawl.finder.example']));
        self::assertFalse(RdnsAddress::inSuffixes('a..crawl.finder.example', ['crawl.finder.example']));
        self::assertFalse(RdnsAddress::inSuffixes(str_repeat('a.', 127) . 'crawl.finder.example', ['crawl.finder.example']));
        self::assertFalse(RdnsAddress::inSuffixes('a.crawl.finder.example', []));
        self::assertTrue(RdnsAddress::inSuffixes('a.crawl.finder.example', ['.Crawl.Finder.Example.']));
        self::assertFalse(RdnsAddress::inSuffixes('crawl.example', ['example', '.', '']));
    }

    #[Test]
    public function onlyPendingVerdictsWithAnAddressAreCaptured(): void
    {
        $capture = new RdnsCandidateCapture($this->candidates, $this->clock, self::SECRET, 3, 2);
        $pending = $this->classify('FinderBot/2.0', '192.0.2.50');
        self::assertSame(VerdictClass::DeclaredBot, $pending->class);
        self::assertContains(RequestClassifier::RDNS_PENDING, $pending->evidence);
        self::assertTrue(RdnsCandidateCapture::pending($pending));
        self::assertFalse(RdnsCandidateCapture::pending(Make::verdict(VerdictClass::DeclaredBot)));
        self::assertFalse($capture->capture(Make::verdict(VerdictClass::DeclaredBot), '192.0.2.50'));
        self::assertFalse($capture->capture($pending, 'not-an-address'));
        self::assertTrue($capture->capture($pending, '::ffff:192.0.2.50'));
        self::assertFalse($capture->capture($pending, '192.0.2.50'), 'already listed');
        self::assertSame(['finder.crawler|192.0.2.50'], array_keys($this->candidates->candidates));

        // At most two per /24 or /64 (ZNW-L4); the global cap of three drops the oldest.
        $this->clock->sleep(1);
        self::assertTrue($capture->capture($pending, '192.0.2.51'));
        self::assertFalse($capture->capture($pending, '192.0.2.52'), 'network full');
        $this->clock->sleep(1);
        self::assertTrue($capture->capture($pending, '2001:db8:1:2::1'));
        self::assertTrue($capture->capture($pending, '2001:db8:1:2:ffff::1'));
        self::assertFalse($capture->capture($pending, '2001:db8:1:2::9'), 'network full');
        self::assertSame(['finder.crawler|192.0.2.51', 'finder.crawler|2001:db8:1:2::1', 'finder.crawler|2001:db8:1:2:ffff::1'], array_keys($this->candidates->candidates));

        // A fresh negative is not written again.
        $this->candidates->markNegative(RdnsAddress::negativeHash(self::SECRET, self::ENTRY, '198.51.100.9'), self::ENTRY, $this->clock->now()->modify('+1 hour'));
        self::assertFalse($capture->capture($pending, '198.51.100.9'));
        self::assertSame('192.0.2.0/24', RdnsAddress::network('192.0.2.200'));
        self::assertSame('2001:db8:1:2::/64', RdnsAddress::network('2001:db8:1:2:3:4:5:6'));
        self::assertSame(hash_hmac('sha256', 'nowo-ai-guard/rdns-negative/v1/a|192.0.2.1', 'k'), RdnsAddress::negativeHash('k', 'a', '192.0.2.1'));

        // No pending mark without an address, with rDNS off, for an entry with ranges, or with stale ranges.
        self::assertNotContains(RequestClassifier::RDNS_PENDING, $this->classify('FinderBot/2.0', '')->evidence);
        self::assertNotContains(RequestClassifier::RDNS_PENDING, $this->classify('FinderBot/2.0', '192.0.2.50', null)->evidence);
        self::assertSame(VerdictClass::SpoofedBot, $this->classify('TrainBot/1.0', '8.8.8.8')->class);
    }

    #[Test]
    public function aRunVerifiesForwardConfirmedNamesAndRejectsTheRest(): void
    {
        $resolver = new FakeResolver(
            [
                '192.0.2.1'   => ['crawl-1.crawl.finder.example'],
                '192.0.2.2'   => ['evil.crawl.finder.example.attacker.test'],
                '192.0.2.3'   => 'throw',
                '2001:db8::1' => ['x.crawl.finder.example'],
                '192.0.2.4'   => ['a.other.test', 'b.other.test', 'c.other.test', 'd.crawl.finder.example'],
            ],
            ['crawl-1.crawl.finder.example' => ['198.51.100.1', '192.0.2.1'], 'x.crawl.finder.example' => ['2001:db8::2']],
        );
        $this->candidate('192.0.2.1', 0);
        $this->candidate('192.0.2.2', 1);
        $this->candidate('192.0.2.3', 2);
        $this->candidate('2001:db8::1', 3);
        $this->candidate('192.0.2.4', 4);
        $this->candidate('192.0.2.9', 5, 'unknown.entry');
        $this->candidate('192.0.2.8', -90_000);
        $this->clock->sleep(10);
        $logger = new RecordingLogger();
        $report = $this->verifier($resolver, logger: $logger)->run();

        self::assertSame(5, $report->checked);
        self::assertSame(1, $report->verified);
        self::assertSame(4, $report->rejected);
        self::assertSame(2, $report->skipped);
        self::assertSame(9, $report->lookups);
        self::assertFalse($report->exhausted);
        self::assertSame(0, $report->expired);
        self::assertSame([], $this->candidates->candidates);
        self::assertCount(4, $this->candidates->negatives);
        self::assertArrayHasKey(RdnsAddress::negativeHash(self::SECRET, 'finder.crawler', '192.0.2.2'), $this->candidates->negatives);
        self::assertNotContains('ptr 192.0.2.8', $resolver->asked);
        self::assertNotContains('forward d.crawl.finder.example', $resolver->asked);
        self::assertSame(['info: AI guard reverse-DNS lookup failed; address not verified.'], $logger->lines);

        $stored = $this->ranges->ranges['rdns:' . self::ENTRY];
        self::assertSame(['192.0.2.1' => strtotime(Make::NOW) + 10], $stored->verifiedAt);
        self::assertTrue($stored->ranges->contains('192.0.2.1'));
        self::assertCount(4, $this->ranges->ranges);
        $event = $this->events->of(AiRdnsVerified::class)[0];
        self::assertSame([self::ENTRY, 1, 4, 1], [$event->entryId, $event->verified, $event->rejected, $event->total]);

        // The classifier trusts the verified address only (and only within the positive TTL).
        $snapshot = $this->snapshot();
        self::assertSame(strtotime(Make::NOW) + 10, $snapshot->rdnsVerifiedAt(self::ENTRY, '::ffff:192.0.2.1'));
        self::assertNull($snapshot->rdnsVerifiedAt(self::ENTRY, 'nope'));
        self::assertNull($snapshot->rdnsVerifiedAt('acme.trainbot', '192.0.2.1'));
        $verified = $this->classify('FinderBot/2.0', '192.0.2.1', 604_800, $snapshot);
        self::assertSame(VerdictClass::VerifiedBot, $verified->class);
        self::assertSame(['UA_TOKEN:finder.crawler', 'RDNS_VERIFIED:finder.crawler'], $verified->evidence);
        self::assertSame(VerdictClass::DeclaredBot, $this->classify('FinderBot/2.0', '192.0.2.2', 604_800, $snapshot)->class);
        $this->clock->sleep(604_801);
        self::assertSame(VerdictClass::DeclaredBot, $this->classify('FinderBot/2.0', '192.0.2.1', 604_800, $snapshot)->class);
    }

    #[Test]
    public function knownAndNegativeAddressesAreNotLookedUpAgain(): void
    {
        $resolver = new FakeResolver(['192.0.2.1' => ['a.crawl.finder.example'], '192.0.2.2' => []], ['a.crawl.finder.example' => ['192.0.2.1']]);
        $this->candidate('192.0.2.1', 0);
        $this->candidate('192.0.2.2', 1);
        $this->verifier($resolver)->run();
        $resolver->asked = [];
        $this->candidate('192.0.2.1', 2);
        $this->candidate('192.0.2.2', 3);
        $report = $this->verifier($resolver)->run();
        self::assertSame([0, 2, 0], [$report->checked, $report->skipped, $report->lookups]);
        self::assertSame([], $resolver->asked);
        self::assertSame(1, $this->ranges->saves);

        // The negative expires; then the address is checked again.
        $this->clock->sleep(3_601);
        $this->candidate('192.0.2.2', 0);
        self::assertSame(1, $this->verifier($resolver)->run()->checked);
    }

    #[Test]
    public function budgetsStopTheRunAndKeepTheRestForTheNextOne(): void
    {
        $resolver = new FakeResolver(['192.0.2.1' => ['a.crawl.finder.example'], '192.0.2.2' => ['b.crawl.finder.example']], ['a.crawl.finder.example' => ['192.0.2.1'], 'b.crawl.finder.example' => ['192.0.2.2']]);
        $this->candidate('192.0.2.1', 0);
        $this->candidate('192.0.2.2', 1);
        $report = $this->verifier($resolver, maxLookups: 1)->run();
        self::assertTrue($report->exhausted);
        self::assertSame([0, 1], [$report->checked, $report->lookups]);
        self::assertCount(2, $this->candidates->candidates);
        self::assertSame(0, $this->ranges->saves);

        $report = $this->verifier($resolver, maxLookups: 3)->run();
        self::assertTrue($report->exhausted);
        self::assertSame([1, 1, 3], [$report->checked, $report->verified, $report->lookups]);
        self::assertSame(['finder.crawler|192.0.2.2'], array_keys($this->candidates->candidates));

        $this->candidate('192.0.2.3', 0);
        $slow   = new FakeResolver(['192.0.2.3' => ['c.crawl.finder.example']], ['c.crawl.finder.example' => ['192.0.2.3']], $this->clock, 31);
        $report = $this->verifier($slow, runBudget: 60)->run();
        self::assertTrue($report->exhausted);
        self::assertSame(1, $report->checked);
        self::assertCount(1, $this->candidates->candidates);
    }

    #[Test]
    public function oldAndSurplusVerificationsExpire(): void
    {
        $now                                         = strtotime(Make::NOW);
        $source                                      = RangeSource::rdns(self::ENTRY);
        $this->ranges->ranges['rdns:' . self::ENTRY] = new SourceRanges($source, IpRangeSet::fromStrings(['192.0.2.1', '192.0.2.2', '192.0.2.3']), new DateTimeImmutable(Make::NOW), 'h', ['192.0.2.1' => $now - 700_000, '192.0.2.2' => $now - 10, '192.0.2.3' => $now - 5]);
        $this->ranges->ranges['rdns:acme.trainbot']  = new SourceRanges(RangeSource::rdns('acme.trainbot'), IpRangeSet::fromStrings(['192.0.2.9']), new DateTimeImmutable(Make::NOW), 'h', ['192.0.2.9' => $now]);
        $report                                      = $this->verifier(new FakeResolver(), maxVerified: 1)->run();
        self::assertSame(3, $report->expired);
        self::assertSame(['192.0.2.3' => $now - 5], $this->ranges->ranges['rdns:' . self::ENTRY]->verifiedAt);
        self::assertArrayNotHasKey('rdns:acme.trainbot', $this->ranges->ranges);
        self::assertSame([], $this->events->events);

        $report = $this->verifier(new FakeResolver(), maxVerified: 1)->run();
        self::assertSame(0, $report->expired);
        self::assertSame(1, $this->ranges->saves);
        $this->clock->sleep(604_800);
        self::assertSame(1, $this->verifier(new FakeResolver())->run()->expired);
        self::assertArrayNotHasKey('rdns:' . self::ENTRY, $this->ranges->ranges);
        self::assertCount(3, $this->ranges->ranges);
    }

    #[Test]
    public function theRangesFileKeepsTheVerificationTimes(): void
    {
        $path  = sys_get_temp_dir() . '/nowo-ai-guard-unit/' . uniqid('', true) . '/ranges.json';
        $store = new JsonFileRangesStore($path);
        $store->save(['rdns:' . self::ENTRY => new SourceRanges(RangeSource::rdns(self::ENTRY), IpRangeSet::fromStrings(['192.0.2.1']), new DateTimeImmutable(Make::NOW), 'h', ['192.0.2.1' => 1_700_000_000])] + Make::ranges());
        $loaded = $store->load();
        self::assertSame(['192.0.2.1' => 1_700_000_000], $loaded['rdns:' . self::ENTRY]->verifiedAt);
        self::assertSame(RangeSource::RDNS, $loaded['rdns:' . self::ENTRY]->source->format);
        self::assertSame([], $loaded[Make::TRAIN_URL]->verifiedAt);
    }

    #[Test]
    public function thePurgeDropsOldCandidatesAndExpiredNegatives(): void
    {
        $this->candidate('192.0.2.1', -90_000);
        $this->candidate('192.0.2.2', 0);
        $this->candidates->markNegative('old', self::ENTRY, new DateTimeImmutable('2026-12-17 09:00:00'));
        $this->candidates->markNegative('new', self::ENTRY, new DateTimeImmutable('2026-12-17 11:00:00'));
        $counts = (new Purger(new RecordingDecisionStore(), new InMemoryStateStore(), new StaticConfigProvider(new AiGuardSettings()), $this->clock, rdns: $this->candidates, candidateTtl: 86_400))->purge();
        self::assertSame([1, 1], [$counts['rdns_candidates'], $counts['rdns_negatives']]);
        self::assertSame(['finder.crawler|192.0.2.2'], array_keys($this->candidates->candidates));
        self::assertTrue($this->candidates->isNegative('new', $this->clock->now()));
        self::assertFalse($this->candidates->isNegative('old', $this->clock->now()));

        // Turned off: every candidate and negative goes, whatever its age (ZNW-L3).
        $off = (new Purger(new RecordingDecisionStore(), new InMemoryStateStore(), new StaticConfigProvider(new AiGuardSettings()), $this->clock, rdns: $this->candidates, rdnsEnabled: false))->purge();
        self::assertSame([1, 1], [$off['rdns_candidates'], $off['rdns_negatives']]);
        self::assertSame([], $this->candidates->candidates);
        self::assertSame([], $this->candidates->negatives);
    }

    #[Test]
    public function theReverseDnsPurgeRunsLast(): void
    {
        $decisions                      = new RecordingDecisionStore();
        $this->candidates->purgeFailure = new RuntimeException('rdns store down');
        try {
            (new Purger($decisions, new InMemoryStateStore(), new StaticConfigProvider(new AiGuardSettings()), $this->clock, rdns: $this->candidates))->purge();
            self::fail('The reverse-DNS failure was hidden.');
        } catch (RuntimeException $exception) {
            self::assertSame('rdns store down', $exception->getMessage());
        }
        // The other retention already ran (ZNW-v-L1).
        self::assertCount(2, $decisions->purges);
    }

    #[Test]
    public function lookupErrorsCarryAStableCode(): void
    {
        $exception = new RdnsException('RDNS_FAILED', 'x');
        self::assertSame('RDNS_FAILED', $exception->errorCode());
        self::assertSame('x', $exception->getMessage());
    }

    /**
     * The catalog: the test entries and a crawler checked by reverse DNS only.
     *
     * @return list<CatalogEntry>
     */
    private static function entries(): array
    {
        return [...Make::entries(), new CatalogEntry(self::ENTRY, 'finder', 'search_engine', 'Crawler', Purpose::Search, ['FinderBot'], ['FinderBot'], false, 'yes', [], ['crawl.finder.example'], null, 'vendor')];
    }

    /**
     * A candidate seen `$offset` seconds after the test start.
     */
    private function candidate(string $address, int $offset, string $entry = self::ENTRY): void
    {
        $this->candidates->capture($entry, $address, $address, (new DateTimeImmutable(Make::NOW))->setTimestamp(strtotime(Make::NOW) + $offset), 100, 100);
    }

    /**
     * The verifier under test.
     */
    private function verifier(FakeResolver $resolver, int $maxLookups = 500, int $runBudget = 60, int $maxVerified = 1_000, ?RecordingLogger $logger = null): RdnsVerifier
    {
        return new RdnsVerifier(new StaticCatalogData(self::entries()), $this->ranges, $this->candidates, $resolver, $this->events, $this->clock, self::SECRET, 86_400, 604_800, 3_600, $maxLookups, $runBudget, $maxVerified, $logger ?? new RecordingLogger());
    }

    /**
     * The snapshot of the stored ranges.
     */
    private function snapshot(): CatalogSnapshot
    {
        return new CatalogSnapshot('test+1', new DateTimeImmutable(Make::NOW), self::entries(), $this->ranges->ranges);
    }

    /**
     * Classifies a request.
     */
    private function classify(string $userAgent, string $ip, ?int $ttl = 604_800, ?CatalogSnapshot $snapshot = null): Verdict
    {
        return (new RequestClassifier([], $this->clock, 1_209_600, [], $ttl))->classify(Make::facts($userAgent, $ip), $snapshot ?? $this->snapshot(), new Scoring());
    }
}
