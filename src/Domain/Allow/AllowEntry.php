<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

use DateTimeImmutable;

use function hash;

/**
 * One database allow entry (`ai_guard_allow_entry`, 0.2 S2). `value` is the HMAC of the prefix (64 hex), the operator
 * id or the normalised CIDR; `zone` null means every zone, `tenant` null the whole instance. Never an address, never
 * a message.
 */
final readonly class AllowEntry
{
    /**
     * Creates the entry.
     */
    public function __construct(
        public string $id,
        public AllowEntryKind $kind,
        public string $value,
        public ?string $zone,
        public ?string $tenant,
        public string $reason,
        public AllowEntrySource $source,
        public ?string $appealId,
        public string $createdBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $revokedAt = null,
        public ?string $revokedBy = null,
        public int $version = 1,
    ) {
    }

    /**
     * The key that two entries in force may not share: kind, value, zone and tenant (the unique
     * `active_key` column, null once revoked).
     */
    public function activeKey(): string
    {
        return self::keyOf($this->kind, $this->value, $this->zone, $this->tenant);
    }

    /**
     * The active key of a kind, value, zone and tenant (SHA-256 hex of the four, `\0`-separated, `\1` for null).
     */
    public static function keyOf(AllowEntryKind $kind, string $value, ?string $zone, ?string $tenant): string
    {
        return hash('sha256', $kind->value . "\0" . $value . "\0" . ($zone ?? "\1") . "\0" . ($tenant ?? "\1"));
    }

    /**
     * The state at a time.
     */
    public function status(DateTimeImmutable $now): AllowEntryStatus
    {
        return match (true) {
            $this->revokedAt instanceof DateTimeImmutable => AllowEntryStatus::Revoked,
            $this->expiresAt <= $now                      => AllowEntryStatus::Expired,
            default                                       => AllowEntryStatus::Active,
        };
    }
}
