<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\SharedRangesStoreInterface;

/**
 * The stored ranges a writer updates (0.3, audit ZPP-1). From a shared store ({@see SharedRangesStoreInterface}) it is
 * the whole current copy, or null when the store holds nothing at all; any other store answers its `load()` (a missing
 * file is `[]`, as before). A writer that would publish only part of the set (one source, an import, the reverse-DNS
 * run, a full sync with a failed feed) refuses over null with {@see self::empty()}. Stateless.
 */
final class RangesBase
{
    /** Code of the refusal over an empty shared store. */
    public const EMPTY = 'SNAPSHOT_EMPTY';

    /**
     * The copy to update, or null when the shared store is empty.
     *
     * @throws CatalogException when the store cannot be read
     *
     * @return array<string, SourceRanges>|null
     */
    public static function load(RangesStoreInterface $store): ?array
    {
        return $store instanceof SharedRangesStoreInterface ? $store->loadBase() : $store->load();
    }

    /**
     * The refusal of a partial write over an empty shared store.
     */
    public static function empty(): CatalogException
    {
        return new CatalogException(self::EMPTY, 'The shared AI crawler ranges are empty: run a full nowo:ai-guard:catalog:sync (every feed fetched) first.');
    }
}
