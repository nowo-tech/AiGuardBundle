<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

/**
 * Hits of one aggregate key summed over a day range (contract section 13.1): zone, tenant (`''` for none), class,
 * operator (`''` for none), purpose, action and would-action.
 */
final readonly class DailyAggregate
{
    /**
     * Creates the aggregate.
     */
    public function __construct(
        public string $zone,
        public string $tenant,
        public string $verdictClass,
        public string $operatorId,
        public string $purpose,
        public string $action,
        public string $wouldAction,
        public int $hits,
    ) {
    }
}
