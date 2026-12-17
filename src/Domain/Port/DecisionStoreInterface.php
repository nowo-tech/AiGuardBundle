<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;

/**
 * Stores decisions and daily aggregates (contract section 13). Writes happen after the response (or in a Messenger
 * handler), in one write unit per decision: an optional decision row plus an atomic aggregate upsert.
 */
interface DecisionStoreInterface
{
    /**
     * Writes one decision: the row when `$record->storeRow`, and always the daily aggregate.
     */
    public function record(DecisionRecord $record): void;

    /**
     * Deletes decision rows created before a date, in chunks; returns the number deleted.
     */
    public function purgeDecisions(DateTimeImmutable $before, int $chunk = 1000): int;

    /**
     * Deletes aggregate rows of days before a date; returns the number deleted.
     */
    public function purgeAggregates(DateTimeImmutable $before): int;
}
