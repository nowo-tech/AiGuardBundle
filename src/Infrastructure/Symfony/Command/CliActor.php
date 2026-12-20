<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;

use function get_current_user;
use function preg_replace;
use function substr;

/**
 * The actor of console changes: `cli:<os user>` (characters outside `A-Za-z0-9._@+-` become `_`).
 */
final class CliActor
{
    /**
     * The actor of the running process.
     */
    public static function current(): ActorRef
    {
        $user = substr((string) preg_replace('/[^A-Za-z0-9._@+-]/', '_', get_current_user()), 0, 120);

        return new ActorRef('cli:' . ($user === '' ? 'console' : $user));
    }
}
