<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Serves the compiled snapshot from memory (contract section 15.1). At most every `refreshSeconds` it compares the
 * store's stamp (a `stat`, no read) and rebuilds when another process wrote new ranges. If the stored ranges cannot
 * be read, it keeps the snapshot it has, or serves the catalog without ranges (every claim `declared_bot`) and logs
 * once per stamp. The cached snapshot is shared, immutable data, never request data.
 */
final class CompiledSnapshotProvider implements CatalogSnapshotProviderInterface
{
    private ?CatalogSnapshot $snapshot = null;

    private ?string $stamp = null;

    private int $checkedAt = 0;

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
        if ($this->snapshot instanceof CatalogSnapshot && $stamp === $this->stamp) {
            return $this->snapshot;
        }
        $this->stamp = $stamp; // @igor-ignore - version stamp of the shared catalog cache; never request data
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

        return $this->snapshot = new CatalogSnapshot(CatalogSync::version($this->data->version(), $ranges), $this->clock->now(), $this->data->entries(), $ranges); // @igor-ignore - shared catalog cache, replaced when the stamp changes
    }
}
