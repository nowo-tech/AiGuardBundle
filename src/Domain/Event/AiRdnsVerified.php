<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * A reverse-DNS verify run checked addresses claiming a catalog entry (0.2.1; ids and counts only, after the ranges
 * file was written).
 */
final readonly class AiRdnsVerified
{
    /**
     * @param int $verified addresses verified in this run
     * @param int $rejected addresses that failed the check in this run
     * @param int $total verified addresses of the entry now in force
     */
    public function __construct(public string $entryId, public int $verified, public int $rejected, public int $total)
    {
    }
}
