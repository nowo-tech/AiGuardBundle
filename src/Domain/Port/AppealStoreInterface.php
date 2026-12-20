<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Appeal\AppealFilter;
use Nowo\AiGuardBundle\Domain\Appeal\AppealPage;
use Nowo\AiGuardBundle\Domain\Appeal\AppealStatus;
use Nowo\AiGuardBundle\Domain\Appeal\RuleAcceptance;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Decision\StoredDecision;

/**
 * Appeals (0.2 S4): written by the public appeal form and the admin review, never read on the request path. One open
 * appeal per reference: a second submission while one is open is merged into it (its count grows), also under
 * concurrent submissions. Every write is one write unit.
 */
interface AppealStoreInterface
{
    /**
     * Stores a new appeal, or merges it into the appeal already open for its reference; returns the stored appeal
     * (`submissions` > 1 after a merge).
     */
    public function submit(Appeal $appeal): Appeal;

    /**
     * Copies the summary of the decision (zone, tenant, class, operator, reason, rule, action) into an appeal that
     * has none yet.
     */
    public function attachDecision(string $id, StoredDecision $decision): void;

    /**
     * One appeal, or null.
     */
    public function find(string $id): ?Appeal;

    /**
     * A page of appeals, newest first (`created_at`, `id`).
     */
    public function page(AppealFilter $filter, ?DecisionCursor $after, int $limit): AppealPage;

    /**
     * How many appeals are open.
     */
    public function countOpen(): int;

    /**
     * The newest appeal of a reference sent from a network (its stable key), or null: the appellant's status page.
     */
    public function latestFor(string $reference, string $allowKey): ?Appeal;

    /**
     * Resolves an open appeal shown at `$version`; returns the resolved appeal.
     *
     * @param AppealStatus::Approved|AppealStatus::Rejected $status
     *
     * @throws AppealException not found, not open, or stale
     */
    public function resolve(string $id, int $version, AppealStatus $status, string $actor, string $note, ?string $allowEntryId, DateTimeImmutable $now): Appeal;

    /**
     * Resolved appeals per rule since a time (approved and rejected; expired ones are not answers).
     *
     * @return list<RuleAcceptance>
     */
    public function acceptance(DateTimeImmutable $since): array;

    /**
     * Retention: open appeals created before the cutoff are closed as `expired` (message and contact cleared),
     * resolved ones resolved before it are deleted, in chunks.
     *
     * @return array{expired: int, deleted: int}
     */
    public function purge(DateTimeImmutable $before, DateTimeImmutable $now): array;
}
