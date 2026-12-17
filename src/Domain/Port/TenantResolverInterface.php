<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;

/**
 * Resolves the tenant of a request from its facts (contract section 10.5). The default returns null (instance-wide
 * policy). Runs on the request path before the firewall: no database query, no network; the bundle never parses host
 * URLs for tenants itself.
 */
interface TenantResolverInterface
{
    /**
     * The tenant, or null for instance-wide policy.
     */
    public function resolve(RequestFacts $facts): ?TenantRef;
}
