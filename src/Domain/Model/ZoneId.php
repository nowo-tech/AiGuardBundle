<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Stringable;

use function preg_match;

/**
 * Id of a zone (`^[a-z][a-z0-9_]{0,63}$`). `default` is the zone of unmatched requests.
 */
final readonly class ZoneId implements Stringable
{
    /** The zone of requests no matcher selected. */
    public const DEFAULT = 'default';

    /**
     * @throws InvalidValueException when the id is malformed
     */
    public function __construct(public string $value)
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $value) !== 1) {
            throw InvalidValueException::of('zone id');
        }
    }

    /**
     * The id.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
