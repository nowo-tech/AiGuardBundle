<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

use Nowo\AiGuardBundle\Domain\Model\TenantRef;

/**
 * Filter of the allow entry list: state at the given time, kind, zone (`*` for "every zone" entries) and tenant.
 */
final readonly class AllowEntryFilter
{
    /** The `zone` value of entries that cover every zone. */
    public const ALL_ZONES = '*';

    /**
     * Creates the filter.
     */
    public function __construct(
        public ?AllowEntryStatus $status = null,
        public ?AllowEntryKind $kind = null,
        public ?string $zone = null,
        public ?TenantRef $tenant = null,
    ) {
    }

    /**
     * Whether any criterion is set.
     */
    public function isFiltered(): bool
    {
        return $this->status instanceof AllowEntryStatus || $this->kind instanceof AllowEntryKind || $this->zone !== null || $this->tenant instanceof TenantRef;
    }
}
