<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Nowo\AiGuardBundle\Domain\Rdns\RdnsCandidate;
use RuntimeException;

use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function uasort;

/**
 * Reverse-DNS candidates and negatives kept in memory.
 */
final class InMemoryRdnsCandidates implements RdnsCandidateStoreInterface
{
    /** @var array<string, RdnsCandidate> */
    public array $candidates = [];

    /** @var array<string, array{entry: string, expires: DateTimeImmutable}> */
    public array $negatives = [];

    /** @var array<string, string> key => network */
    public array $networks = [];

    /** Thrown by purge() when set. */
    public ?RuntimeException $purgeFailure = null;

    public function capture(string $entryId, string $address, string $network, DateTimeImmutable $now, int $maxCandidates, int $maxPerNetwork): bool
    {
        $key = $entryId . '|' . $address;
        if (isset($this->candidates[$key]) || count(array_keys($this->networks, $entryId . '|' . $network, true)) >= $maxPerNetwork) {
            return false;
        }
        $this->candidates[$key] = new RdnsCandidate($entryId, $address, $now);
        $this->networks[$key]   = $entryId . '|' . $network;
        while (count($this->candidates) > $maxCandidates) {
            $oldest = $this->oldest(1)[0];
            unset($this->candidates[$oldest->entryId . '|' . $oldest->address], $this->networks[$oldest->entryId . '|' . $oldest->address]);
        }

        return true;
    }

    public function oldest(int $limit): array
    {
        $candidates = $this->candidates;
        uasort($candidates, static fn (RdnsCandidate $a, RdnsCandidate $b): int => $a->firstSeen <=> $b->firstSeen);

        return array_slice(array_values($candidates), 0, $limit);
    }

    public function delete(string $entryId, string $address): void
    {
        unset($this->candidates[$entryId . '|' . $address], $this->networks[$entryId . '|' . $address]);
    }

    public function isNegative(string $hash, DateTimeImmutable $now): bool
    {
        return isset($this->negatives[$hash]) && $this->negatives[$hash]['expires'] > $now;
    }

    public function markNegative(string $hash, string $entryId, DateTimeImmutable $expiresAt): void
    {
        $this->negatives[$hash] = ['entry' => $entryId, 'expires' => $expiresAt];
    }

    public function purge(DateTimeImmutable $candidatesBefore, DateTimeImmutable $now): array
    {
        if ($this->purgeFailure instanceof RuntimeException) {
            throw $this->purgeFailure;
        }
        $candidates = 0;
        foreach ($this->candidates as $key => $candidate) {
            if ($candidate->firstSeen < $candidatesBefore) {
                unset($this->candidates[$key], $this->networks[$key]);
                ++$candidates;
            }
        }
        $negatives = 0;
        foreach ($this->negatives as $hash => $negative) {
            if ($negative['expires'] <= $now) {
                unset($this->negatives[$hash]);
                ++$negatives;
            }
        }

        return ['candidates' => $candidates, 'negatives' => $negatives];
    }
}
