<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use JsonException;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\SharedRangesStoreInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function count;
use function explode;
use function hash;
use function hash_equals;
use function hash_hmac;
use function is_string;
use function microtime;
use function preg_match;
use function sprintf;
use function strlen;
use function substr;

/**
 * The accepted vendor ranges in a shared PSR-6 cache pool (0.3, Beacon spec 298: several pods, one set of ranges;
 * `catalog.store: cache`). Two items:
 *
 * - `<key>`: **one** string, `<generation>\n<HMAC>\n<document>` (the document is the JSON of the file store, which
 *   never contains a raw newline), written with a single `save()`, so a reader gets the previous value or the new one,
 *   never half of one;
 * - `<key>.generation`: the generation alone, a short string, written **after** the data. It is the cheap stamp a pod
 *   reads at most every `catalog.refresh_seconds` (one small GET) before it reads the data.
 *
 * The generation is `<unix microseconds, 16 digits>-<first 16 hex of the SHA-256 of the document>`: an opaque stamp,
 * only ever compared for equality (the clocks of the writing pods need not agree). Two refreshers at once each write a
 * complete value, data then marker; whichever data write lands last is what every pod reads.
 *
 * Trust (audit ZPP-2, ZPP-3): the pool is a wider trust domain than a node's `var/`, so a value is accepted only when it
 * is at most `$maxBytes` long (checked before anything is decoded), its HMAC-SHA256 over generation and document
 * matches `$secret` (or one of `$previousSecrets`, during a rotation), and every network passes the feed floor (/8
 * IPv4, /16 IPv6). Sources outside the catalog are dropped. Anything else is `SNAPSHOT_UNREADABLE`. The HMAC key is
 * derived from the secret with a fixed label ({@see self::KEY_LABEL}, audit ZPP-12), so the same `kernel.secret` used
 * elsewhere never signs the same bytes for another purpose.
 *
 * A secret shorter than {@see self::MIN_SECRET_BYTES} bytes (audit ZPP-10; a literal one is a compile-time error, see
 * `SharedRangesSecretPass`; one from the environment is only known at runtime) never makes the service fail to build:
 * every read and write then fails with `STORE_SECRET_INVALID`, so the snapshot provider serves the catalog without
 * ranges (the documented fail-open/fail-closed behaviour) and `catalog:status` reports it. A shorter previous secret is
 * ignored.
 *
 * Misses (audit ZPP-1). A pool that throws is `SNAPSHOT_UNAVAILABLE`. A data miss while the marker exists means the
 * data was lost or not read (eviction, a timeout the adapter reports as a miss): `SNAPSHOT_UNAVAILABLE`, for every
 * caller. Only data and marker both missing is "nothing stored": {@see self::load()} answers `[]` (like a missing
 * file) and {@see self::loadBase()} null, so partial writers refuse and only a complete full sync publishes. Symfony's
 * adapters report a server that is down as misses on both items, so the instance the snapshot provider reads through
 * is built with `$keepLastGood`: once it has read a generation, any miss is `SNAPSHOT_UNAVAILABLE` and the provider
 * keeps its last good compiled copy. Logs carry the error code and the exception class only (never the pool's message,
 * which may hold a DSN).
 *
 * Worker-safe: the pool is the shared state; the only property written is whether this instance has read or written a
 * generation, a process-wide fact about the shared store, never request data (nothing to reset).
 */
final class CacheRangesStore implements SharedRangesStoreInterface
{
    /** Default key of the data item (the marker is `<key>.generation`). */
    public const DEFAULT_KEY = 'nowo_ai_guard.ranges';

    /** Suffix of the marker item. */
    public const MARKER_SUFFIX = '.generation';

    /** Accepted keys: PSR-6 safe characters, short enough that the marker key stays within 64 characters. */
    public const KEY_PATTERN = '/^[A-Za-z0-9_.]{1,53}$/D';

    /** Default bound of a stored value (2 MiB: about ten times a realistic catalogue). */
    public const DEFAULT_MAX_BYTES = 2_097_152;

    /** Shortest accepted signing secret (also for the previous secrets of a rotation). */
    public const MIN_SECRET_BYTES = 16;

    /** Code of every read and write while the signing secret is too short. */
    public const SECRET_INVALID = 'STORE_SECRET_INVALID';

    /** Domain-separation label of the HMAC key (bump with the stored format). */
    public const KEY_LABEL = 'nowo_ai_guard.ranges.v1';

    /** A generation: 16 digits of microseconds, a dash, 16 hex characters. */
    private const GENERATION_PATTERN = '/^[0-9]{16}-[0-9a-f]{16}$/D';

    /** An HMAC-SHA256 in hex. */
    private const HMAC_PATTERN = '/^[0-9a-f]{64}$/D';

    private bool $seen = false;

    /** @var list<string> */
    private readonly array $readSecrets;

    private readonly bool $usable;

    /**
     * Creates the cache ranges store.
     *
     * @param CacheItemPoolInterface $pool shared pool (a dedicated Redis database or ACL user, PDO…; not Memcached (LRU eviction), not a
     *                                     per-pod filesystem or APCu pool)
     * @param string $secret key of the HMAC that signs every stored value (`catalog.cache_secret`, ≥ 16 bytes; shorter:
     *                       the store is unusable, see the class doc)
     * @param string $key data item key (at most 53 characters); the marker is `<key>.generation`
     * @param bool $keepLastGood true for the read path: a miss after a generation was read is `SNAPSHOT_UNAVAILABLE`
     * @param list<string> $previousSecrets keys still accepted on read during a rotation (never used to sign; shorter
     *                                      than {@see self::MIN_SECRET_BYTES} bytes ignored)
     * @param int $maxBytes largest stored value accepted, checked before decoding (`catalog.cache_max_bytes`)
     * @param CatalogDataInterface|null $data the catalog whose sources a stored value may hold (null = any)
     *
     * @throws CatalogException `STORE_KEY_INVALID` for a key outside {@see self::KEY_PATTERN}
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly string $secret,
        private readonly string $key = self::DEFAULT_KEY,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $keepLastGood = false,
        array $previousSecrets = [],
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        private readonly ?CatalogDataInterface $data = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new CatalogException('STORE_KEY_INVALID', 'The AI crawler ranges cache key must be 1 to 53 letters, digits, "_" or ".".');
        }
        $this->usable = strlen($secret) >= self::MIN_SECRET_BYTES;
        $secrets      = [$secret];
        foreach ($previousSecrets as $previous) {
            if (strlen($previous) >= self::MIN_SECRET_BYTES) {
                $secrets[] = $previous;
            }
        }
        $this->readSecrets = $secrets;
    }

    /**
     * {@inheritDoc}
     *
     * @throws CatalogException `SNAPSHOT_UNAVAILABLE` (pool down, data lost while the marker exists; with
     *                          `$keepLastGood` any miss after a generation), `SNAPSHOT_UNREADABLE` (a refused value)
     */
    public function load(): array
    {
        return $this->read() ?? [];
    }

    /**
     * {@inheritDoc}
     */
    public function loadBase(): ?array
    {
        return $this->read();
    }

    /**
     * {@inheritDoc}
     *
     * Writes the data item, then the marker; each is one `save()`.
     *
     * @throws CatalogException `SNAPSHOT_UNWRITABLE` (also for a value over `$maxBytes`, which no pod would accept)
     * @throws JsonException
     */
    public function save(array $ranges): void
    {
        $this->assertUsable();
        $document   = RangesJsonCodec::encode($ranges);
        $generation = self::generation($document);
        $value      = $generation . "\n" . self::sign($this->secret, $generation, $document) . "\n" . $document;
        if (strlen($value) > $this->maxBytes) {
            $this->logger->warning('AI guard shared ranges larger than catalog.cache_max_bytes; not written.', ['code' => 'SNAPSHOT_UNWRITABLE', 'bytes' => strlen($value)]);

            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges are larger than catalog.cache_max_bytes.');
        }
        try {
            $data   = $this->pool->getItem($this->key)->set($value);
            $marker = $this->pool->getItem($this->key . self::MARKER_SUFFIX)->set($generation);
            $saved  = $this->pool->save($data) && $this->pool->save($marker);
        } catch (Throwable $exception) {
            $this->logger->warning('AI guard shared ranges could not be written to the cache pool.', ['code' => 'SNAPSHOT_UNWRITABLE', 'exception_class' => $exception::class]);

            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges cannot be written.', $exception);
        }
        if (!$saved) {
            $this->logger->warning('AI guard shared ranges could not be written to the cache pool.', ['code' => 'SNAPSHOT_UNWRITABLE']);

            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges cannot be written.');
        }
        $this->seen = true; // @igor-ignore - process-wide fact about the shared store (a generation exists); never request data
    }

    /**
     * The generation marker (one small read); null when nothing was saved yet, when the pool answers a miss, or when it
     * fails (the next {@see self::load()} then tells which).
     */
    public function stamp(): ?string
    {
        if (!$this->usable) {
            return null;
        }
        try {
            $item  = $this->pool->getItem($this->key . self::MARKER_SUFFIX);
            $value = $item->isHit() ? $item->get() : null;
        } catch (Throwable $exception) {
            $this->logger->warning('AI guard shared ranges marker unreadable; keeping the last good copy.', ['code' => 'SNAPSHOT_UNAVAILABLE', 'exception_class' => $exception::class]);

            return null;
        }

        return is_string($value) && preg_match(self::GENERATION_PATTERN, $value) === 1 ? $value : null;
    }

    /**
     * Generation of a document written now: an opaque stamp, compared for equality only.
     */
    public static function generation(string $document): string
    {
        return sprintf('%016d-%s', (int) (microtime(true) * 1_000_000), substr(hash('sha256', $document), 0, 16));
    }

    /**
     * HMAC-SHA256 (hex) of a stored value, keyed by `HMAC-SHA256(secret, KEY_LABEL)` (domain separation).
     */
    public static function sign(string $secret, string $generation, string $document): string
    {
        return hash_hmac('sha256', $generation . "\n" . $document, hash_hmac('sha256', self::KEY_LABEL, $secret, true));
    }

    /**
     * The stored ranges, or null when data and marker are both missing.
     *
     * @throws CatalogException
     *
     * @return array<string, SourceRanges>|null
     */
    private function read(): ?array
    {
        $this->assertUsable();
        try {
            $item = $this->pool->getItem($this->key);
            $hit  = $item->isHit();
            $raw  = $hit ? $item->get() : null;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
        if (!$hit) {
            // After a generation was read (reader), or while the marker remains (data lost or not read, audit ZPP-1),
            // a miss is not "nothing stored".
            if (($this->keepLastGood && $this->seen) || $this->markerExists()) {
                $this->logger->warning('AI guard shared ranges missing from the cache pool; keeping the last good copy.', ['code' => 'SNAPSHOT_UNAVAILABLE']);

                throw new CatalogException('SNAPSHOT_UNAVAILABLE', 'The shared AI crawler ranges are not available.');
            }

            return null;
        }
        $ranges     = RangesJsonCodec::decode($this->verified($raw), $this->data instanceof CatalogDataInterface ? RangesJsonCodec::allowedUrls($this->data) : null);
        $this->seen = true; // @igor-ignore - process-wide fact about the shared store (a generation exists); never request data

        return $ranges;
    }

    /**
     * The document of a stored value whose size and signature are right.
     *
     * @throws CatalogException `SNAPSHOT_UNREADABLE`
     */
    private function verified(mixed $raw): string
    {
        if (is_string($raw) && strlen($raw) > $this->maxBytes) {
            $this->logger->warning('AI guard shared ranges larger than catalog.cache_max_bytes; keeping the last good copy.', ['code' => 'SNAPSHOT_UNREADABLE', 'bytes' => strlen($raw)]);

            throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges are larger than catalog.cache_max_bytes.');
        }
        $parts = is_string($raw) ? explode("\n", $raw, 3) : [];
        if (count($parts) !== 3 || preg_match(self::GENERATION_PATTERN, $parts[0]) !== 1 || preg_match(self::HMAC_PATTERN, $parts[1]) !== 1) {
            throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges cannot be read.');
        }
        foreach ($this->readSecrets as $secret) {
            if (hash_equals(self::sign($secret, $parts[0], $parts[2]), $parts[1])) {
                return $parts[2];
            }
        }
        $this->logger->warning('AI guard shared ranges signature mismatch; keeping the last good copy.', ['code' => 'SNAPSHOT_UNREADABLE']);

        throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges are not signed with the configured secret.');
    }

    /**
     * Refuses every read and write while the secret is too short.
     *
     * @throws CatalogException `STORE_SECRET_INVALID`
     */
    private function assertUsable(): void
    {
        if (!$this->usable) {
            throw new CatalogException(self::SECRET_INVALID, 'The AI crawler ranges cache secret (catalog.cache_secret, default kernel.secret) must be at least 16 bytes.');
        }
    }

    /**
     * Whether the generation marker exists.
     *
     * @throws CatalogException `SNAPSHOT_UNAVAILABLE` when the pool throws
     */
    private function markerExists(): bool
    {
        try {
            return $this->pool->getItem($this->key . self::MARKER_SUFFIX)->isHit();
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    /**
     * The neutral failure of a pool that throws.
     */
    private function unavailable(Throwable $exception): CatalogException
    {
        $this->logger->warning('AI guard shared ranges unreadable from the cache pool; keeping the last good copy.', ['code' => 'SNAPSHOT_UNAVAILABLE', 'exception_class' => $exception::class]);

        return new CatalogException('SNAPSHOT_UNAVAILABLE', 'The shared AI crawler ranges are not available.', $exception);
    }
}
