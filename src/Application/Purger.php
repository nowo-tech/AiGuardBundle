<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Psr\Clock\ClockInterface;

use function sprintf;

/**
 * Retention (contract section 13.1): decision rows after `retention.decisions_days` (default 30), daily aggregates
 * after `retention.aggregates_days` (default 400), catalog states beyond the newest per source. Chunked deletes.
 */
final readonly class Purger
{
    /**
     * Creates the purger.
     */
    public function __construct(
        private DecisionStoreInterface $decisions,
        private CatalogStateStoreInterface $states,
        private AiGuardConfigProviderInterface $config,
        private ClockInterface $clock,
        private int $keepStates = 50,
    ) {
    }

    /**
     * Deletes what is past retention; returns the counts by kind.
     *
     * @return array{decisions: int, aggregates: int, catalog_states: int}
     */
    public function purge(): array
    {
        $settings = $this->config->settings();
        $now      = $this->clock->now();

        return [
            'decisions'      => $this->decisions->purgeDecisions($now->modify(sprintf('-%d days', $settings->decisionsRetentionDays))),
            'aggregates'     => $this->decisions->purgeAggregates($now->modify(sprintf('-%d days', $settings->aggregatesRetentionDays))),
            'catalog_states' => $this->states->trim($this->keepStates),
        ];
    }
}
