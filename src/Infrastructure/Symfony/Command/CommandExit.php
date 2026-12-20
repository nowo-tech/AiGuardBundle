<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Command;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\TransactionContract\ConcurrencyConflict;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function sprintf;
use function strtoupper;

/**
 * Exit codes and error output of the console commands: 0 success, 1 failure (a source failed or an error), 2 invalid
 * input, 75 lock conflict (`CONFLICT_001`, nothing written; retry later).
 */
final class CommandExit
{
    /** Success. */
    public const OK = 0;

    /** Failure. */
    public const FAILURE = 1;

    /** Invalid input. */
    public const INVALID = 2;

    /** Lock conflict (EX_TEMPFAIL). */
    public const CONFLICT = 75;

    /**
     * Prints a failure with its stable code and returns the exit code.
     */
    public static function fail(SymfonyStyle $io, Throwable $error): int
    {
        if ($error instanceof ConcurrencyConflict) {
            $io->error('[CONFLICT_001] The database kept refusing the write because of a lock conflict; nothing was written. Retry later.');

            return self::CONFLICT;
        }
        if ($error instanceof AllowEntryException) {
            $io->error(sprintf('[ALLOW_%s] %s', strtoupper($error->reason), $error->getMessage()));

            return $error->reason === AllowEntryException::WEAK_SECRET ? self::FAILURE : self::INVALID;
        }
        if ($error instanceof SnapshotException) {
            $io->error(sprintf('[%s] %s', $error->errorCode(), $error->getMessage()));

            return self::FAILURE;
        }
        if ($error instanceof CatalogException) {
            $io->error(sprintf('[%s] %s', $error->errorCode(), $error->getMessage()));

            return $error->errorCode() === 'CATALOG_UNKNOWN_SOURCE' || $error->errorCode() === 'FORMAT_NOT_SUPPORTED' ? self::INVALID : self::FAILURE;
        }

        throw $error;
    }
}
