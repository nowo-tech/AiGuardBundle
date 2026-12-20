<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Security;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAccessCheckerInterface;

/**
 * Everyone may do everything (demos only: `security.access_checker: allow_all` needs `allow_unauthenticated: true`).
 */
final readonly class AllowAllAccessChecker implements AiGuardAccessCheckerInterface
{
    /** Value of `security.access_checker` selecting this checker. */
    public const ALIAS = 'allow_all';

    /**
     * {@inheritDoc}
     */
    public function can(ActorRef $actor, AiGuardAction $action, ?TenantRef $tenant = null): bool
    {
        return true;
    }
}
