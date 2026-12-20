<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Rdns;

use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Psr\Clock\ClockInterface;

use function in_array;

/**
 * Lists the address of a request whose verdict waits for its reverse-DNS check (`RDNS_PENDING`, 0.2.1, Q-AG2-7) as a
 * candidate of the next verify run. Called after the response (`kernel.terminate`), never before it; any other
 * verdict is ignored, so no other address is ever kept. Stateless.
 */
final readonly class RdnsCandidateCapture
{
    /**
     * Creates the capture.
     */
    public function __construct(private RdnsCandidateStoreInterface $candidates, private ClockInterface $clock, private int $maxCandidates = 5_000)
    {
    }

    /**
     * Whether a verdict waits for its reverse-DNS check.
     */
    public static function pending(Verdict $verdict): bool
    {
        return $verdict->entryId !== null && in_array(RequestClassifier::RDNS_PENDING, $verdict->evidence, true);
    }

    /**
     * Adds the candidate of a pending verdict; returns whether one was handed to the store.
     */
    public function capture(Verdict $verdict, string $clientIp): bool
    {
        $address = RdnsAddress::canonical($clientIp);
        if (!self::pending($verdict) || $verdict->entryId === null || $address === null) {
            return false;
        }
        $this->candidates->capture($verdict->entryId, $address, $this->clock->now(), $this->maxCandidates);

        return true;
    }
}
