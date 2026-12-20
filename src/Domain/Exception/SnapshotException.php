<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Exception;

use RuntimeException;

/**
 * A node-local snapshot file (the allowlist snapshot) cannot be read or written. The code says which; the message
 * never quotes the file's content.
 */
final class SnapshotException extends RuntimeException implements AiGuardException
{
    /** The file is not a snapshot of this format. */
    public const UNREADABLE = 'ALLOW_SNAPSHOT_UNREADABLE';

    /** The file or its directory cannot be written. */
    public const UNWRITABLE = 'ALLOW_SNAPSHOT_UNWRITABLE';

    /**
     * @param self::UNREADABLE|self::UNWRITABLE $errorCode
     */
    public function __construct(private readonly string $errorCode)
    {
        parent::__construct($errorCode === self::UNREADABLE ? 'The allowlist snapshot cannot be read.' : 'The allowlist snapshot cannot be written.');
    }

    /**
     * The error code.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
