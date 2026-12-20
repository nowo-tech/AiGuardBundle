<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionReferenceBackfillInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;

/**
 * The decision store of `decisions.store: none`: nothing is written (events and logs only), nothing to purge.
 */
final readonly class NullDecisionStore implements DecisionStoreInterface, DecisionReferenceBackfillInterface
{
    /**
     * {@inheritDoc}
     */
    public function record(DecisionRecord $record): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function purgeDecisions(DateTimeImmutable $before, int $chunk = 1000): int
    {
        return 0;
    }

    /**
     * {@inheritDoc}
     */
    public function purgeAggregates(DateTimeImmutable $before): int
    {
        return 0;
    }

    /**
     * {@inheritDoc}
     */
    public function backfillReferences(int $chunk = 1000, string $afterId = ''): ?string
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function missingReferences(): int
    {
        return 0;
    }
}
