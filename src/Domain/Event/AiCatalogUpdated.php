<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * A new catalog snapshot was written (after the state rows committed).
 */
final readonly class AiCatalogUpdated
{
    /**
     * @param list<string> $updatedSources source URLs whose ranges changed
     * @param list<string> $failedSources source URLs refused or unreachable (their previous ranges were kept)
     */
    public function __construct(public string $version, public array $updatedSources, public array $failedSources)
    {
    }
}
