<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use InvalidArgumentException;

use function sprintf;

/**
 * A value object refused its input. The message names the kind of value, never the value.
 */
final class InvalidValueException extends InvalidArgumentException implements AiGuardException
{
    /**
     * The value of the named kind is not valid.
     */
    public static function of(string $kind): self
    {
        return new self(sprintf('Invalid %s.', $kind));
    }
}
