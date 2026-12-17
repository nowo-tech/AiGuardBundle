<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;

/**
 * The default tenant adapters: no tenant is resolved and no override exists, so the instance policy applies to
 * every request. A multi-tenant host replaces either port.
 */
final readonly class InstanceTenantPolicy implements TenantResolverInterface, TenantPolicyProviderInterface
{
    /**
     * {@inheritDoc}
     */
    public function resolve(RequestFacts $facts): ?TenantRef
    {
        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function forTenant(TenantRef $tenant, ZoneId $zone): ?TenantPolicyOverride
    {
        return null;
    }
}
