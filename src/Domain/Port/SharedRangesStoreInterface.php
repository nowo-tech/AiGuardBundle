<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;

/**
 * 0.3: a ranges store shared by several nodes (`catalog.store: cache`), whose reads can miss (an eviction, a flush, a
 * server the adapter reports as a miss). A writer must not mistake a lost copy for an empty one, or it publishes a
 * partial set that every node adopts (audit ZPP-1): partial writers (one source, an import, the reverse-DNS run)
 * update only a copy read through {@see self::loadBase()}, and refuse when there is none.
 */
interface SharedRangesStoreInterface extends RangesStoreInterface
{
    /**
     * The whole stored copy to update, or null when the shared store holds nothing at all (never written, or flushed:
     * data and generation marker both missing). Only a full sync whose feeds all succeeded may publish over null.
     *
     * @throws CatalogException `SNAPSHOT_UNAVAILABLE` when the store cannot tell (pool down, or data lost while its
     *                          marker remains), `SNAPSHOT_UNREADABLE` when the stored value is refused (format,
     *                          signature, size, implausible networks)
     *
     * @return array<string, SourceRanges>|null
     */
    public function loadBase(): ?array;
}
