<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use DomainException;

/**
 * A runtime setting change was refused: read-only, unknown, an invalid value, or changed since it was shown.
 */
final class SettingException extends DomainException implements AiGuardException
{
    /** The setting cannot be changed at runtime. */
    public const READ_ONLY = 'read_only';

    /** The value is refused. */
    public const INVALID = 'invalid';

    /** The setting changed since it was shown. */
    public const STALE = 'stale';

    /**
     * @param self::* $reason
     */
    private function __construct(public readonly string $reason, public readonly string $key)
    {
        parent::__construct('Setting ' . $key . ' refused: ' . $reason . '.');
    }

    /**
     * The setting is read-only.
     */
    public static function readOnly(string $key): self
    {
        return new self(self::READ_ONLY, $key);
    }

    /**
     * The value is refused.
     */
    public static function invalid(string $key): self
    {
        return new self(self::INVALID, $key);
    }

    /**
     * Changed since it was shown.
     */
    public static function stale(string $key): self
    {
        return new self(self::STALE, $key);
    }
}
