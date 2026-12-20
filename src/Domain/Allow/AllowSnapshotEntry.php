<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

/**
 * One allow entry in force as the request path sees it (the snapshot file): id, kind, value, scope and expiry (Unix
 * time). No reason, no actor.
 */
final readonly class AllowSnapshotEntry
{
    /**
     * Creates the snapshot entry.
     */
    public function __construct(
        public string $id,
        public AllowEntryKind $kind,
        public string $value,
        public ?string $zone,
        public ?string $tenant,
        public int $expiresAt,
    ) {
    }

    /**
     * The snapshot form of a stored entry.
     */
    public static function of(AllowEntry $entry): self
    {
        return new self($entry->id, $entry->kind, $entry->value, $entry->zone, $entry->tenant, $entry->expiresAt->getTimestamp());
    }

    /**
     * Whether the entry applies to a zone and tenant at a time (byte-exact scope, expiry exclusive).
     */
    public function covers(string $zone, ?string $tenant, int $now): bool
    {
        return $now < $this->expiresAt
            && ($this->zone === null || $this->zone === $zone)
            && ($this->tenant === null || $this->tenant === $tenant);
    }
}
