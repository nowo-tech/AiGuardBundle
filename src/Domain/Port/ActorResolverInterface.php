<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;

/**
 * The actor of the current request (default: the signed-in user's identifier and roles); null when nobody is signed
 * in. Read on every call, nothing kept.
 */
interface ActorResolverInterface
{
    /**
     * The current actor, or null.
     */
    public function current(): ?ActorRef;
}
