<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use DateTimeImmutable;
use JsonException;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;

use function bin2hex;
use function clearstatcache;
use function dirname;
use function file_get_contents;
use function file_put_contents;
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

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;

/**
 * The accepted vendor ranges as one JSON file per node (`catalog.snapshot_path`, default under `var/`). `save()` writes
 * a temporary file in the same directory and renames it over the old one, so a reader sees the old or the new file,
 * never half of one. The request path only stats the file (see the snapshot provider).
 */
final readonly class JsonFileRangesStore implements RangesStoreInterface
{
    /** Format version of the file. */
    private const FORMAT = 1;

    /**
     * Creates the json file ranges store.
     */
    public function __construct(private string $path)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function load(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $body = @file_get_contents($this->path);
        try {
            $data = is_string($body) ? json_decode($body, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_array($data['sources'] ?? null)) {
            throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges cannot be read.');
        }
        $ranges = [];
        foreach ($data['sources'] as $source) {
            $item                       = self::source($source);
            $ranges[$item->source->url] = $item;
        }

        return $ranges;
    }

    /**
     * {@inheritDoc}
     */
    public function save(array $ranges): void
    {
        $sources = [];
        foreach ($ranges as $item) {
            $cidrs = [];
            foreach ($item->ranges->networks() as $network) {
                $cidrs[] = (string) $network;
            }
            $source = ['url' => $item->source->url, 'format' => $item->source->format, 'fetched_at' => $item->fetchedAt->format(DATE_ATOM), 'hash' => $item->contentHash, 'prefixes' => $cidrs];
            if ($item->verifiedAt !== []) {
                $source['verified_at'] = $item->verifiedAt;
            }
            $sources[] = $source;
        }
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges directory cannot be created.');
        }
        $temporary = sprintf('%s.%s.tmp', $this->path, bin2hex(random_bytes(6)));
        $body      = json_encode(['format' => self::FORMAT, 'sources' => $sources], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($temporary, $body, LOCK_EX) === false || !@rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges cannot be written.');
        }
        clearstatcache(true, $this->path);
    }

    /**
     * Inode, modification time and size: an atomic replace always gives a new inode.
     */
    public function stamp(): ?string
    {
        clearstatcache(true, $this->path);
        $stat = @stat($this->path);

        return $stat === false ? null : $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['size'];
    }

    /**
     * One stored source.
     *
     * @throws CatalogException
     */
    private static function source(mixed $source): SourceRanges
    {
        $invalid = new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges cannot be read.');
        if (!is_array($source) || !is_string($source['url'] ?? null) || !is_string($source['format'] ?? null) || !is_string($source['fetched_at'] ?? null) || !is_string($source['hash'] ?? null) || !is_array($source['prefixes'] ?? null)) {
            throw $invalid;
        }
        $fetched = DateTimeImmutable::createFromFormat(DATE_ATOM, $source['fetched_at']);
        $cidrs   = [];
        foreach ($source['prefixes'] as $prefix) {
            if (!is_string($prefix)) {
                throw $invalid;
            }
            $cidrs[] = $prefix;
        }
        $verified = $source['verified_at'] ?? [];
        if ($fetched === false || !is_array($verified)) {
            throw $invalid;
        }
        $verifiedAt = [];
        foreach ($verified as $address => $at) {
            if (!is_int($at)) {
                throw $invalid;
            }
            $verifiedAt[(string) $address] = $at;
        }
        try {
            $ranges = IpRangeSet::fromStrings($cidrs);
        } catch (InvalidValueException) {
            throw $invalid;
        }

        return new SourceRanges(new RangeSource($source['url'], $source['format']), $ranges, $fetched, $source['hash'], $verifiedAt);
    }
}
