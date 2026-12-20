<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Event;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardAction;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Lets a listener grant or deny an admin action (house access pattern): the checker's decision is the default;
 * listeners may change it. Dispatched once per page and once per record shown on its own page (a decision), with the
 * tenant of the record or of the filter (null: instance-wide) and the record id when there is one.
 */
final class AiGuardAccessCheckEvent extends Event
{
    /**
     * @param ActorRef|null $actor the signed-in actor (null: nobody)
     * @param bool $granted the checker's decision
     */
    public function __construct(
        public readonly ?ActorRef $actor,
        public readonly AiGuardAction $action,
        public readonly ?TenantRef $tenant,
        public readonly ?string $recordId,
        private bool $granted,
    ) {
    }

    /**
     * The decision.
     */
    public function isGranted(): bool
    {
        return $this->granted;
    }

    /**
     * Grants the action.
     */
    public function grant(): void
    {
        // @igor-ignore - one event object per dispatch, never a shared service.
        $this->granted = true;
    }

    /**
     * Denies the action.
     */
    public function deny(): void
    {
        // @igor-ignore - one event object per dispatch, never a shared service.
        $this->granted = false;
    }
}
