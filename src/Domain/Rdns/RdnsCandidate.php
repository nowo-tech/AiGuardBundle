<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Rdns;

use DateTimeImmutable;

/**
 * An address that claimed a catalog entry verified by reverse DNS and waits for its check (0.2.1, Q-AG2-7). The raw
 * address is kept at most `rdns.candidate_ttl` (24 h) and deleted after the check, whatever its result.
 */
final readonly class RdnsCandidate
{
    /**
     * @param string $address the client address in canonical text form
     */
    public function __construct(public string $entryId, public string $address, public DateTimeImmutable $firstSeen)
    {
    }
}
