<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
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
    /** Shared store states ({@see self::sharedState()}). */
    public const SHARED_OK = 'ok';

    public const SHARED_PARTIAL = 'partial';

    public const SHARED_EMPTY = 'empty';

    public const SHARED_MARKER_MISSING = 'marker_missing';

    public const SHARED_LOST = 'lost';

    public const SHARED_REFUSED = 'refused';

    public const SHARED_SECRET_INVALID = 'secret_invalid';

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
        $accepted = $this->accepted();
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
     * 0.3: the state of the shared store (`catalog.store: cache`), null for the file store.
     *
     * - {@see self::SHARED_OK}: a signed copy with ranges for every supported source;
     * - {@see self::SHARED_PARTIAL}: a copy without some supported source (published with `--allow-partial`, or a
     *   vendor never synced since);
     * - {@see self::SHARED_EMPTY}: nothing stored (never synced, or flushed);
     * - {@see self::SHARED_MARKER_MISSING}: the data is there, its generation marker is not (pods may not notice
     *   the next change until the marker is written again);
     * - {@see self::SHARED_LOST}: the data is missing while its marker remains (an eviction), or the pool is down;
     * - {@see self::SHARED_REFUSED}: the stored value is refused (signature, size, implausible networks);
     * - {@see self::SHARED_SECRET_INVALID}: the signing secret is shorter than 16 bytes.
     *
     * Every state but `ok` is degraded: run a full `catalog:sync`, or fix the secret.
     */
    public function sharedState(): ?string
    {
        if (!$this->store instanceof SharedRangesStoreInterface) {
            return null;
        }
        try {
            $base = $this->store->loadBase();
        } catch (CatalogException $exception) {
            return match ($exception->errorCode()) {
                'SNAPSHOT_UNAVAILABLE' => self::SHARED_LOST,
                'STORE_SECRET_INVALID' => self::SHARED_SECRET_INVALID,
                default                => self::SHARED_REFUSED,
            };
        }
        if ($base === null) {
            return self::SHARED_EMPTY;
        }
        if ($this->store->stamp() === null) {
            return self::SHARED_MARKER_MISSING;
        }
        foreach ($this->data->entries() as $entry) {
            foreach ($entry->rangeSources as $source) {
                if ($source->isSupported() && !isset($base[$source->url])) {
                    return self::SHARED_PARTIAL;
                }
            }
        }

        return self::SHARED_OK;
    }

    /**
     * The stored ranges; a shared store that cannot be read counts as none ({@see self::sharedState()} says why).
     *
     * @throws CatalogException when the file store cannot be read
     *
     * @return array<string, SourceRanges>
     */
    private function accepted(): array
    {
        try {
            return $this->store->load();
        } catch (CatalogException $exception) {
            if ($this->store instanceof SharedRangesStoreInterface) {
                return [];
            }

            throw $exception;
        }
    }

    /**
     * The catalog data version.
     */
    public function dataVersion(): string
    {
        return $this->data->version();
    }
}
