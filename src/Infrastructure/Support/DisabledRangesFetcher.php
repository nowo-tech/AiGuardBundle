<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;

/**
 * The fetcher of air-gapped hosts (`catalog.outbound.enabled: false`): nothing leaves the host; use
 * `nowo:ai-guard:catalog:import`.
 */
final readonly class DisabledRangesFetcher implements RangesFetcherInterface
{
    /**
     * {@inheritDoc}
     */
    public function fetch(string $url): string
    {
        throw new CatalogException('OUTBOUND_DISABLED', 'Outbound fetching is disabled; import the ranges file instead.');
    }
}
