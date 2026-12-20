<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Appeal;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\PolicyAuditor;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Decision\DecisionFilter;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;
use Nowo\AiGuardBundle\Domain\Event\AiAppealResolved;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function mb_strlen;
use function min;

/**
 * The admin review of the appeals (0.2 S4). Approve and reject need a reply (1–500 characters, plain text, shown to
 * the appellant on their status page) and the version the page showed (a change made meanwhile is refused). An
 * approval can create a prefix allow entry for the appellant's network (the stable key the appeal kept, never an
 * address) through the allowlist manager's validator, in the zone the admin picks (default: the decision's), for
 * `appeals.allow_days` (capped by `allowlist.max_days`): never for a spoofed claim. The appeal update, the copied
 * decision summary and the allow entry are one write unit; then the audit entries (`appeal.approve|reject`,
 * `allow_entry.create`), the snapshot compile, `AiPolicyChanged` and `AiAppealResolved`. Stateless.
 */
final readonly class AppealReviewer
{
    /** Longest reply. */
    public const NOTE_MAX = 500;

    /**
     * Creates the reviewer.
     */
    public function __construct(
        private AppealStoreInterface $store,
        private DecisionReaderInterface $decisions,
        private AllowlistManager $allowlist,
        private AllowEntriesStoreInterface $entries,
        private WriteRunnerInterface $writes,
        private PolicyAuditor $auditor,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private AiGuardConfigProviderInterface $config,
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The decision an appeal is about: its copied summary's row, or the row of its reference when the summary was not
     * copied yet (the decision may have arrived later through the async transport); null when there is none.
     */
    public function decisionOf(Appeal $appeal): ?StoredDecision
    {
        if ($appeal->decisionId !== null) {
            return $this->decisions->find($appeal->decisionId);
        }
        $reference = DecisionReference::normalize($appeal->reference);

        return $reference instanceof DecisionReference ? $this->decisions->page(new DecisionFilter(reference: $reference), null, 1)->rows[0] ?? null : (null);
    }

    /**
     * The default expiry of an approval's allow entry, in days.
     */
    public function allowDays(): int
    {
        try {
            $days = $this->config->settings()->appealsAllowDays;
        } catch (Throwable $exception) {
            $this->logger->error('AI guard settings unavailable; using the configured appeal allow days.', ['exception' => $exception::class]);
            $days = $this->fallback->appealsAllowDays;
        }

        return min($days, $this->allowlist->maxDays());
    }

    /**
     * The longest expiry of an allow entry, in days.
     */
    public function maxDays(): int
    {
        return $this->allowlist->maxDays();
    }

    /**
     * Approves an open appeal shown at `$version`, with an allow entry for the appellant's network when `$allow`.
     *
     * @param string|null $zone the zone of the allow entry (null: every zone)
     *
     * @throws AppealException invalid reply, spoofed claim, not found, not open or stale
     * @throws AllowEntryException invalid days or zone, or an entry in force already covers the network
     */
    public function approve(Appeal $appeal, int $version, string $note, bool $allow, ?string $zone, int $days, ActorRef $actor): Appeal
    {
        $note     = self::note($note);
        $decision = $this->decisionOf($appeal);
        $entry    = null;
        if ($allow) {
            if ($appeal->verdictClass === VerdictClass::SpoofedBot->value || $decision?->verdictClass === VerdictClass::SpoofedBot->value) {
                throw AppealException::spoofed();
            }
            $tenant = $appeal->tenant ?? $decision?->tenant;
            $entry  = $this->allowlist->forAppeal($appeal->allowKey, $zone, $tenant === null ? null : new TenantRef($tenant), 'Appeal ' . $appeal->reference, $days, $actor, $appeal->id);
        }
        $now = $this->clock->now();
        // @igor-ignore - called at once inside one write unit; nothing kept
        $resolved = $this->writes->write(function () use ($appeal, $version, $note, $entry, $decision, $actor, $now): Appeal {
            if (!$appeal->hasDecision() && $decision instanceof StoredDecision) {
                $this->store->attachDecision($appeal->id, $decision);
            }
            $resolved = $this->store->resolve($appeal->id, $version, AppealStatus::Approved, $actor->id, $note, $entry?->id, $now);
            if ($entry instanceof AllowEntry) {
                $this->entries->create($entry, $now);
            }

            return $resolved;
        });
        if ($entry instanceof AllowEntry) {
            $this->allowlist->stored($entry);
        }
        $this->resolved(AuditEntry::APPEAL_APPROVE, $resolved, $actor);

        return $resolved;
    }

    /**
     * Rejects an open appeal shown at `$version`.
     *
     * @throws AppealException invalid reply, not found, not open or stale
     */
    public function reject(Appeal $appeal, int $version, string $note, ActorRef $actor): Appeal
    {
        $note     = self::note($note);
        $resolved = $this->store->resolve($appeal->id, $version, AppealStatus::Rejected, $actor->id, $note, null, $this->clock->now());
        $this->resolved(AuditEntry::APPEAL_REJECT, $resolved, $actor);

        return $resolved;
    }

    /**
     * Audit and event after the commit.
     */
    private function resolved(string $action, Appeal $appeal, ActorRef $actor): void
    {
        $this->auditor->record(new AuditEntry($action, $actor->id, $appeal->id, $appeal->tenant, ['status' => AppealStatus::Open->value], [
            'status'      => $appeal->status->value,
            'zone'        => $appeal->zone,
            'allow_entry' => $appeal->allowEntryId !== null,
        ]));
        try {
            $this->events->dispatch(new AiAppealResolved($appeal->id, $appeal->status->value, $appeal->zone, $appeal->allowEntryId));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard appeal listener failed; the review is kept.', ['exception' => $exception::class]);
        }
    }

    /**
     * The reply as stored: plain text, 1..500 characters.
     *
     * @throws AppealException
     */
    private static function note(string $note): string
    {
        $note = AppealSubmitter::plainText($note);
        if ($note === '' || mb_strlen($note) > self::NOTE_MAX) {
            throw AppealException::invalid('note');
        }

        return $note;
    }
}
