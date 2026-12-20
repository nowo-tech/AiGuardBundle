<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryPage;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;

/**
 * Database allow entries (0.2 S2): written by the admin pages, the console and approved appeals, never read on the
 * request path (the snapshot writer compiles them into a file). Every write is one write unit.
 */
interface AllowEntriesStoreInterface
{
    /**
     * Stores a new entry. An entry in force with the same kind, value, zone and tenant refuses it; an expired one is
     * closed first (revoked by `system:expired`), in the same unit.
     *
     * @throws AllowEntryException duplicate
     */
    public function create(AllowEntry $entry, DateTimeImmutable $now): void;

    /**
     * Revokes an entry shown at `$version`; returns the revoked entry.
     *
     * @throws AllowEntryException not found, or stale (changed or already revoked)
     */
    public function revoke(string $id, int $version, string $actor, DateTimeImmutable $now): AllowEntry;

    /**
     * One entry, or null.
     */
    public function find(string $id): ?AllowEntry;

    /**
     * A page of entries, newest first (`created_at`, `id`).
     */
    public function page(AllowEntryFilter $filter, ?DecisionCursor $after, int $limit, DateTimeImmutable $now): AllowEntryPage;

    /**
     * Every entry in force at a time (not revoked, not expired), for the snapshot.
     *
     * @return list<AllowEntry>
     */
    public function active(DateTimeImmutable $now): array;

    /**
     * Deletes the entries expired or revoked before the cutoff, in chunks; returns how many.
     */
    public function purge(DateTimeImmutable $before): int;
}
