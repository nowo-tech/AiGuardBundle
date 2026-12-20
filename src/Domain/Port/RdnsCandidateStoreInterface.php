<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsCandidate;

/**
 * The reverse-DNS work list (0.2.1, Q-AG2-7): candidate addresses (raw, at most `rdns.candidate_ttl`) and the keyed
 * hashes of addresses that failed the check (`rdns.negative_ttl`). Written after the response and by the verify run,
 * never read on the request path.
 */
interface RdnsCandidateStoreInterface
{
    /**
     * Adds a candidate unless it is already listed; above `$maxCandidates` rows the oldest are dropped, so a flood of
     * fake claims cannot grow the table.
     */
    public function capture(string $entryId, string $address, DateTimeImmutable $now, int $maxCandidates): void;

    /**
     * The oldest candidates, at most `$limit`.
     *
     * @return list<RdnsCandidate>
     */
    public function oldest(int $limit): array;

    /**
     * Deletes a candidate (after its check, whatever the result).
     */
    public function delete(string $entryId, string $address): void;

    /**
     * Whether a keyed address hash failed the check and has not expired yet.
     */
    public function isNegative(string $hash, DateTimeImmutable $now): bool;

    /**
     * Records a keyed address hash that failed the check until `$expiresAt`.
     */
    public function markNegative(string $hash, string $entryId, DateTimeImmutable $expiresAt): void;

    /**
     * Deletes candidates first seen before `$candidatesBefore` and negatives expired at `$now`; returns the counts.
     *
     * @return array{candidates: int, negatives: int}
     */
    public function purge(DateTimeImmutable $candidatesBefore, DateTimeImmutable $now): array;
}
