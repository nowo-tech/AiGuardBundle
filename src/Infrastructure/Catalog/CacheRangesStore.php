<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use JsonException;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function count;
use function explode;
use function hash;
use function is_string;
use function microtime;
use function preg_match;
use function sprintf;
use function substr;

/**
 * The accepted vendor ranges in a shared PSR-6 cache pool (0.3, Beacon spec 298: several pods, one set of ranges;
 * `catalog.store: cache`). Two items:
 *
 * - `<key>`: **one** string holding the generation, a newline and the whole ranges document (the JSON of the file
 *   store, which never contains a raw newline), written with a single `save()`, so a reader gets the previous value or
 *   the new one, never half of one;
 * - `<key>.generation`: the generation alone, a short string, written **after** the data. It is the cheap stamp a pod
 *   reads at most every `catalog.refresh_seconds` (one small GET) before it reads the data.
 *
 * The generation is `<unix microseconds, 16 digits>-<first 16 hex of the SHA-256 of the document>`: it grows with time
 * and differs whenever the content or the write differ. Two refreshers at once each write a complete value, data then
 * marker; whichever data write lands last is what every pod reads, and a marker that names the other write only makes
 * a pod read the data once more (the snapshot provider rebuilds only when the content changed).
 *
 * Failures. A pool that throws is `SNAPSHOT_UNAVAILABLE`; a failed `save()` is `SNAPSHOT_UNWRITABLE`. A miss is
 * "nothing saved yet" and answers `[]`, exactly like a missing ranges file, so a refresher whose shared copy was evicted
 * or flushed fetches every source again instead of failing for ever. Symfony's adapters report an unreachable server
 * as a miss, though, so the instance the snapshot provider reads through is built with `$keepLastGood`: once it has
 * read a generation, a miss is `SNAPSHOT_UNAVAILABLE` too, and the provider keeps its last good compiled copy (before
 * the first generation it still answers `[]`: the catalog without ranges, as with a missing file). Logs carry the
 * error code and the exception class only (never the pool's message, which may hold a DSN).
 *
 * Worker-safe: the pool is the shared state; the only property written is whether this instance has read or written a
 * generation, a process-wide fact about the shared store, never request data (nothing to reset).
 */
final class CacheRangesStore implements RangesStoreInterface
{
    /** Default key of the data item (the marker is `<key>.generation`). */
    public const DEFAULT_KEY = 'nowo_ai_guard.ranges';

    /** Suffix of the marker item. */
    public const MARKER_SUFFIX = '.generation';

    /** Accepted keys (PSR-6 safe characters). */
    public const KEY_PATTERN = '/^[A-Za-z0-9_.]{1,64}$/D';

    /** A generation: 16 digits of microseconds, a dash, 16 hex characters. */
    private const GENERATION_PATTERN = '/^[0-9]{16}-[0-9a-f]{16}$/D';

    private bool $seen = false;

    /**
     * Creates the cache ranges store.
     *
     * @param CacheItemPoolInterface $pool shared pool (Redis, Memcached, PDO…; not a per-pod filesystem or APCu pool)
     * @param string $key data item key; the marker is `<key>.generation`
     * @param bool $keepLastGood true for the read path: a miss after a generation was read is `SNAPSHOT_UNAVAILABLE`
     *
     * @throws CatalogException `STORE_KEY_INVALID` for a key outside {@see self::KEY_PATTERN}
     */
    public function __construct(
        private readonly CacheItemPoolInterface $pool,
        private readonly string $key = self::DEFAULT_KEY,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly bool $keepLastGood = false,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new CatalogException('STORE_KEY_INVALID', 'The AI crawler ranges cache key must be 1 to 64 letters, digits, "_" or ".".');
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws CatalogException `SNAPSHOT_UNAVAILABLE` (pool down; with `$keepLastGood` also a miss after a generation),
     *                          `SNAPSHOT_UNREADABLE` (a value that is not a ranges document)
     */
    public function load(): array
    {
        try {
            $item = $this->pool->getItem($this->key);
            $hit  = $item->isHit();
            $raw  = $hit ? $item->get() : null;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
        if (!$hit) {
            if ($this->keepLastGood && $this->seen) {
                $this->logger->warning('AI guard shared ranges missing from the cache pool; keeping the last good copy.', ['code' => 'SNAPSHOT_UNAVAILABLE']);

                throw new CatalogException('SNAPSHOT_UNAVAILABLE', 'The shared AI crawler ranges are not available.');
            }

            return [];
        }
        [, $document] = self::unpack($raw);
        $ranges       = RangesJsonCodec::decode($document);
        $this->seen   = true; // @igor-ignore - process-wide fact about the shared store (a generation exists); never request data

        return $ranges;
    }

    /**
     * {@inheritDoc}
     *
     * Writes the data item, then the marker; each is one `save()`.
     *
     * @throws CatalogException `SNAPSHOT_UNWRITABLE`
     * @throws JsonException
     */
    public function save(array $ranges): void
    {
        $document   = RangesJsonCodec::encode($ranges);
        $generation = self::generation($document);
        $value      = $generation . "\n" . $document;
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
     * Generation of a document written now.
     */
    public static function generation(string $document): string
    {
        // Wall-clock microseconds (comparable across pods), then the content hash.
        return sprintf('%016d-%s', (int) (microtime(true) * 1_000_000), substr(hash('sha256', $document), 0, 16));
    }

    /**
     * Generation and document of a stored value.
     *
     * @throws CatalogException `SNAPSHOT_UNREADABLE`
     *
     * @return array{0: string, 1: string}
     */
    private static function unpack(mixed $raw): array
    {
        $parts = is_string($raw) ? explode("\n", $raw, 2) : [];
        if (count($parts) !== 2 || preg_match(self::GENERATION_PATTERN, $parts[0]) !== 1) {
            throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges cannot be read.');
        }

        return [$parts[0], $parts[1]];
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
