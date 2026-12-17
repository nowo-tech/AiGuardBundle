<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;

/**
 * The sync history of `decisions.store: none`: not kept (the sync still logs and dispatches its events).
 */
final readonly class NullCatalogStateStore implements CatalogStateStoreInterface
{
    /**
     * {@inheritDoc}
     */
    public function record(array $states): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function latest(): array
    {
        return [];
    }

    /**
     * {@inheritDoc}
     */
    public function trim(int $keepPerSource): int
    {
        return 0;
    }
}
