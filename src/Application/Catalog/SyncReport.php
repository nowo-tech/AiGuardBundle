<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;

/**
 * Outcome of a catalog sync or import: the state of every source and the snapshot version.
 */
final readonly class SyncReport
{
    /**
     * @param list<CatalogState> $states
     */
    public function __construct(public string $version, public array $states, public bool $dryRun)
    {
    }

    /**
     * Whether any source failed.
     */
    public function hasFailures(): bool
    {
        foreach ($this->states as $state) {
            if ($state->status === CatalogState::FAILED) {
                return true;
            }
        }

        return false;
    }
}
