<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Allowlist;

use JsonException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshot;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function hash;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rename;
use function sprintf;
use function stat;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_UN;

/**
 * The allowlist snapshot of one node (`allowlist.snapshot_path`, default under `var/`): the database allow entries in
 * force, as JSON (ids, kinds, values — HMACs, operator ids, CIDRs —, scope, expiry; no reason, no actor). `save()`
 * writes a temporary file in the same directory with mode {@see self::MODE} and renames it over the old one, so a
 * reader sees the old or the new snapshot, never half of one; `exclusive()` serialises writers on a sidecar lock file
 * (`<path>.lock`). The request path only stats the file.
 */
final readonly class AllowSnapshotFile
{
    /** Format version of the file. */
    private const FORMAT = 1;

    /**
     * Mode of the file, whatever the umask (ZNS-I4): owner read-write, group read. The web server and the user that
     * runs the compile command must share the group.
     */
    public const MODE = 0o640;

    /**
     * Creates the snapshot file.
     */
    public function __construct(private string $path)
    {
    }

    /**
     * The snapshot; an empty one when the file does not exist yet.
     *
     * @throws SnapshotException when the file is not a snapshot of this format
     *
     * @phpstan-impure
     */
    public function load(): AllowSnapshot
    {
        if (!is_file($this->path)) {
            return new AllowSnapshot();
        }
        $body = @file_get_contents($this->path);
        try {
            $data = is_string($body) ? json_decode($body, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_string($data['version'] ?? null) || !is_array($data['entries'] ?? null)) {
            throw new SnapshotException(SnapshotException::UNREADABLE);
        }
        $entries = [];
        foreach ($data['entries'] as $entry) {
            $entries[] = self::entry($entry);
        }

        return new AllowSnapshot($entries, $data['version']);
    }

    /**
     * The version a list of entries is saved with (SHA-256 of its content).
     *
     * @param list<AllowSnapshotEntry> $entries
     */
    public static function versionOf(array $entries): string
    {
        return hash('sha256', self::encode($entries));
    }

    /**
     * Replaces the snapshot atomically.
     *
     * @param list<AllowSnapshotEntry> $entries
     *
     * @throws SnapshotException
     */
    public function save(array $entries): void
    {
        $this->directory();
        $temporary = sprintf('%s.%s.tmp', $this->path, bin2hex(random_bytes(6)));
        $body      = json_encode(['format' => self::FORMAT, 'version' => self::versionOf($entries), 'entries' => self::rows($entries)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($temporary, $body, LOCK_EX) === false || !@chmod($temporary, self::MODE) || !@rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new SnapshotException(SnapshotException::UNWRITABLE);
        }
        clearstatcache(true, $this->path);
    }

    /**
     * Runs the work holding the writers' lock of this node (other compiles wait).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws SnapshotException when the lock file cannot be opened
     *
     * @return T
     */
    public function exclusive(callable $work): mixed
    {
        $this->directory();
        $handle = @fopen($this->path . '.lock', 'c');
        if ($handle === false) {
            throw new SnapshotException(SnapshotException::UNWRITABLE);
        }
        try {
            flock($handle, LOCK_EX);

            return $work();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Inode, modification time and size: an atomic replace always gives a new inode. Null while there is no file.
     *
     * @phpstan-impure
     */
    public function stamp(): ?string
    {
        clearstatcache(true, $this->path);
        $stat = @stat($this->path);

        return $stat === false ? null : $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'];
    }

    /**
     * Creates the directory when needed.
     *
     * @throws SnapshotException
     */
    private function directory(): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new SnapshotException(SnapshotException::UNWRITABLE);
        }
    }

    /**
     * The JSON of the entries (the version input).
     *
     * @param list<AllowSnapshotEntry> $entries
     */
    private static function encode(array $entries): string
    {
        return json_encode(self::rows($entries), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The stored rows of the entries.
     *
     * @param list<AllowSnapshotEntry> $entries
     *
     * @return list<array{id: string, kind: string, value: string, zone: ?string, tenant: ?string, expires_at: int}>
     */
    private static function rows(array $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = ['id' => $entry->id, 'kind' => $entry->kind->value, 'value' => $entry->value, 'zone' => $entry->zone, 'tenant' => $entry->tenant, 'expires_at' => $entry->expiresAt];
        }

        return $rows;
    }

    /**
     * One stored entry.
     *
     * @throws SnapshotException
     */
    private static function entry(mixed $row): AllowSnapshotEntry
    {
        $kind   = is_array($row) && is_string($row['kind'] ?? null) ? AllowEntryKind::tryFrom($row['kind']) : null;
        $zone   = is_array($row) ? $row['zone'] ?? null : null;
        $tenant = is_array($row) ? $row['tenant'] ?? null : null;
        if (!is_array($row) || !$kind instanceof AllowEntryKind || !is_string($row['id'] ?? null) || !is_string($row['value'] ?? null) || !is_int($row['expires_at'] ?? null)
            || $zone !== null && !is_string($zone) || $tenant !== null && !is_string($tenant)) {
            throw new SnapshotException(SnapshotException::UNREADABLE);
        }

        return new AllowSnapshotEntry($row['id'], $kind, $row['value'], $zone, $tenant, $row['expires_at']);
    }
}
