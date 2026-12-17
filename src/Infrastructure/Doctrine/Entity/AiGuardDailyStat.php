<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_daily_stat`: one daily aggregate row (atomic upserts through DBAL, `DbalDecisionStore`). XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_daily_stat')]
class AiGuardDailyStat
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'day', type: 'string', length: 10)]
        public readonly string $day,
        #[ORM\Id]
        #[ORM\Column(name: 'zone', type: 'string', length: 64)]
        public readonly string $zone,
        #[ORM\Id]
        #[ORM\Column(name: 'tenant_ref', type: 'string', length: 128)]
        public readonly string $tenantRef,
        #[ORM\Id]
        #[ORM\Column(name: 'verdict_class', type: 'string', length: 32)]
        public readonly string $verdictClass,
        #[ORM\Id]
        #[ORM\Column(name: 'operator_id', type: 'string', length: 64)]
        public readonly string $operatorId,
        #[ORM\Id]
        #[ORM\Column(name: 'purpose', type: 'string', length: 32)]
        public readonly string $purpose,
        #[ORM\Id]
        #[ORM\Column(name: 'action', type: 'string', length: 16)]
        public readonly string $action,
        #[ORM\Id]
        #[ORM\Column(name: 'would_action', type: 'string', length: 16)]
        public readonly string $wouldAction,
        #[ORM\Column(name: 'hits', type: 'bigint')]
        public readonly string $hits,
    ) {
    }
}
