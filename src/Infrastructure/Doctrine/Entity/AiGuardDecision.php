<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_decision`: one decision row (written through DBAL only, `DbalDecisionStore`). XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_decision')]
#[ORM\Index(name: 'ai_guard_decision_created_idx', columns: ['created_at'])]
#[ORM\Index(name: 'ai_guard_decision_zone_idx', columns: ['zone', 'created_at'])]
#[ORM\Index(name: 'ai_guard_decision_reference_idx', columns: ['reference'])]
class AiGuardDecision
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'key_epoch', type: 'string', length: 6)]
        public readonly string $keyEpoch,
        #[ORM\Column(name: 'zone', type: 'string', length: 64)]
        public readonly string $zone,
        #[ORM\Column(name: 'tenant_ref', type: 'string', length: 128, nullable: true)]
        public readonly ?string $tenantRef,
        #[ORM\Column(name: 'verdict_class', type: 'string', length: 32)]
        public readonly string $verdictClass,
        #[ORM\Column(name: 'operator_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $operatorId,
        #[ORM\Column(name: 'entry_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $entryId,
        #[ORM\Column(name: 'purpose', type: 'string', length: 32)]
        public readonly string $purpose,
        #[ORM\Column(name: 'band', type: 'string', length: 8)]
        public readonly string $band,
        #[ORM\Column(name: 'action', type: 'string', length: 16)]
        public readonly string $action,
        #[ORM\Column(name: 'would_action', type: 'string', length: 16)]
        public readonly string $wouldAction,
        #[ORM\Column(name: 'reason_code', type: 'string', length: 32)]
        public readonly string $reasonCode,
        #[ORM\Column(name: 'rule_ref', type: 'string', length: 64)]
        public readonly string $ruleRef,
        #[ORM\Column(name: 'evidence', type: 'text')]
        public readonly string $evidence,
        #[ORM\Column(name: 'ip_prefix_hash', type: 'string', length: 32)]
        public readonly string $ipPrefixHash,
        #[ORM\Column(name: 'ua_hash', type: 'string', length: 64)]
        public readonly string $uaHash,
        #[ORM\Column(name: 'ua_excerpt', type: 'string', length: 256, nullable: true)]
        public readonly ?string $uaExcerpt,
        #[ORM\Column(name: 'route_name', type: 'string', length: 255, nullable: true)]
        public readonly ?string $routeName,
        #[ORM\Column(name: 'correlation_id', type: 'string', length: 64, nullable: true)]
        public readonly ?string $correlationId,
        #[ORM\Column(name: 'catalog_version', type: 'string', length: 64)]
        public readonly string $catalogVersion,
        #[ORM\Column(name: 'reference', type: 'string', length: 10, nullable: true, options: ['fixed' => true])]
        public readonly ?string $reference = null,
    ) {
    }
}
