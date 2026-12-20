<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

/**
 * Writes the `reference` of decision rows stored before 0.2. The reference is derived from the id, so the backfill is
 * idempotent and safe to interrupt; it walks the rows by id.
 */
interface DecisionReferenceBackfillInterface
{
    /**
     * Fills the reference of up to `$chunk` rows without one whose id sorts after `$afterId`; returns the last id
     * read, or null when no such row is left.
     */
    public function backfillReferences(int $chunk = 1000, string $afterId = ''): ?string;

    /**
     * Rows that still have no reference.
     */
    public function missingReferences(): int;
}
