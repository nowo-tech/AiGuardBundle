<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;

/**
 * Criteria of the decision list (admin UI): every criterion is optional and exact; `from` / `to` bound `created_at`
 * (from inclusive, to exclusive). A reference narrows the list to the decision it names.
 */
final readonly class DecisionFilter
{
    /**
     * Creates the filter.
     */
    public function __construct(
        public ?string $zone = null,
        public ?string $verdictClass = null,
        public ?string $operatorId = null,
        public ?string $action = null,
        public ?string $wouldAction = null,
        public ?TenantRef $tenant = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?DecisionReference $reference = null,
    ) {
    }

    /**
     * Whether any criterion is set.
     */
    public function isFiltered(): bool
    {
        return $this->zone !== null || $this->verdictClass !== null || $this->operatorId !== null || $this->action !== null
            || $this->wouldAction !== null || $this->tenant instanceof TenantRef || $this->from instanceof DateTimeImmutable || $this->to instanceof DateTimeImmutable || $this->reference instanceof DecisionReference;
    }
}
