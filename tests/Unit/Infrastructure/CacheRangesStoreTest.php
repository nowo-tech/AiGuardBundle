<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CompiledSnapshotProvider;
use Nowo\AiGuardBundle\Infrastructure\Catalog\RangesJsonCodec;
use Nowo\AiGuardBundle\Tests\Support\ContextLogger;
use Nowo\AiGuardBundle\Tests\Support\HookedCachePool;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

use function array_count_values;
use function array_keys;
use function preg_match;
use function substr;

/**
 * 0.3 (Beacon spec 298): the ranges in a shared PSR-6 pool, data then generation marker, read by several pods.
 */
final class CacheRangesStoreTest extends TestCase
{
    private HookedCachePool $pool;

    protected function setUp(): void
    {
        $this->pool = new HookedCachePool(new ArrayAdapter());
    }

    #[Test]
    public function roundTripsWithADataItemThenAMarker(): void
    {
        $store = new CacheRangesStore($this->pool);
        self::assertSame([], $store->load(), 'nothing saved: like a missing file');
        self::assertNull($store->stamp());

        $store->save(Make::ranges());
        self::assertSame(['nowo_ai_guard.ranges', 'nowo_ai_guard.ranges.generation'], $this->pool->saved, 'one data write, then the marker');
        $stamp = $store->stamp();
        self::assertNotNull($stamp);
        self::assertSame(1, preg_match('/^[0-9]{16}-[0-9a-f]{16}$/D', $stamp));

        $loaded = (new CacheRangesStore($this->pool))->load();
        self::assertSame([Make::TRAIN_URL, Make::SEARCH_URL, Make::AGENT_URL], array_keys($loaded));
        self::assertTrue($loaded[Make::TRAIN_URL]->ranges->contains('2001:db8:1::1'));
        self::assertSame('h1', $loaded[Make::TRAIN_URL]->contentHash);
        self::assertSame(Make::NOW, $loaded[Make::TRAIN_URL]->fetchedAt->format('Y-m-d H:i:s'));

        // A custom key keeps its own pair of items.
        $other = new CacheRangesStore($this->pool, 'tenant_a.ranges');
        self::assertSame([], $other->load());
        $other->save([]);
        self::assertSame([], $other->load());
        self::assertNotSame($stamp, $other->stamp());
    }

    #[Test]
    public function theGenerationGrowsWithTimeAndNamesTheContent(): void
    {
        $first  = CacheRangesStore::generation('a');
        $second = CacheRangesStore::generation('a');
        self::assertLessThanOrEqual(0, substr($first, 0, 16) <=> substr($second, 0, 16), 'a later write never has a smaller generation');
        self::assertSame(substr($first, 17), substr($second, 17), 'same content, same hash');
        self::assertNotSame(substr($first, 17), substr(CacheRangesStore::generation('b'), 17));
    }

    #[Test]
    public function keysOutsideThePsr6SafeSetAreRefused(): void
    {
        $this->expectException(CatalogException::class);
        $this->expectExceptionMessage('cache key');

        new CacheRangesStore($this->pool, 'a{b}');
    }

    #[Test]
    public function aValueThatIsNotARangesDocumentIsUnreadable(): void
    {
        $store = new CacheRangesStore($this->pool);
        foreach (['no newline', "bad-generation\n{}", "0000000000000001-0123456789abcdef\n{\"format\":2}", 42] as $value) {
            $this->pool->inner->save($this->pool->inner->getItem('nowo_ai_guard.ranges')->set($value));
            try {
                $store->load();
                self::fail('Expected SNAPSHOT_UNREADABLE.');
            } catch (CatalogException $exception) {
                self::assertSame('SNAPSHOT_UNREADABLE', $exception->errorCode());
            }
        }
        $this->pool->inner->save($this->pool->inner->getItem('nowo_ai_guard.ranges.generation')->set('not a generation'));
        self::assertNull($store->stamp(), 'a marker of another shape is no stamp');
    }

    #[Test]
    public function anUnreachablePoolFailsNeutrallyAndOnlyAfterAGenerationWasSeen(): void
    {
        $logger = new ContextLogger();
        $store  = new CacheRangesStore($this->pool, logger: $logger, keepLastGood: true);
        $store->save(Make::ranges());

        $this->pool->broken = true;
        self::assertNull($store->stamp());
        try {
            $store->load();
            self::fail('Expected SNAPSHOT_UNAVAILABLE.');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNAVAILABLE', $exception->errorCode());
        }
        try {
            $store->save([]);
            self::fail('Expected SNAPSHOT_UNWRITABLE.');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNWRITABLE', $exception->errorCode());
        }
        self::assertSame(['warning'], array_keys(array_count_values($logger->levels)));
        self::assertStringNotContainsString('hunter2', $logger->dump());
        self::assertStringNotContainsString('redis.internal', $logger->dump());
        self::assertStringContainsString('"exception_class":"RuntimeException"', $logger->dump());

        // The adapter swallowed the error (a miss): after a generation was seen, that is "unavailable", not "empty".
        $this->pool->broken = false;
        $this->pool->inner->clear();
        try {
            $store->load();
            self::fail('Expected SNAPSHOT_UNAVAILABLE.');
        } catch (CatalogException $exception) {
            self::assertSame('SNAPSHOT_UNAVAILABLE', $exception->errorCode());
        }
        // A reader that never saw a generation (a fresh pod) and every writer read "nothing saved": the catalog without
        // ranges, and a refresher fetches every source again after an eviction.
        self::assertSame([], (new CacheRangesStore($this->pool, keepLastGood: true))->load());
        $writer = new CacheRangesStore($this->pool);
        $writer->save(Make::ranges());
        $this->pool->inner->clear();
        self::assertSame([], $writer->load());
    }

    #[Test]
    public function aRefusedSaveIsUnwritable(): void
    {
        $this->pool->refuse = true;
        $this->expectException(CatalogException::class);
        $this->expectExceptionMessage('cannot be written');

        (new CacheRangesStore($this->pool, logger: new ContextLogger()))->save(Make::ranges());
    }

    #[Test]
    public function twoRefreshersAtOnceLeaveOneCompleteValue(): void
    {
        $a     = new CacheRangesStore($this->pool);
        $b     = new CacheRangesStore($this->pool);
        $older = Make::ranges(new DateTimeImmutable('2026-12-16 10:00:00'));
        $newer = [Make::TRAIN_URL => new SourceRanges(new RangeSource(Make::TRAIN_URL, RangeSource::PREFIXES_JSON), IpRangeSet::fromStrings(['10.9.0.0/16']), new DateTimeImmutable(Make::NOW), 'hb')];
        // A writes its data; before its marker, B writes data and marker: A's marker lands last.
        $this->pool->beforeSave = function (string $key) use ($b, $newer): void {
            self::assertSame('nowo_ai_guard.ranges', $key);
            $this->pool->beforeSave = static function (string $key) use ($b, $newer): void {
                self::assertSame('nowo_ai_guard.ranges.generation', $key);
                $b->save($newer);
            };
        };
        $a->save($older);
        self::assertSame(['nowo_ai_guard.ranges', 'nowo_ai_guard.ranges', 'nowo_ai_guard.ranges.generation', 'nowo_ai_guard.ranges.generation'], $this->pool->saved);

        // The data is B's whole value, never a mix; a pod reading it gets exactly B's ranges.
        $read = (new CacheRangesStore($this->pool))->load();
        self::assertSame([Make::TRAIN_URL], array_keys($read));
        self::assertSame('hb', $read[Make::TRAIN_URL]->contentHash);
        self::assertTrue($read[Make::TRAIN_URL]->ranges->contains('10.9.1.1'));

        // Each data item is written with one save: a reader sees the old value or the new one.
        $raw = $this->pool->inner->getItem('nowo_ai_guard.ranges')->get();
        self::assertIsString($raw);
        $document = RangesJsonCodec::encode($newer);
        self::assertNotSame('', $document);
        self::assertStringEndsWith($document, $raw);
    }

    #[Test]
    public function twoPodsShareOnePoolAndCheckTheMarkerAtMostEveryRefreshInterval(): void
    {
        $clock  = new MockClock(Make::NOW);
        $writer = new CacheRangesStore($this->pool);
        $podA   = new CompiledSnapshotProvider(new StaticCatalogData(), new CacheRangesStore($this->pool, keepLastGood: true), $clock, 5);
        $podB   = new CompiledSnapshotProvider(new StaticCatalogData(), new CacheRangesStore($this->pool, keepLastGood: true), $clock, 5);
        self::assertSame([], $podA->current()->sources());
        self::assertSame([], $podB->current()->sources());

        $writer->save(Make::ranges());
        $this->pool->reads = [];
        $clock->sleep(4);
        $podA->current();
        $podB->current();
        self::assertSame([], $this->pool->reads, 'within refresh_seconds no pool read at all');

        $clock->sleep(1);
        $a = $podA->current();
        $b = $podB->current();
        self::assertCount(3, $a->sources());
        self::assertSame($a->version, $b->version, 'both pods compile the same ranges');
        self::assertSame(['nowo_ai_guard.ranges.generation', 'nowo_ai_guard.ranges', 'nowo_ai_guard.ranges.generation', 'nowo_ai_guard.ranges'], $this->pool->reads, 'marker, then data, per pod');

        // Unchanged generation: one marker read per pod and interval, the same compiled snapshot (worker memo).
        $this->pool->reads = [];
        $clock->sleep(5);
        self::assertSame($a, $podA->current());
        self::assertSame(['nowo_ai_guard.ranges.generation'], $this->pool->reads);

        // The shared store goes away (throws, then answers misses): each pod keeps its last good copy.
        $this->pool->broken = true;
        $clock->sleep(CompiledSnapshotProvider::RELOAD_SECONDS);
        self::assertSame($a, $podA->current());
        self::assertSame($b, $podB->current());
        $this->pool->broken = false;
        $this->pool->inner->clear();
        $clock->sleep(CompiledSnapshotProvider::RELOAD_SECONDS);
        self::assertSame($a, $podA->current());
        self::assertSame($b, $podB->current());

        // Back with a new generation: both pods pick it up on their next check.
        $writer->save(Make::ranges(new DateTimeImmutable('2026-12-17 11:00:00')));
        $clock->sleep(5);
        self::assertNotSame($a, $podA->current());
        self::assertSame($podA->current()->version, $podB->current()->version);
        self::assertSame('2026-12-17 11:00:00', $podB->current()->sources()[Make::TRAIN_URL]->fetchedAt->format('Y-m-d H:i:s'));
    }
}
