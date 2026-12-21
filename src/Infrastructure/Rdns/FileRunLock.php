<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Rdns;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RdnsRunLockInterface;

use function dirname;
use function fclose;
use function flock;
use function fopen;
use function is_dir;
use function is_resource;
use function mkdir;

use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * The default run lock (0.2.1): a non-blocking `flock` on a file next to the ranges file (`<snapshot_path>.rdns.lock`),
 * which the verified addresses are written to. Released when the work ends, also on an error; the kernel releases it if
 * the process dies. Holds no handle between calls.
 */
final readonly class FileRunLock implements RdnsRunLockInterface
{
    /**
     * @param string $path the lock file
     */
    public function __construct(private string $path)
    {
    }

    /**
     * {@inheritDoc}
     *
     * @throws CatalogException when the lock file cannot be opened
     */
    public function exclusive(callable $work): mixed
    {
        $directory = dirname($this->path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        $handle = @fopen($this->path, 'c');
        if (!is_resource($handle)) {
            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The reverse-DNS lock file cannot be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                return $work();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
