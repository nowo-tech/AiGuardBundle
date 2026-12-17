<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;

/**
 * A tenant's override of a zone (contract section 10.5, Beacon QB-AG-3). The default returns null: the instance policy
 * applies. Called on the request path: serve from memory or a worker-safe cache. The bundle bounds whatever it
 * returns (lower mode only, actions in the zone's `tenant_overridable`, never for spoofed bots).
 */
interface TenantPolicyProviderInterface
{
    /**
     * The tenant's override of the zone, or null.
     */
    public function forTenant(TenantRef $tenant, ZoneId $zone): ?TenantPolicyOverride;
}
