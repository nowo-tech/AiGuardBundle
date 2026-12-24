<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;

use function bin2hex;
use function clearstatcache;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function is_string;
use function mkdir;
use function random_bytes;
use function rename;
use function sprintf;
use function stat;
use function unlink;

use const LOCK_EX;

/**
 * The accepted vendor ranges as one JSON file per node (`catalog.snapshot_path`, default under `var/`). `save()` writes
 * a temporary file in the same directory and renames it over the old one, so a reader sees the old or the new file,
 * never half of one. The request path only stats the file (see the snapshot provider).
 */
final readonly class JsonFileRangesStore implements RangesStoreInterface
{
    /**
     * Creates the json file ranges store.
     *
     * @param CatalogDataInterface|null $data 0.3: the catalog whose sources a stored file may hold (null = any)
     */
    public function __construct(private string $path, private ?CatalogDataInterface $data = null)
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

        // An unreadable file decodes as an empty document: SNAPSHOT_UNREADABLE.
        return RangesJsonCodec::decode(is_string($body) ? $body : '', $this->data instanceof CatalogDataInterface ? RangesJsonCodec::allowedUrls($this->data) : null);
    }

    /**
     * {@inheritDoc}
     */
    public function save(array $ranges): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new CatalogException('SNAPSHOT_UNWRITABLE', 'The AI crawler ranges directory cannot be created.');
        }
        $temporary = sprintf('%s.%s.tmp', $this->path, bin2hex(random_bytes(6)));
        $body      = RangesJsonCodec::encode($ranges);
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
}
