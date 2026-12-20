<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryPage;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;

use function array_values;

/**
 * Allow entry store of the unit tests (same rules as the DBAL store: one active entry per key, versioned revoke).
 */
final class InMemoryAllowEntries implements AllowEntriesStoreInterface
{
    /** @var array<string, AllowEntry> */
    public array $entries = [];

    public function create(AllowEntry $entry, DateTimeImmutable $now): void
    {
        foreach ($this->entries as $existing) {
            if ($existing->status($now) === AllowEntryStatus::Active && $existing->activeKey() === $entry->activeKey()) {
                throw AllowEntryException::duplicate();
            }
        }
        $this->entries[$entry->id] = $entry;
    }

    public function revoke(string $id, int $version, string $actor, DateTimeImmutable $now): AllowEntry
    {
        $entry = $this->entries[$id] ?? throw AllowEntryException::notFound();
        if ($entry->version !== $version || $entry->revokedAt instanceof DateTimeImmutable) {
            throw AllowEntryException::stale();
        }

        return $this->entries[$id] = new AllowEntry($entry->id, $entry->kind, $entry->value, $entry->zone, $entry->tenant, $entry->reason, $entry->source, $entry->appealId, $entry->createdBy, $entry->createdAt, $entry->expiresAt, $now, $actor, $version + 1);
    }

    public function find(string $id): ?AllowEntry
    {
        return $this->entries[$id] ?? null;
    }

    public function page(AllowEntryFilter $filter, ?DecisionCursor $after, int $limit, DateTimeImmutable $now): AllowEntryPage
    {
        return new AllowEntryPage(array_values($this->entries));
    }

    public function active(DateTimeImmutable $now): array
    {
        $active = [];
        foreach ($this->entries as $entry) {
            if ($entry->status($now) === AllowEntryStatus::Active) {
                $active[] = $entry;
            }
        }

        return $active;
    }

    public function purge(DateTimeImmutable $before): int
    {
        return 0;
    }
}
