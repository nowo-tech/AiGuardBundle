<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Security;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\ActorResolverInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAccessCheckerInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardAccessCheckEvent;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Event\AiGuardEvents;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The guard of every admin page (house access pattern): the checker's decision for the current actor (nobody signed
 * in: denied, unless `allow_unauthenticated`, where the actor is `anonymous` without roles), then the
 * `nowo_ai_guard.access_check` listeners. Nothing is kept between calls.
 */
final readonly class AiGuardGuard
{
    /** Identifier of the actor of an unauthenticated request (`allow_unauthenticated: true`). */
    public const ANONYMOUS = 'anonymous';

    /**
     * Creates the guard.
     */
    public function __construct(
        private AiGuardAccessCheckerInterface $checker,
        private ActorResolverInterface $actors,
        private EventDispatcherInterface $dispatcher,
        private bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * Whether the current actor may perform the action (on the tenant's data, on a record when given).
     */
    public function isGranted(AiGuardAction $action, ?TenantRef $tenant = null, ?string $recordId = null): bool
    {
        $actor = $this->actors->current() ?? ($this->allowUnauthenticated ? new ActorRef(self::ANONYMOUS) : null);
        $event = new AiGuardAccessCheckEvent($actor, $action, $tenant, $recordId, $actor instanceof ActorRef && $this->checker->can($actor, $action, $tenant));
        $this->dispatcher->dispatch($event, AiGuardEvents::ACCESS_CHECK);

        return $event->isGranted();
    }

    /**
     * Throws a 403 unless the current actor may perform the action.
     *
     * @throws AccessDeniedHttpException
     */
    public function denyUnlessGranted(AiGuardAction $action, ?TenantRef $tenant = null, ?string $recordId = null): void
    {
        if (!$this->isGranted($action, $tenant, $recordId)) {
            throw new AccessDeniedHttpException('Access denied.');
        }
    }
}
