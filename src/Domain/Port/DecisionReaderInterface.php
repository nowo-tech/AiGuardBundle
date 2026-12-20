<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\DecisionPage;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;

/**
 * Read side of the decisions for the admin pages (never used on the request path).
 */
interface DecisionReaderInterface
{
    /**
     * A page of decision rows, newest first (`created_at`, `id`), after the cursor when given.
     */
    public function page(DecisionFilter $filter, ?DecisionCursor $after, int $limit): DecisionPage;

    /**
     * One decision row by id; null when it does not exist.
     */
    public function find(string $id): ?StoredDecision;

    /**
     * The daily aggregates of a UTC day range (`Y-m-d`, both inclusive), summed per key.
     *
     * @return list<DailyAggregate>
     */
    public function aggregates(string $fromDay, string $toDay): array;
}
