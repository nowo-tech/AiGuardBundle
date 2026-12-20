<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Security;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAccessCheckerInterface;

/**
 * The default checker (REQ-UI-002): view actions need one of `security.access_roles`, change actions one of
 * `security.manage_roles` (an empty list grants nobody). Roles say nothing about tenants: the holder is an instance
 * admin and sees every tenant. Hosts scoping admins to a tenant replace the checker (`security.access_checker`) or
 * listen to `nowo_ai_guard.access_check`.
 */
final readonly class ConfigurableAiGuardAccessChecker implements AiGuardAccessCheckerInterface
{
    /**
     * @param list<string> $accessRoles
     * @param list<string> $manageRoles
     */
    public function __construct(private array $accessRoles = ['ROLE_ADMIN'], private array $manageRoles = ['ROLE_ADMIN'])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function can(ActorRef $actor, AiGuardAction $action, ?TenantRef $tenant = null): bool
    {
        return $actor->holdsAny($action->level() === AiGuardAction::MANAGE ? $this->manageRoles : $this->accessRoles);
    }
}
