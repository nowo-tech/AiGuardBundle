<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RdnsCandidateStoreInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function in_array;
use function sprintf;

/**
 * Retention (contract section 13.1): decision rows after `retention.decisions_days` (default 30), daily aggregates
 * after `retention.aggregates_days` (default 400), catalog states beyond the newest per source, database allow
 * entries expired or revoked more than `retention.allow_entries_days` ago (default 90, 0.2 S2), appeals after
 * `retention.appeals_days` (default 90, 0.2 S4: open ones are closed as expired with their message and contact
 * cleared, resolved ones are deleted), reverse-DNS candidates older than `rdns.candidate_ttl` and expired negative
 * hashes (0.2.1; every row of both while `rdns.enabled` is off). Chunked deletes. When
 * a retention is invalid or unknown ({@see AiGuardSettings::$refusedRetention}) nothing is deleted for it and the others
 * still run; when the settings provider fails, every retention is unknown (REQ-RUNTIME-004 rule 9).
 */
final readonly class Purger
{
    /** Seconds past the longest negative TTL (one day): a cut-off that deletes every row. */
    private const PAST_EVERY_ROW = 2 * 86_400;

    /** Every retention setting: all unknown when the settings provider fails. */
    private const RETENTIONS = ['retention.decisions_days', 'retention.aggregates_days', 'retention.allow_entries_days', 'retention.appeals_days'];

    /**
     * Creates the purger.
     *
     * @param bool $rdnsEnabled false: the reverse-DNS tables are emptied (the check was turned off)
     */
    public function __construct(
        private DecisionStoreInterface $decisions,
        private CatalogStateStoreInterface $states,
        private AiGuardConfigProviderInterface $config,
        private ClockInterface $clock,
        private int $keepStates = 50,
        private ?AllowEntriesStoreInterface $allowEntries = null,
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private LoggerInterface $logger = new NullLogger(),
        private ?AppealStoreInterface $appeals = null,
        private ?RdnsCandidateStoreInterface $rdns = null,
        private int $candidateTtl = 86_400,
        private bool $rdnsEnabled = true,
    ) {
    }

    /**
     * Deletes what is past retention; returns the counts by kind and the retention settings it skipped.
     *
     * @return array{decisions: int, aggregates: int, catalog_states: int, allow_entries: int, appeals_expired: int, appeals: int, rdns_candidates: int, rdns_negatives: int, skipped: list<string>}
     */
    public function purge(): array
    {
        try {
            $settings = $this->config->settings();
            $kept     = $settings->refusedRetention;
        } catch (Throwable $exception) {
            $this->logger->error('AI guard settings unavailable; the retention is unknown.', ['exception' => $exception::class]);
            $settings = $this->fallback;
            $kept     = self::RETENTIONS;
        }
        if ($kept !== []) {
            $this->logger->error('AI guard retention not usable; nothing is deleted for these settings until they are fixed.', ['settings' => $kept]);
        }
        $now    = $this->clock->now();
        $counts = [
            'decisions'      => in_array('retention.decisions_days', $kept, true) ? 0 : $this->decisions->purgeDecisions($now->modify(sprintf('-%d days', $settings->decisionsRetentionDays))),
            'aggregates'     => in_array('retention.aggregates_days', $kept, true) ? 0 : $this->decisions->purgeAggregates($now->modify(sprintf('-%d days', $settings->aggregatesRetentionDays))),
            'catalog_states' => $this->states->trim($this->keepStates),
            'allow_entries'  => in_array('retention.allow_entries_days', $kept, true) ? 0 : ($this->allowEntries?->purge($now->modify(sprintf('-%d days', $settings->allowEntriesRetentionDays))) ?? 0),
        ];
        $appeals = in_array('retention.appeals_days', $kept, true) ? null : $this->appeals?->purge($now->modify(sprintf('-%d days', $settings->appealsRetentionDays)), $now);
        $appeals ??= ['expired' => 0, 'deleted' => 0];
        // Last, so the other retention runs whatever happens here (audit ZNW-v-L1). With rdns off every candidate and
        // negative goes (the cut-offs lie past any row): no raw address outlives the feature (audit ZNW-L3).
        $rdns = $this->rdns?->purge(
            new DateTimeImmutable('@' . ($this->rdnsEnabled ? $now->getTimestamp() - $this->candidateTtl : $now->getTimestamp() + self::PAST_EVERY_ROW)),
            new DateTimeImmutable('@' . ($now->getTimestamp() + ($this->rdnsEnabled ? 0 : self::PAST_EVERY_ROW))),
        ) ?? ['candidates' => 0, 'negatives' => 0];

        return $counts + [
            'appeals_expired' => $appeals['expired'],
            'appeals'         => $appeals['deleted'],
            'rdns_candidates' => $rdns['candidates'],
            'rdns_negatives'  => $rdns['negatives'],
            'skipped'         => $kept,
        ];
    }
}
