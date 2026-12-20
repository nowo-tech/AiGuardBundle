<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function hash;
use function implode;

/**
 * Serves the compiled snapshot from memory (contract section 15.1). At most every `refreshSeconds` it compares the
 * store's stamp (a `stat`, no read) and rebuilds when another process wrote new ranges. A replaced file can get back
 * the inode of an older one with the same mtime second and size (ZNS-I3), so the ranges are also read again at least
 * every {@see self::RELOAD_SECONDS} seconds whatever the stamp, and the snapshot is rebuilt only when what it is
 * built from changes. If the stored ranges cannot be read, it keeps the snapshot it has, or serves the catalog without ranges
 * (every claim `declared_bot`) and logs. The cached snapshot is shared, immutable data, never request data.
 */
final class CompiledSnapshotProvider implements CatalogSnapshotProviderInterface
{
    /** Longest time a snapshot is served without reading the ranges again, whatever the stamp. */
    public const RELOAD_SECONDS = 60;

    private ?CatalogSnapshot $snapshot = null;

    private ?string $stamp = null;

    private int $checkedAt = 0;

    private int $loadedAt = 0;

    private ?string $fingerprint = null;

    /**
     * Creates the compiled snapshot provider.
     */
    public function __construct(
        private readonly CatalogDataInterface $data,
        private readonly RangesStoreInterface $store,
        private readonly ClockInterface $clock,
        private readonly int $refreshSeconds = 5,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): CatalogSnapshot
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->snapshot instanceof CatalogSnapshot && $now - $this->checkedAt < $this->refreshSeconds) {
            return $this->snapshot;
        }
        // @igor-ignore - version-checked cache of the shared catalog; it never holds request data.
        $this->checkedAt = $now;
        $stamp           = $this->store->stamp();
        if ($this->snapshot instanceof CatalogSnapshot && $stamp === $this->stamp && $now - $this->loadedAt < self::RELOAD_SECONDS) {
            return $this->snapshot;
        }
        $this->stamp    = $stamp; // @igor-ignore - version stamp of the shared catalog cache; never request data
        $this->loadedAt = $now; // @igor-ignore - time of the last read of the shared catalog cache; never request data
        try {
            $ranges = $this->store->load();
        } catch (CatalogException $exception) {
            $this->logger->error('AI guard stored ranges unreadable; using the previous snapshot or the catalog without ranges.', ['code' => $exception->errorCode()]);
            $ranges = null;
        }
        if ($ranges === null && $this->snapshot instanceof CatalogSnapshot) {
            return $this->snapshot;
        }
        $ranges ??= [];
        $fingerprint = self::fingerprint($ranges);
        if ($this->snapshot instanceof CatalogSnapshot && $fingerprint === $this->fingerprint) {
            return $this->snapshot;
        }
        $this->fingerprint = $fingerprint; // @igor-ignore - content fingerprint of the shared catalog cache; never request data

        return $this->snapshot = new CatalogSnapshot(CatalogSync::version($this->data->version(), $ranges), $this->clock->now(), $this->data->entries(), $ranges); // @igor-ignore - shared catalog cache, replaced when the ranges change
    }

    /**
     * What the snapshot is built from: per source its URL, content hash and fetch time (a re-sync of the same feed
     * changes the time, which the freshness check reads).
     *
     * @param array<string, SourceRanges> $ranges
     */
    private static function fingerprint(array $ranges): string
    {
        $parts = [];
        foreach ($ranges as $url => $item) {
            $parts[] = $url . ' ' . $item->contentHash . ' ' . $item->fetchedAt->getTimestamp();
        }

        return hash('sha256', implode("\n", $parts));
    }
}
