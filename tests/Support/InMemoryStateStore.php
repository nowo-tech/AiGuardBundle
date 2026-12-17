<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;

/**
 * Sync history in memory.
 */
final class InMemoryStateStore implements CatalogStateStoreInterface
{
    /** @var list<CatalogState> */
    public array $states = [];

    public int $trimmedTo = -1;

    public function record(array $states): void
    {
        foreach ($states as $state) {
            $this->states[] = $state;
        }
    }

    public function latest(): array
    {
        $latest = [];
        foreach ($this->states as $state) {
            $latest[$state->sourceUrl] = $state;
        }

        return $latest;
    }

    public function trim(int $keepPerSource): int
    {
        $this->trimmedTo = $keepPerSource;

        return 0;
    }
}
