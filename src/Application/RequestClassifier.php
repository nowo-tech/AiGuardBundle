<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Confidence;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Signal;
use Nowo\AiGuardBundle\Domain\Model\SignalKind;
use Nowo\AiGuardBundle\Domain\Model\Stage;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Domain\Port\DetectorInterface;
use Psr\Clock\ClockInterface;

use function array_keys;
use function array_slice;
use function array_values;
use function arsort;
use function count;
use function exp;
use function log;
use function max;
use function min;

/**
 * Identity first, guesses second (contract section 4.2): a User-Agent token verified against the operator's published
 * ranges, found outside them (spoofed), or unverifiable (declared); an address inside an agent's ranges; otherwise the
 * evidence of the host's detectors, scored. Stateless; no database, no network.
 */
final readonly class RequestClassifier
{
    /** Weight of two operators' tokens in one User-Agent. */
    private const CONFLICT_WEIGHT = 3.0;

    /** Evidence of a claim waiting for its reverse-DNS check (0.2.1). */
    public const RDNS_PENDING = 'RDNS_PENDING';

    /**
     * @param iterable<DetectorInterface> $detectors evidence detectors (SPI)
     * @param int $maxAgeSeconds ranges older than this cannot prove a spoof (contract 4.2 step 3)
     * @param array<string, float> $evidenceWeights weight per evidence code, replacing the detector's weight
     * @param int|null $rdnsTtl seconds a reverse-DNS verification counts (`rdns.positive_ttl`); null = `rdns` off
     */
    public function __construct(
        private iterable $detectors,
        private ClockInterface $clock,
        private int $maxAgeSeconds = 1_209_600,
        private array $evidenceWeights = [],
        private ?int $rdnsTtl = null,
    ) {
    }

    /**
     * The verdict of a request.
     */
    public function classify(RequestFacts $facts, CatalogSnapshot $snapshot, Scoring $scoring): Verdict
    {
        $now     = $this->clock->now();
        $matched = [];
        foreach ($snapshot->matchUserAgent($facts->userAgent) as $id) {
            $entry = $snapshot->entry($id);
            if ($entry instanceof CatalogEntry) {
                $matched[$entry->operatorId][] = $entry;
            }
        }
        if (count($matched) === 1) {
            return $this->declared(array_values($matched)[0], $facts, $snapshot, $now);
        }
        $signals = [];
        if (count($matched) > 1) {
            $signals[] = new Signal('ua_catalog', SignalKind::Evidence, 'UA_CONFLICT', null, self::CONFLICT_WEIGHT);
        } else {
            $agent = $snapshot->agentByNetwork($facts->clientIp);
            if ($agent instanceof CatalogEntry) {
                return $this->verdict(VerdictClass::AttributedAgent, $agent, new Confidence(0.75, Band::Medium), ['IP_RANGE:' . $agent->id], $snapshot, $now);
            }
        }
        foreach ($this->detectors as $detector) {
            foreach ($detector->detect($facts) as $signal) {
                $signals[] = $signal;
            }
        }

        return $this->scored($signals, $scoring, $snapshot, $now);
    }

    /**
     * Steps 2–4 for the entries of one operator found in the User-Agent.
     *
     * @param list<CatalogEntry> $entries
     */
    private function declared(array $entries, RequestFacts $facts, CatalogSnapshot $snapshot, DateTimeImmutable $now): Verdict
    {
        foreach ($entries as $entry) {
            $ranges = $snapshot->rangesOf($entry->id);
            if ($ranges instanceof IpRangeSet && $ranges->contains($facts->clientIp)) {
                return $this->verdict(VerdictClass::VerifiedBot, $entry, Confidence::certain(), ['UA_TOKEN:' . $entry->id, 'IP_RANGE:' . $entry->id], $snapshot, $now);
            }
            $verifiedAt = $this->rdnsTtl !== null && $entry->verifiesByReverseDns() ? $snapshot->rdnsVerifiedAt($entry->id, $facts->clientIp) : null;
            if ($verifiedAt !== null && $now->getTimestamp() - $verifiedAt <= $this->rdnsTtl) {
                return $this->verdict(VerdictClass::VerifiedBot, $entry, Confidence::certain(), ['UA_TOKEN:' . $entry->id, 'RDNS_VERIFIED:' . $entry->id], $snapshot, $now);
            }
        }
        // Judge the first matched entry with fresh ranges, so an extra token without ranges cannot hide a spoof
        // (audit ZMG-L2); without one, the first entry with any ranges, then the first entry.
        $entry = null;
        $stale = null;
        foreach ($entries as $candidate) {
            $fetched = $snapshot->rangesFetchedAt($candidate->id);
            if (!$snapshot->rangesOf($candidate->id) instanceof IpRangeSet || !$fetched instanceof DateTimeImmutable) {
                continue;
            }
            if ($now->getTimestamp() - $fetched->getTimestamp() <= $this->maxAgeSeconds) {
                $entry = $candidate;

                break;
            }
            $stale ??= $candidate;
        }
        if (!$entry instanceof CatalogEntry) {
            $entry    = $stale ?? $entries[0];
            $evidence = $stale instanceof CatalogEntry ? ['UA_TOKEN:' . $entry->id, 'RANGES_STALE:' . $entry->id] : ['UA_TOKEN:' . $entry->id];
            if (!$stale instanceof CatalogEntry && $this->rdnsTtl !== null && $entry->verifiesByReverseDns() && $facts->clientIp !== '') {
                // Checked later by the sync (0.2.1), never here: the claim stays declared until the address is verified.
                $evidence[] = self::RDNS_PENDING;
            }

            return $this->verdict(VerdictClass::DeclaredBot, $entry, Confidence::certain(), $evidence, $snapshot, $now);
        }
        if ($facts->clientIp === '') {
            return $this->verdict(VerdictClass::DeclaredBot, $entry, Confidence::certain(), ['UA_TOKEN:' . $entry->id, 'IP_UNKNOWN'], $snapshot, $now);
        }

        return $this->verdict(VerdictClass::SpoofedBot, $entry, Confidence::certain(), ['UA_TOKEN:' . $entry->id, 'IP_OUTSIDE_PUBLISHED:' . $entry->id], $snapshot, $now);
    }

    /**
     * Step 7: evidence scoring (contract section 4.3). Only evidence signals count; per correlation group only the
     * strongest weight; score = sigmoid(logit(prior) + sum).
     *
     * @param list<Signal> $signals
     */
    private function scored(array $signals, Scoring $scoring, CatalogSnapshot $snapshot, DateTimeImmutable $now): Verdict
    {
        $groups = [];
        $codes  = [];
        foreach ($signals as $signal) {
            if ($signal->kind !== SignalKind::Evidence) {
                continue;
            }
            $weight               = max(-Signal::MAX_WEIGHT, min(Signal::MAX_WEIGHT, $this->evidenceWeights[$signal->code] ?? $signal->weight));
            $group                = $signal->groupKey();
            $groups[$group]       = isset($groups[$group]) ? max($groups[$group], $weight) : $weight;
            $codes[$signal->code] = max($codes[$signal->code] ?? $weight, $weight);
        }
        $sum = 0.0;
        foreach ($groups as $weight) {
            $sum += $weight;
        }
        $score = 1.0 / (1.0 + exp(-(log($scoring->prior / (1.0 - $scoring->prior)) + $sum)));
        $band  = Band::of($score, $scoring->mediumAt, $scoring->highAt);
        arsort($codes);
        $class = $band === Band::Low ? VerdictClass::Unknown : VerdictClass::SuspectedAutomation;

        return new Verdict($class, null, null, null, Purpose::Unknown, new Confidence(min(1.0, max(0.0, $score)), $band), array_slice(array_keys($codes), 0, Verdict::MAX_EVIDENCE), Stage::Edge, $snapshot->version, $now);
    }

    /**
     * A verdict attributed to a catalog entry.
     *
     * @param list<string> $evidence
     */
    private function verdict(VerdictClass $class, CatalogEntry $entry, Confidence $confidence, array $evidence, CatalogSnapshot $snapshot, DateTimeImmutable $now): Verdict
    {
        return new Verdict($class, $entry->id, $entry->operatorId, $entry->operatorGroup, $entry->purpose, $confidence, $evidence, Stage::Edge, $snapshot->version, $now);
    }
}
