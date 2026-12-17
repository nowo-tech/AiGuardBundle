<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;

/**
 * The current compiled catalog for the request path: no database, no network; a new snapshot is built only when the
 * stored ranges changed.
 */
interface CatalogSnapshotProviderInterface
{
    /**
     * The current snapshot.
     */
    public function current(): CatalogSnapshot;
}
