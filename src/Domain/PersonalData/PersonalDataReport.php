<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\PersonalData;

/**
 * What the bundle holds about a subject, by table (`appeals`, `allow_entries`, `decisions`), and for an export the
 * records themselves (appeals: id, reference, dates, status, message, contact e-mail, reply).
 */
final readonly class PersonalDataReport
{
    /**
     * @param array<string, int> $counts rows per table
     * @param list<array<string, scalar|null>> $records the exported records (empty for a count or an erasure)
     */
    public function __construct(public array $counts, public array $records = [])
    {
    }

    /**
     * The total of every table.
     */
    public function total(): int
    {
        $total = 0;
        foreach ($this->counts as $count) {
            $total += $count;
        }

        return $total;
    }
}
