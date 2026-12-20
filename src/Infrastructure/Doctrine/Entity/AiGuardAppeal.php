<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_appeal` (0.2 S4): appeals, written through DBAL (`DbalAppealStore`).
 * `open_key` is the reference while the appeal is open (null once resolved): its unique index keeps one open appeal
 * per reference on every platform, also under concurrent submissions. No address: the appellant's network is kept as
 * the monthly keyed hash (`ip_prefix_hash`, `key_epoch`) and the allowlist's stable key (`allow_key`). XML twin in
 * `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_appeal')]
#[ORM\Index(name: 'ai_guard_appeal_status_idx', columns: ['status', 'created_at'])]
#[ORM\Index(name: 'ai_guard_appeal_created_idx', columns: ['created_at', 'id'])]
#[ORM\Index(name: 'ai_guard_appeal_reference_idx', columns: ['reference', 'allow_key'])]
#[ORM\Index(name: 'ai_guard_appeal_contact_idx', columns: ['contact_hash'])]
#[ORM\Index(name: 'ai_guard_appeal_tenant_idx', columns: ['tenant_ref'])]
#[ORM\Index(name: 'ai_guard_appeal_resolved_idx', columns: ['resolved_at'])]
#[ORM\UniqueConstraint(name: 'ai_guard_appeal_open_uniq', columns: ['open_key'])]
class AiGuardAppeal
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'reference', type: 'string', length: 10, options: ['fixed' => true])]
        public readonly string $reference,
        #[ORM\Column(name: 'decision_id', type: 'string', length: 36, nullable: true)]
        public readonly ?string $decisionId,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'zone', type: 'string', length: 64, nullable: true)]
        public readonly ?string $zone,
        #[ORM\Column(name: 'tenant_ref', type: 'string', length: 128, nullable: true)]
        public readonly ?string $tenantRef,
        #[ORM\Column(name: 'verdict_class', type: 'string', length: 32, nullable: true)]
        public readonly ?string $verdictClass,
        #[ORM\Column(name: 'operator_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $operatorId,
        #[ORM\Column(name: 'reason_code', type: 'string', length: 32, nullable: true)]
        public readonly ?string $reasonCode,
        #[ORM\Column(name: 'rule_ref', type: 'string', length: 64, nullable: true)]
        public readonly ?string $ruleRef,
        #[ORM\Column(name: 'action', type: 'string', length: 16, nullable: true)]
        public readonly ?string $action,
        #[ORM\Column(name: 'ip_prefix_hash', type: 'string', length: 32)]
        public readonly string $ipPrefixHash,
        #[ORM\Column(name: 'key_epoch', type: 'string', length: 6)]
        public readonly string $keyEpoch,
        #[ORM\Column(name: 'allow_key', type: 'string', length: 64, options: ['fixed' => true])]
        public readonly string $allowKey,
        #[ORM\Column(name: 'message', type: 'text')]
        public readonly string $message,
        #[ORM\Column(name: 'contact_email', type: 'string', length: 254, nullable: true)]
        public readonly ?string $contactEmail,
        #[ORM\Column(name: 'contact_hash', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
        public readonly ?string $contactHash,
        #[ORM\Column(name: 'submissions', type: 'integer')]
        public readonly int $submissions,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'resolved_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $resolvedAt,
        #[ORM\Column(name: 'resolved_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $resolvedBy,
        #[ORM\Column(name: 'resolution_note', type: 'string', length: 500, nullable: true)]
        public readonly ?string $resolutionNote,
        #[ORM\Column(name: 'allow_entry_id', type: 'string', length: 36, nullable: true)]
        public readonly ?string $allowEntryId,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
        #[ORM\Column(name: 'open_key', type: 'string', length: 10, nullable: true, options: ['fixed' => true])]
        public readonly ?string $openKey,
    ) {
    }
}
