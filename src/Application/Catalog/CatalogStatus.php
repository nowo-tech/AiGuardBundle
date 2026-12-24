<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\SharedRangesStoreInterface;
use Psr\Clock\ClockInterface;

/**
 * Catalog health for the console and health checks (contract section 17.4): per source the age of the accepted
 * ranges and the last outcome; `degraded` when a readable source has no ranges, ranges older than `max_age`, or a
 * failed last sync.
 */
final readonly class CatalogStatus
{
    /**
     * Creates the catalog status.
     */
    public function __construct(
        private CatalogDataInterface $data,
        private RangesStoreInterface $store,
        private CatalogStateStoreInterface $states,
        private ClockInterface $clock,
        private int $maxAgeSeconds = 1_209_600,
    ) {
    }

    /**
     * The status of every source.
     *
     * @return list<SourceStatus>
     */
    public function sources(): array
    {
        $accepted = $this->store->load();
        $latest   = $this->states->latest();
        $now      = $this->clock->now()->getTimestamp();
        $sources  = [];
        $entries  = [];
        foreach ($this->data->entries() as $entry) {
            foreach ($entry->rangeSources as $source) {
                $sources[$source->url] ??= $source;
                $entries[$source->url][] = $entry->id;
            }
        }
        $status = [];
        foreach ($sources as $url => $source) {
            $ranges   = $accepted[$url] ?? null;
            $stale    = $source->isSupported() && ($ranges === null || $now - $ranges->fetchedAt->getTimestamp() > $this->maxAgeSeconds);
            $status[] = new SourceStatus($url, $source->format, $entries[$url], $ranges?->fetchedAt, $ranges?->ranges->count() ?? 0, $latest[$url] ?? null, $stale, $source->isSupported());
        }

        return $status;
    }

    /**
     * `ok` or `degraded`.
     *
     * @param list<SourceStatus> $sources
     */
    public static function overall(array $sources): string
    {
        foreach ($sources as $source) {
            if ($source->stale || $source->lastState?->status === 'failed') {
                return 'degraded';
            }
        }

        return 'ok';
    }

    /**
     * 0.3: whether the shared store (`catalog.store: cache`) has no generation marker: nothing was synced yet, or the
     * pool was flushed or evicted it (a `default_lifetime`, an eviction policy). Pods that read a generation keep their
     * copy, new pods start without ranges, and partial writers refuse until a full sync runs.
     */
    public function sharedMarkerMissing(): bool
    {
        return $this->store instanceof SharedRangesStoreInterface && $this->store->stamp() === null;
    }

    /**
     * The catalog data version.
     */
    public function dataVersion(): string
    {
        return $this->data->version();
    }
}
