<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

use DomainException;
use Nowo\AiGuardBundle\Domain\Exception\AiGuardException;

/**
 * An appeal or its review was refused. The code says why; the message never quotes a value (no message, no e-mail).
 */
final class AppealException extends DomainException implements AiGuardException
{
    /** No such appeal. */
    public const NOT_FOUND = 'not_found';

    /** The appeal changed since it was shown. */
    public const STALE = 'stale';

    /** The appeal is no longer open. */
    public const NOT_OPEN = 'not_open';

    /** A field is invalid (the field name is the detail). */
    public const INVALID = 'invalid';

    /** The decision was a spoofed claim: it is never appealed into an allow. */
    public const SPOOFED = 'spoofed';

    /** Too many appeals are open (`appeals.max_open`). */
    public const FULL = 'full';

    /**
     * @param self::* $reason
     */
    private function __construct(public readonly string $reason, public readonly ?string $field = null)
    {
        parent::__construct('Appeal refused: ' . $reason . ($field === null ? '' : ' (' . $field . ')') . '.');
    }

    /**
     * No such appeal.
     */
    public static function notFound(): self
    {
        return new self(self::NOT_FOUND);
    }

    /**
     * The appeal changed since it was shown.
     */
    public static function stale(): self
    {
        return new self(self::STALE);
    }

    /**
     * The appeal is no longer open.
     */
    public static function notOpen(): self
    {
        return new self(self::NOT_OPEN);
    }

    /**
     * A field is invalid.
     */
    public static function invalid(string $field): self
    {
        return new self(self::INVALID, $field);
    }

    /**
     * The decision was a spoofed claim.
     */
    public static function spoofed(): self
    {
        return new self(self::SPOOFED);
    }

    /**
     * Too many appeals are open.
     */
    public static function full(): self
    {
        return new self(self::FULL);
    }
}
