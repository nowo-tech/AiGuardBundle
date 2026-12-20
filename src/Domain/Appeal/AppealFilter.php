<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;

/**
 * Criteria of the appeal queue (admin UI): every criterion is optional and exact.
 */
final readonly class AppealFilter
{
    /**
     * Creates the filter.
     */
    public function __construct(
        public ?AppealStatus $status = null,
        public ?string $zone = null,
        public ?TenantRef $tenant = null,
        public ?DecisionReference $reference = null,
    ) {
    }

    /**
     * Whether any criterion is set.
     */
    public function isFiltered(): bool
    {
        return $this->status instanceof AppealStatus || $this->zone !== null || $this->tenant instanceof TenantRef || $this->reference instanceof DecisionReference;
    }
}
