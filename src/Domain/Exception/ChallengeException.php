<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use DomainException;

/**
 * A challenge pass cannot be issued: the signing secret is too weak, or the request has no client address to bind the
 * pass to. The message never carries a secret, a token or an address.
 */
final class ChallengeException extends DomainException implements AiGuardException
{
    /**
     * The secret of a key is shorter than the minimum.
     */
    public static function weakSecret(int $minBytes): self
    {
        return new self('nowo_ai_guard.challenge: every signing secret needs at least ' . $minBytes . ' bytes (a random value from the environment).');
    }

    /**
     * The request has no client address.
     */
    public static function unbound(): self
    {
        return new self('A challenge pass needs the client address.');
    }
}
