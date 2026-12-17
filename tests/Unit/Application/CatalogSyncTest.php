<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\PlausibilityGate;
use Nowo\AiGuardBundle\Application\Catalog\RangesParser;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogSyncFailed;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogUpdated;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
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
use function str_repeat;

/**
 * Fetch, parse, plausibility gate, atomic store, state rows and events (contract section 17).
 */
final class CatalogSyncTest extends TestCase
{
    private InMemoryRangesStore $store;

    private InMemoryStateStore $states;

    private RecordingDispatcher $events;

    private FakeFetcher $fetcher;

    protected function setUp(): void
    {
        $this->store   = new InMemoryRangesStore();
        $this->states  = new InMemoryStateStore();
        $this->events  = new RecordingDispatcher();
        $this->fetcher = new FakeFetcher([
            Make::TRAIN_URL  => FakeFetcher::body(['192.0.2.0/24', '2001:db8:1::/48']),
            Make::SEARCH_URL => FakeFetcher::body(['198.51.100.0/24']),
        ]);
    }

    #[Test]
    public function aSyncAcceptsGoodSourcesAndKeepsThePreviousOnFailure(): void
    {
        $report = $this->sync()->sync();
        self::assertTrue($report->hasFailures());
        self::assertFalse($report->dryRun);
        self::assertSame([CatalogState::OK, CatalogState::OK, CatalogState::SKIPPED, CatalogState::FAILED], array_map(static fn (CatalogState $s): string => $s->status, $report->states));
        self::assertSame('FORMAT_NOT_SUPPORTED', $report->states[2]->errorCode);
        self::assertSame('RANGES_FETCH_FAILED', $report->states[3]->errorCode);
        self::assertSame(2, $report->states[0]->prefixCount);
        self::assertSame(1, $this->store->saves);
        self::assertCount(2, $this->store->ranges);
        self::assertCount(4, $this->states->states);
        self::assertSame(50, $this->states->trimmedTo);
        self::assertCount(1, $this->events->of(AiCatalogSyncFailed::class));
        $updated = $this->events->of(AiCatalogUpdated::class)[0];
        self::assertSame([Make::TRAIN_URL, Make::SEARCH_URL], $updated->updatedSources);
        self::assertSame([Make::AGENT_URL], $updated->failedSources);
        self::assertStringStartsWith('0.1.0+', $report->version);
        self::assertSame($report->version, CatalogSync::version('0.1.0', $this->store->ranges));
    }

    #[Test]
    public function anUnchangedBodyOnlyRefreshesTheFetchTime(): void
    {
        $this->sync()->sync();
        $first  = $this->store->ranges[Make::TRAIN_URL];
        $report = $this->sync(new MockClock('2026-12-18 10:00:00'))->sync(Make::TRAIN_URL);
        self::assertSame(CatalogState::UNCHANGED, $report->states[0]->status);
        self::assertSame($first->ranges, $this->store->ranges[Make::TRAIN_URL]->ranges);
        self::assertSame('2026-12-18', $this->store->ranges[Make::TRAIN_URL]->fetchedAt->format('Y-m-d'));
        self::assertFalse($report->hasFailures());
    }

    #[Test]
    public function implausibleRangesAreRefused(): void
    {
        $this->sync()->sync();
        $this->fetcher->bodies[Make::TRAIN_URL] = FakeFetcher::body(['192.0.2.0/24', '2001:db8:1::/48', '10.0.0.0/24', '10.0.1.0/24']);
        $report                                 = $this->sync()->sync(Make::TRAIN_URL);
        self::assertSame('RANGES_IMPLAUSIBLE', $report->states[0]->errorCode);
        self::assertSame(2, $this->store->ranges[Make::TRAIN_URL]->ranges->count(), 'previous ranges kept');
    }

    #[Test]
    public function dryRunsStoreNothing(): void
    {
        $report = $this->sync()->sync(Make::SEARCH_URL, true);
        self::assertTrue($report->dryRun);
        self::assertSame(0, $this->store->saves);
        self::assertSame([], $this->states->states);
        self::assertSame([], $this->events->events);
    }

    #[Test]
    public function airGappedHostsFetchNothing(): void
    {
        $report = $this->sync(outbound: false)->sync();
        self::assertSame([], $this->fetcher->fetched);
        self::assertSame('OUTBOUND_DISABLED', $report->states[0]->errorCode);
        self::assertFalse($report->hasFailures());
    }

    #[Test]
    public function unknownSourcesAreRefused(): void
    {
        $this->expectException(CatalogException::class);
        $this->expectExceptionMessage('not a ranges source');
        $this->sync()->sync('https://evil.example/x.json');
    }

    #[Test]
    public function importsGoThroughTheSameGate(): void
    {
        $report = $this->sync()->import(Make::AGENT_URL, FakeFetcher::body(['203.0.113.0/24']));
        self::assertSame(CatalogState::OK, $report->states[0]->status);
        self::assertSame([Make::AGENT_URL], $this->events->of(AiCatalogUpdated::class)[0]->updatedSources);
        $bad = $this->sync()->import(Make::AGENT_URL, '{"prefixes": []}');
        self::assertSame('RANGES_EMPTY', $bad->states[0]->errorCode);
        self::assertSame([Make::AGENT_URL], $this->events->of(AiCatalogUpdated::class)[1]->failedSources);
        $same = $this->sync()->import(Make::AGENT_URL, FakeFetcher::body(['203.0.113.0/24']), true);
        self::assertSame(CatalogState::UNCHANGED, $same->states[0]->status);
        $this->expectException(CatalogException::class);
        $this->sync()->import('https://other.example.net/sail', 'x');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badBodies(): iterable
    {
        yield 'not json' => ['{', 'RANGES_INVALID'];
        yield 'no list' => ['{"prefixes": {"a": 1}}', 'RANGES_INVALID'];
        yield 'scalar' => ['"x"', 'RANGES_INVALID'];
        yield 'bad entry' => ['{"prefixes": [{"ipv4Prefix": "1.2.3.0/24", "x": 1}]}', 'RANGES_INVALID'];
        yield 'not a prefix' => ['{"prefixes": [{"ipv4Prefix": "nope"}]}', 'RANGES_INVALID'];
        yield 'number' => ['{"prefixes": [{"ipv6Prefix": 5}]}', 'RANGES_INVALID'];
        yield 'empty' => ['{"prefixes": []}', 'RANGES_EMPTY'];
        yield 'too broad v4' => ['{"prefixes": [{"ipv4Prefix": "10.0.0.0/7"}]}', 'RANGES_TOO_BROAD'];
        yield 'too broad v6' => ['{"prefixes": [{"ipv6Prefix": "2001::/15"}]}', 'RANGES_TOO_BROAD'];
        yield 'too deep' => [str_repeat('[', 20) . str_repeat(']', 20), 'RANGES_INVALID'];
    }

    #[Test]
    #[DataProvider('badBodies')]
    public function badBodiesAreRefused(string $body, string $code): void
    {
        try {
            (new PlausibilityGate())->check((new RangesParser())->parse($body), null);
            self::fail('accepted');
        } catch (CatalogException $exception) {
            self::assertSame($code, $exception->errorCode());
        }
    }

    #[Test]
    public function parserLimitsTheNumberOfPrefixes(): void
    {
        $this->expectException(CatalogException::class);
        (new RangesParser(1))->parse(FakeFetcher::body(['10.0.0.0/24', '10.0.1.0/24']));
    }

    #[Test]
    public function gateAcceptsSmallChanges(): void
    {
        (new PlausibilityGate())->check(IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.1.0/24', '10.0.2.0/24']), IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.1.0/24']));
        (new PlausibilityGate())->check(IpRangeSet::fromStrings(['10.0.0.0/24']), new IpRangeSet([]));
        $this->expectException(CatalogException::class);
        (new PlausibilityGate(0.1))->check(IpRangeSet::fromStrings(['10.0.0.0/24']), IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.1.0/24']));
    }

    #[Test]
    public function gateRefusesAddressSpaceGrowth(): void
    {
        $gate = new PlausibilityGate();
        // Same count, much wider networks.
        $gate->check(IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.2.0/24', '2001:db8::/48']), IpRangeSet::fromStrings(['10.0.0.0/24', '10.0.1.0/24', '2001:db8::/48']));
        foreach ([[['10.0.0.0/16', '10.1.0.0/24'], ['10.0.0.0/24', '10.1.0.0/24']], [['10.0.0.0/24', '2001:db8::/32'], ['10.0.0.0/24', '2001:db8::/48']]] as [$next, $previous]) {
            try {
                $gate->check(IpRangeSet::fromStrings($next), IpRangeSet::fromStrings($previous));
                self::fail('wider set accepted');
            } catch (CatalogException $exception) {
                self::assertSame('RANGES_IMPLAUSIBLE', $exception->errorCode());
            }
        }
    }

    #[Test]
    public function gateCapsAFirstFeedUnlessImported(): void
    {
        $gate = new PlausibilityGate();
        $gate->check(IpRangeSet::fromStrings(['10.0.0.0/8']), IpRangeSet::fromStrings(['2001:db8::/48']));
        $gate->check(IpRangeSet::fromStrings(['10.0.0.0/8', '11.0.0.0/8', '12.0.0.0/8', '13.0.0.0/8', '14.0.0.0/8']), null, true);
        foreach ([['10.0.0.0/8', '11.0.0.0/8', '12.0.0.0/8', '13.0.0.0/8', '14.0.0.0/8'], ['2001::/16']] as $wide) {
            try {
                $gate->check(IpRangeSet::fromStrings($wide), null);
                self::fail('wide first feed accepted');
            } catch (CatalogException $exception) {
                self::assertSame('RANGES_IMPLAUSIBLE', $exception->errorCode());
            }
        }
    }

    #[Test]
    public function statusReportsAgeAndFailures(): void
    {
        $status = new CatalogStatus(new StaticCatalogData(), $this->store, $this->states, new MockClock(Make::NOW));
        $before = $status->sources();
        self::assertCount(4, $before);
        self::assertTrue($before[0]->stale);
        self::assertFalse($before[2]->stale, 'unsupported formats are never stale');
        self::assertSame('degraded', CatalogStatus::overall($before));
        $this->sync()->sync();
        $after = $status->sources();
        self::assertFalse($after[0]->stale);
        self::assertSame(['acme.trainbot'], $after[0]->entries);
        self::assertSame(2, $after[0]->networks);
        self::assertSame(CatalogState::OK, $after[0]->lastState?->status);
        self::assertTrue($after[3]->stale);
        self::assertSame('degraded', CatalogStatus::overall($after));
        self::assertSame('ok', CatalogStatus::overall([$after[0], $after[1]]));
        $this->states->states[] = new CatalogState(Make::TRAIN_URL, '0.1.0', new DateTimeImmutable(), CatalogState::FAILED, null, 0, 'X');
        self::assertSame('degraded', CatalogStatus::overall([$status->sources()[0]]));
        self::assertSame('0.1.0', $status->dataVersion());
        $old = new CatalogStatus(new StaticCatalogData(), $this->store, new InMemoryStateStore(), new MockClock('2027-02-01'));
        self::assertTrue($old->sources()[0]->stale);
    }

    /**
     * The sync with the test catalog.
     */
    private function sync(?MockClock $clock = null, bool $outbound = true): CatalogSync
    {
        return new CatalogSync(new StaticCatalogData(), $this->store, $this->fetcher, $this->states, new RangesParser(), new PlausibilityGate(), $this->events, $clock ?? new MockClock(Make::NOW), outboundEnabled: $outbound);
    }
}
