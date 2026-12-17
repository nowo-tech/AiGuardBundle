<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function preg_match;

/**
 * Opaque reference to a host tenant (organisation, workspace). Compared byte for byte (REQ-SEC-006); 1–190 printable
 * ASCII characters without spaces.
 */
final readonly class TenantRef
{
    /**
     * @throws InvalidValueException when the reference is malformed
     */
    public function __construct(public string $value)
    {
        if (preg_match('/^[\x21-\x7E]{1,128}$/D', $value) !== 1) {
            throw InvalidValueException::of('tenant reference');
        }
    }

    /**
     * Byte-exact comparison.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
