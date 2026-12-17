<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;

/**
 * A sync-history store that cannot be read or trimmed.
 */
final readonly class BrokenStateStore implements CatalogStateStoreInterface
{
    public function record(array $states): void
    {
    }

    public function latest(): array
    {
        throw new CatalogException('STATE_UNREADABLE', 'Unreadable.');
    }

    public function trim(int $keepPerSource): int
    {
        throw new CatalogException('STATE_UNWRITABLE', 'Unwritable.');
    }
}
