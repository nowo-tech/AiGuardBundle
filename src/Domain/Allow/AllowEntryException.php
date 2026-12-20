<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

use DomainException;
use Nowo\AiGuardBundle\Domain\Exception\AiGuardException;

/**
 * An allow entry change was refused. The code says why; the message never quotes a value.
 */
final class AllowEntryException extends DomainException implements AiGuardException
{
    /** An entry in force already has the same kind, value, zone and tenant. */
    public const DUPLICATE = 'duplicate';

    /** No such entry. */
    public const NOT_FOUND = 'not_found';

    /** The entry changed (or was revoked) since it was shown. */
    public const STALE = 'stale';

    /** A field is invalid (the field name is the detail). */
    public const INVALID = 'invalid';

    /** The prefix key secret is shorter than 32 bytes. */
    public const WEAK_SECRET = 'weak_secret';

    /**
     * @param self::* $reason
     */
    private function __construct(public readonly string $reason, public readonly ?string $field = null)
    {
        parent::__construct('Allow entry refused: ' . $reason . ($field === null ? '' : ' (' . $field . ')') . '.');
    }

    /**
     * An entry in force already covers it.
     */
    public static function duplicate(): self
    {
        return new self(self::DUPLICATE);
    }

    /**
     * No such entry.
     */
    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /**
     * The entry changed since it was shown.
     */
    public static function stale(): self
    {
        return new self(self::STALE);
    }

    /**
     * A field is invalid.
     */
    public static function invalid(string $field): self
    {
        return new self(self::INVALID, $field);
    }

    /**
     * The prefix key secret is too short.
     */
    public static function weakSecret(): self
    {
        return new self(self::WEAK_SECRET);
    }
}
