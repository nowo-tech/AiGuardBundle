<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;

/**
 * The decision reader of `decisions.store: none`: nothing is stored, so the admin pages list nothing.
 */
final readonly class NullDecisionReader implements DecisionReaderInterface
{
    /**
     * {@inheritDoc}
     */
    public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage
    {
        return new DecisionPage([]);
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?StoredDecision
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function aggregates(string $fromDay, string $toDay): array
    {
        return [];
    }
}
