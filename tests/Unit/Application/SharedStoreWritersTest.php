<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\PlausibilityGate;
use Nowo\AiGuardBundle\Application\Catalog\RangesBase;
use Nowo\AiGuardBundle\Application\Catalog\RangesParser;
use Nowo\AiGuardBundle\Application\Catalog\SyncReport;
use Nowo\AiGuardBundle\Application\Rdns\RdnsVerifier;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsReport;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\AiGuardBundle\Tests\Support\ContextLogger;
use Nowo\AiGuardBundle\Tests\Support\FakeFetcher;
use Nowo\AiGuardBundle\Tests\Support\FakeResolver;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRangesStore;
use Nowo\AiGuardBundle\Tests\Support\InMemoryRdnsCandidates;
use Nowo\AiGuardBundle\Tests\Support\InMemoryStateStore;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function str_repeat;
use function strtotime;

/**
 * 0.3, audit ZPP-1: over a shared store that lost its copy (a flush, an eviction, a timeout read as a miss) no writer
 * publishes part of the set; only a full sync whose feeds all succeeded republishes it.
 */
final class SharedStoreWritersTest extends TestCase
{
    private const DATA_KEY = 'nowo_ai_guard.ranges';

    private ArrayAdapter $pool;

    private CacheRangesStore $store;

    private MockClock $clock;

    private InMemoryRdnsCandidates $candidates;

    protected function setUp(): void
    {
        $this->pool       = new ArrayAdapter();
        $this->store      = new CacheRangesStore($this->pool, self::secret());
        $this->clock      = new MockClock(Make::NOW);
        $this->candidates = new InMemoryRdnsCandidates();
    }

    #[Test]
    public function overAnEmptySharedStoreOnlyACompleteFullSyncPublishes(): void
    {
        $partial = $this->sync(new FakeFetcher([Make::TRAIN_URL => FakeFetcher::body(['192.0.2.0/24'])]));
        foreach ([
            'one source'    => static fn (): SyncReport => $partial->sync(Make::TRAIN_URL),
            'an import'     => static fn (): SyncReport => $partial->import(Make::TRAIN_URL, FakeFetcher::body(['192.0.2.0/24'])),
            'a feed failed' => static fn (): SyncReport => $partial->sync(),
            'outbound off'  => fn (): SyncReport => $this->sync($this->complete(), outbound: false)->sync(),
        ] as $case => $write) {
            try {
                $write();
                self::fail('Expected SNAPSHOT_EMPTY: ' . $case);
            } catch (CatalogException $exception) {
                self::assertSame(RangesBase::EMPTY, $exception->errorCode(), $case);
            }
            self::assertFalse($this->pool->hasItem(self::DATA_KEY), $case . ': nothing published');
        }
        self::assertTrue($partial->sync(dryRun: true)->dryRun, 'a dry run still reports');

        $report = $this->sync($this->complete())->sync();
        self::assertFalse($report->hasFailures());
        self::assertSame([Make::TRAIN_URL, Make::SEARCH_URL, Make::AGENT_URL], array_keys($this->store->load()));

        // Once a full copy exists, the partial writers merge onto it again.
        $this->clock->sleep(3600);
        $partial->sync(Make::TRAIN_URL);
        self::assertCount(3, $this->store->load());
    }

    #[Test]
    public function dataLostWhileItsMarkerRemainsStopsEveryWriter(): void
    {
        $this->store->save(Make::ranges());
        $this->pool->deleteItem(self::DATA_KEY);
        $this->candidate('192.0.2.1');
        foreach ([
            'one source' => fn (): SyncReport => $this->sync($this->complete())->sync(Make::TRAIN_URL),
            'an import'  => fn (): SyncReport => $this->sync($this->complete())->import(Make::TRAIN_URL, FakeFetcher::body(['192.0.2.0/24'])),
            'rdns run'   => fn (): RdnsReport => $this->verifier()->run(),
        ] as $case => $write) {
            try {
                $write();
                self::fail('Expected SNAPSHOT_UNAVAILABLE: ' . $case);
            } catch (CatalogException $exception) {
                self::assertSame('SNAPSHOT_UNAVAILABLE', $exception->errorCode(), $case);
            }
            self::assertFalse($this->pool->hasItem(self::DATA_KEY), $case . ': nothing published');
        }

        // ZPP-9: an incomplete full sync refuses; a complete one is the same proof as over an empty pool.
        try {
            $this->sync(new FakeFetcher([Make::TRAIN_URL => FakeFetcher::body(['192.0.2.0/24'])]))->sync();
            self::fail('Expected SNAPSHOT_EMPTY.');
        } catch (CatalogException $exception) {
            self::assertSame(RangesBase::EMPTY, $exception->errorCode());
        }
        self::assertFalse($this->sync($this->complete())->sync()->hasFailures());
        self::assertCount(3, $this->store->load());
    }

    #[Test]
    public function allowPartialPublishesTheVendorsThatAnsweredAndWarns(): void
    {
        $logger  = new ContextLogger();
        $partial = $this->sync(new FakeFetcher([Make::TRAIN_URL => FakeFetcher::body(['192.0.2.0/24'])]), logger: $logger);
        self::assertTrue($partial->sync(dryRun: true, allowPartial: true)->dryRun);
        self::assertStringNotContainsString('SNAPSHOT_PARTIAL', $logger->dump(), 'a dry run publishes nothing');
        $report = $partial->sync(allowPartial: true);
        self::assertTrue($report->hasFailures());
        self::assertSame([Make::TRAIN_URL], array_keys($this->store->load()));
        self::assertStringContainsString('SNAPSHOT_PARTIAL', $logger->dump());
        self::assertStringContainsString('searchbot.json', $logger->dump());
        self::assertSame(CatalogStatus::SHARED_PARTIAL, $this->catalogStatus()->sharedState());

        // Never for one source, and never when no feed answered at all.
        $this->pool->clear();
        foreach ([
            'one source'  => static fn (): SyncReport => $partial->sync(Make::TRAIN_URL, allowPartial: true),
            'none answer' => fn (): SyncReport => $this->sync(new FakeFetcher())->sync(allowPartial: true),
        ] as $case => $write) {
            try {
                $write();
                self::fail('Expected SNAPSHOT_EMPTY: ' . $case);
            } catch (CatalogException $exception) {
                self::assertSame(RangesBase::EMPTY, $exception->errorCode(), $case);
            }
        }
        // Over a stored copy a full sync with a failed feed merges as before (nothing to allow).
        $this->store->save(Make::ranges());
        $logger->lines = [];
        $partial->sync(allowPartial: true);
        self::assertCount(3, $this->store->load());
        self::assertStringNotContainsString('SNAPSHOT_PARTIAL', $logger->dump());
    }

    #[Test]
    public function allowPartialNeverReplacesALostOrRefusedCopy(): void
    {
        $oneDown = new FakeFetcher([Make::TRAIN_URL => FakeFetcher::body(['192.0.2.0/24']), Make::SEARCH_URL => FakeFetcher::body(['198.51.100.0/24'])]);
        $setups  = [
            'lost' => function (): void {
                $this->store->save(Make::ranges());
                $this->pool->deleteItem(self::DATA_KEY);
            },
            'refused' => function (): void {
                (new CacheRangesStore($this->pool, str_repeat('a', 32)))->save(Make::ranges());
            },
        ];
        foreach ($setups as $state => $setup) {
            $this->pool->clear();
            $setup();
            $before = $this->pool->getItem(self::DATA_KEY)->get();
            self::assertSame($state, $this->catalogStatus()->sharedState());
            try {
                $this->sync($oneDown)->sync(allowPartial: true);
                self::fail('Expected SNAPSHOT_EMPTY: ' . $state);
            } catch (CatalogException $exception) {
                self::assertSame(RangesBase::EMPTY, $exception->errorCode(), $state . ': the same refusal as without the flag');
            }
            self::assertSame($before, $this->pool->getItem(self::DATA_KEY)->get(), $state . ': nothing published');
            self::assertSame($state, $this->catalogStatus()->sharedState());

            // Only a complete full sync republishes there.
            self::assertFalse($this->sync($this->complete())->sync(allowPartial: true)->hasFailures());
            self::assertCount(3, $this->store->load(), $state);
        }
    }

    #[Test]
    public function theReverseDnsRunNeverPublishesOnlyItsAddresses(): void
    {
        $this->candidate('192.0.2.1');
        try {
            $this->verifier()->run();
            self::fail('Expected SNAPSHOT_EMPTY.');
        } catch (CatalogException $exception) {
            self::assertSame(RangesBase::EMPTY, $exception->errorCode());
        }
        self::assertFalse($this->pool->hasItem(self::DATA_KEY));

        // With the full set stored, the verified address is added to it.
        $this->store->save(Make::ranges());
        $this->candidate('192.0.2.1');
        self::assertSame(1, $this->verifier()->run()->verified);
        $stored = $this->store->load();
        self::assertSame([Make::TRAIN_URL, Make::SEARCH_URL, Make::AGENT_URL, 'rdns:finder.crawler'], array_keys($stored));
    }

    #[Test]
    public function theStoredReverseDnsCopyIsKeptWhenTheSharedStoreWasEmptied(): void
    {
        $rdns                 = RangeSource::rdns('finder.crawler');
        $accepted             = Make::ranges();
        $accepted[$rdns->url] = new SourceRanges($rdns, IpRangeSet::fromStrings(['192.0.2.9']), new DateTimeImmutable(Make::NOW), 'hr', ['192.0.2.9' => 1]);
        self::assertSame($accepted, CatalogSync::withStoredRdns($accepted, $this->store));
    }

    #[Test]
    public function aFullSyncReplacesASharedValueThatIsRefused(): void
    {
        (new CacheRangesStore($this->pool, str_repeat('a', 32)))->save(Make::ranges());
        try {
            $this->sync($this->complete())->sync(Make::TRAIN_URL);
            self::fail('Expected SNAPSHOT_UNREADABLE.');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNREADABLE', $exception->errorCode(), 'a partial writer never replaces it');
        }
        try {
            $this->sync(new FakeFetcher([Make::TRAIN_URL => FakeFetcher::body(['192.0.2.0/24'])]))->sync();
            self::fail('Expected SNAPSHOT_EMPTY.');
        } catch (CatalogException $exception) {
            self::assertSame(RangesBase::EMPTY, $exception->errorCode(), 'nor an incomplete full sync');
        }
        $this->sync($this->complete())->sync();
        self::assertCount(3, $this->store->load());
    }

    #[Test]
    public function theStatusReportsEveryStateOfTheSharedStore(): void
    {
        self::assertNull((new CatalogStatus(new StaticCatalogData(), new InMemoryRangesStore(), new InMemoryStateStore(), $this->clock))->sharedState(), 'the file store has no shared state');
        self::assertSame(CatalogStatus::SHARED_EMPTY, $this->catalogStatus()->sharedState());
        $this->store->save(Make::ranges());
        self::assertSame(CatalogStatus::SHARED_OK, $this->catalogStatus()->sharedState());
        self::assertCount(4, $this->catalogStatus()->sources());
        $this->pool->deleteItem(self::DATA_KEY . '.generation');
        self::assertSame(CatalogStatus::SHARED_MARKER_MISSING, $this->catalogStatus()->sharedState());
        $this->store->save(Make::ranges());
        $this->pool->deleteItem(self::DATA_KEY);
        self::assertSame(CatalogStatus::SHARED_LOST, $this->catalogStatus()->sharedState());
        self::assertCount(4, $this->catalogStatus()->sources(), 'an unreadable shared store lists every source without ranges');
        (new CacheRangesStore($this->pool, str_repeat('a', 32)))->save(Make::ranges());
        self::assertSame(CatalogStatus::SHARED_REFUSED, $this->catalogStatus()->sharedState());
        $short = new CatalogStatus(new StaticCatalogData(), new CacheRangesStore($this->pool, 'short'), new InMemoryStateStore(), $this->clock);
        self::assertSame(CatalogStatus::SHARED_SECRET_INVALID, $short->sharedState());
    }

    #[Test]
    public function theFileStoreStatusStillFailsOnAnUnreadableFile(): void
    {
        $broken = new class implements RangesStoreInterface {
            public function load(): array
            {
                throw new CatalogException('SNAPSHOT_UNREADABLE', 'Unreadable.');
            }

            public function save(array $ranges): void
            {
            }

            public function stamp(): ?string
            {
                return null;
            }
        };
        $this->expectException(CatalogException::class);
        (new CatalogStatus(new StaticCatalogData(), $broken, new InMemoryStateStore(), $this->clock))->sources();
    }

    /**
     * The status over the shared store.
     */
    private function catalogStatus(): CatalogStatus
    {
        return new CatalogStatus(new StaticCatalogData(), $this->store, new InMemoryStateStore(), $this->clock);
    }

    /**
     * The signing secret of the tests (low entropy, built at runtime).
     */
    private static function secret(): string
    {
        return str_repeat('k', 32);
    }

    /**
     * A fetcher answering every supported source of the test catalog.
     */
    private function complete(): FakeFetcher
    {
        return new FakeFetcher([
            Make::TRAIN_URL  => FakeFetcher::body(['192.0.2.0/24', '2001:db8:1::/48']),
            Make::SEARCH_URL => FakeFetcher::body(['198.51.100.0/24']),
            Make::AGENT_URL  => FakeFetcher::body(['203.0.113.0/24']),
        ]);
    }

    /**
     * The sync over the shared store.
     */
    private function sync(FakeFetcher $fetcher, bool $outbound = true, ?ContextLogger $logger = null): CatalogSync
    {
        return new CatalogSync(new StaticCatalogData(), $this->store, $fetcher, new InMemoryStateStore(), new RangesParser(), new PlausibilityGate(), new RecordingDispatcher(), $this->clock, logger: $logger ?? new ContextLogger(), outboundEnabled: $outbound);
    }

    /**
     * The reverse-DNS run over the shared store (one entry, verified by its PTR suffix).
     */
    private function verifier(): RdnsVerifier
    {
        $entry = new CatalogEntry('finder.crawler', 'finder', 'search_engine', 'Finder Crawler', Purpose::Search, ['FinderBot'], ['FinderBot'], false, 'yes', [], ['crawl.finder.example'], null, 'vendor');

        return new RdnsVerifier(new StaticCatalogData([$entry]), $this->store, $this->candidates, new FakeResolver(['192.0.2.1' => ['a.crawl.finder.example']], ['a.crawl.finder.example' => ['192.0.2.1']]), new RecordingDispatcher(), $this->clock, self::secret());
    }

    /**
     * A pending candidate of the entry.
     */
    private function candidate(string $address): void
    {
        $this->candidates->capture('finder.crawler', $address, $address, (new DateTimeImmutable(Make::NOW))->setTimestamp(strtotime(Make::NOW)), 100, 100);
    }
}
