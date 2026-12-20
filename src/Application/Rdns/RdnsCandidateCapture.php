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
     *
     * @param string $secret key of the negative hashes (`privacy.ip_hash_secret`)
     */
    public function __construct(
        private RdnsCandidateStoreInterface $candidates,
        private ClockInterface $clock,
        private string $secret,
        private int $maxCandidates = 5_000,
        private int $maxPerNetwork = 4,
    ) {
    }

    /**
     * Whether a verdict waits for its reverse-DNS check.
     */
    public static function pending(Verdict $verdict): bool
    {
        return $verdict->entryId !== null && in_array(RequestClassifier::RDNS_PENDING, $verdict->evidence, true);
    }

    /**
     * Adds the candidate of a pending verdict; returns whether a row was written. An address that failed the check
     * within `rdns.negative_ttl` is not written again, nor one already listed or from a network (/24, /64) that has
     * `rdns.max_candidates_per_network` candidates of the entry (audit ZNW-L4).
     */
    public function capture(Verdict $verdict, string $clientIp): bool
    {
        $address = RdnsAddress::canonical($clientIp);
        if (!self::pending($verdict) || $verdict->entryId === null || $address === null) {
            return false;
        }
        $now = $this->clock->now();
        if ($this->candidates->isNegative(RdnsAddress::negativeHash($this->secret, $verdict->entryId, $address), $now)) {
            return false;
        }

        return $this->candidates->capture($verdict->entryId, $address, RdnsAddress::network($address), $now, $this->maxCandidates, $this->maxPerNetwork);
    }
}
