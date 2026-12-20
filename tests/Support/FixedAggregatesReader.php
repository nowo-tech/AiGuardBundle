<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;

/**
 * Decision reader of the unit tests: fixed aggregates, remembers the days asked.
 */
final class FixedAggregatesReader implements DecisionReaderInterface
{
    /** @var list<string> */
    public array $days = [];

    /**
     * @param list<DailyAggregate> $aggregates
     */
    public function __construct(private readonly array $aggregates = [])
    {
    }

    public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage
    {
        return new DecisionPage([]);
    }

    public function find(string $id): ?StoredDecision
    {
        return null;
    }

    public function aggregates(string $fromDay, string $toDay): array
    {
        $this->days = [$fromDay, $toDay];

        return $this->aggregates;
    }
}
