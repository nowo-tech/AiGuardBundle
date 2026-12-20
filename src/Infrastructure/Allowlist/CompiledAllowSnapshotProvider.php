<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Allowlist;

use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshot;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Serves the allowlist snapshot from memory on the request path (Q-AG2-3). At most every `refreshSeconds` it compares
 * the file's stamp (a `stat`, no read) and loads the file again when another process replaced it; the snapshot is
 * then replaced as a whole. A replaced file can get back the inode of an older one with the same mtime second and
 * size (ZNS-L3), so the file is also read again at least every {@see self::RELOAD_SECONDS} seconds whatever its stamp,
 * and swapped in when its `version` differs. If the file cannot be read it keeps the snapshot it has (or none) and
 * logs. The cached snapshot is shared, immutable data written by admins, never request data.
 */
final class CompiledAllowSnapshotProvider implements AllowSnapshotProviderInterface
{
    /** Longest time a snapshot is served without reading the file again, whatever its stamp. */
    public const RELOAD_SECONDS = 60;

    private ?AllowSnapshot $snapshot = null;

    private ?string $stamp = null;

    private int $checkedAt = 0;

    private int $loadedAt = 0;

    /**
     * Creates the provider.
     */
    public function __construct(
        private readonly AllowSnapshotFile $file,
        private readonly ClockInterface $clock,
        private readonly int $refreshSeconds = 5,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): AllowSnapshot
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->snapshot instanceof AllowSnapshot && $now - $this->checkedAt < $this->refreshSeconds) {
            return $this->snapshot;
        }
        // @igor-ignore - version-checked cache of the shared allowlist snapshot; it never holds request data.
        $this->checkedAt = $now;
        $stamp           = $this->file->stamp();
        if ($this->snapshot instanceof AllowSnapshot && $stamp === $this->stamp && $now - $this->loadedAt < self::RELOAD_SECONDS) {
            return $this->snapshot;
        }
        $this->stamp    = $stamp; // @igor-ignore - version stamp of the shared allowlist cache; never request data
        $this->loadedAt = $now; // @igor-ignore - time of the last read of the shared allowlist cache; never request data
        try {
            $snapshot = $this->file->load();
        } catch (SnapshotException $exception) {
            $this->logger->error('AI guard allowlist snapshot unreadable; keeping the previous one.', ['code' => $exception->errorCode()]);
            $snapshot = $this->snapshot ?? new AllowSnapshot();
        }
        if ($this->snapshot instanceof AllowSnapshot && $snapshot->version === $this->snapshot->version) {
            return $this->snapshot;
        }

        return $this->snapshot = $snapshot; // @igor-ignore - shared allowlist cache, replaced when the version changes
    }
}
