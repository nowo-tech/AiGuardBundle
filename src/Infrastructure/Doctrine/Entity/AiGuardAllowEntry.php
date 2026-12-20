<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_allow_entry` (0.2 S2): database allow entries, written through DBAL
 * (`DbalAllowEntriesStore`). `active_key` is the SHA-256 of kind, value, zone and tenant while the entry is in force
 * (null once revoked or replaced after its expiry): its unique index keeps one entry in force per key on every
 * platform, also under concurrent writes. XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_allow_entry')]
#[ORM\Index(name: 'ai_guard_allow_entry_expires_idx', columns: ['expires_at'])]
#[ORM\Index(name: 'ai_guard_allow_entry_tenant_idx', columns: ['tenant_ref'])]
#[ORM\Index(name: 'ai_guard_allow_entry_created_idx', columns: ['created_at', 'id'])]
#[ORM\UniqueConstraint(name: 'ai_guard_allow_entry_active_uniq', columns: ['active_key'])]
class AiGuardAllowEntry
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'kind', type: 'string', length: 16)]
        public readonly string $kind,
        #[ORM\Column(name: 'value', type: 'string', length: 64)]
        public readonly string $value,
        #[ORM\Column(name: 'zone', type: 'string', length: 64, nullable: true)]
        public readonly ?string $zone,
        #[ORM\Column(name: 'tenant_ref', type: 'string', length: 128, nullable: true)]
        public readonly ?string $tenantRef,
        #[ORM\Column(name: 'reason', type: 'string', length: 255)]
        public readonly string $reason,
        #[ORM\Column(name: 'source', type: 'string', length: 16)]
        public readonly string $source,
        #[ORM\Column(name: 'appeal_id', type: 'string', length: 36, nullable: true)]
        public readonly ?string $appealId,
        #[ORM\Column(name: 'created_by', type: 'string', length: 128)]
        public readonly string $createdBy,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $expiresAt,
        #[ORM\Column(name: 'revoked_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $revokedAt,
        #[ORM\Column(name: 'revoked_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $revokedBy,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
        #[ORM\Column(name: 'active_key', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
        public readonly ?string $activeKey,
    ) {
    }
}
