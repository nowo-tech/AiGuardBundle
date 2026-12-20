<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;

/**
 * Decides who may use the admin pages (house access pattern, REQ-UI-002). The tenant of the record or of the filter
 * is passed (null: instance-wide), so a host can scope admins to a tenant without a port change. The bundle's
 * default checks roles only: instance admins see every tenant.
 */
interface AiGuardAccessCheckerInterface
{
    /**
     * Whether the actor may perform the action (on the tenant's data when given).
     */
    public function can(ActorRef $actor, AiGuardAction $action, ?TenantRef $tenant = null): bool;
}
