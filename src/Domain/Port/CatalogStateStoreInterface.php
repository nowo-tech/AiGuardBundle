<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;

/**
 * History of catalog syncs per source (contract section 13.1 `catalog_state`).
 */
interface CatalogStateStoreInterface
{
    /**
     * Records the outcome of one sync in one write unit.
     *
     * @param list<CatalogState> $states
     */
    public function record(array $states): void;

    /**
     * The latest state per source URL.
     *
     * @return array<string, CatalogState>
     */
    public function latest(): array;

    /**
     * Keeps the newest rows per source; returns the number deleted.
     */
    public function trim(int $keepPerSource): int;
}
