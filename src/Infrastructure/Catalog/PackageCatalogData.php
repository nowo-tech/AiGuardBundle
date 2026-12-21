<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use Nowo\AiCrawlerCatalog\AiCrawlerCatalog;
use Nowo\AiCrawlerCatalog\Exception\CatalogUnreadableException;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;

use function array_is_list;
use function in_array;
use function is_array;
use function is_bool;
use function is_string;
use function str_starts_with;

/**
 * Reads `nowo-tech/ai-crawler-catalog` (or a host file of the same format, `catalog.file`) once per process. The data
 * is immutable for the life of the worker; a new catalog version arrives with a deploy.
 */
final class PackageCatalogData implements CatalogDataInterface
{
    /** @var array{version: string, entries: list<CatalogEntry>}|null */
    private ?array $loaded = null;

    /**
     * @param string|null $path catalog file; null = the file shipped by the package
     * @param list<string> $formats range formats the host enabled (`catalog.formats`; `prefixes_json` always is)
     */
    public function __construct(private readonly ?string $path = null, private readonly array $formats = [RangeSource::PREFIXES_JSON])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function version(): string
    {
        return $this->load()['version'];
    }

    /**
     * {@inheritDoc}
     */
    public function entries(): array
    {
        return $this->load()['entries'];
    }

    /**
     * Loads and maps the catalog.
     *
     * @throws CatalogException `CATALOG_UNREADABLE` or `CATALOG_INVALID`
     *
     * @return array{version: string, entries: list<CatalogEntry>}
     */
    private function load(): array
    {
        // @igor-ignore - immutable package data, read once per process; it never holds request data.
        return $this->loaded ??= self::map($this->read(), $this->formats);
    }

    /**
     * The raw catalog.
     *
     * @throws CatalogException `CATALOG_UNREADABLE`
     *
     * @return array<string, mixed>
     */
    private function read(): array
    {
        try {
            return AiCrawlerCatalog::load($this->path);
        } catch (CatalogUnreadableException $exception) {
            throw new CatalogException('CATALOG_UNREADABLE', 'The AI crawler catalog cannot be read.', $exception);
        }
    }

    /**
     * Maps the raw data to entries.
     *
     * @param array<string, mixed> $data
     * @param list<string> $formats range formats the host enabled besides `prefixes_json`
     *
     * @throws CatalogException `CATALOG_INVALID`
     *
     * @return array{version: string, entries: list<CatalogEntry>}
     */
    public static function map(array $data, array $formats = []): array
    {
        $groups = [];
        foreach (self::list($data['operators'] ?? null) as $operator) {
            $groups[self::string($operator, 'id')] = self::string($operator, 'group');
        }
        $entries = [];
        foreach (self::list($data['entries'] ?? null) as $entry) {
            $operator     = self::string($entry, 'operator');
            $verification = is_array($entry['verification'] ?? null) ? $entry['verification'] : [];
            $source       = is_array($entry['source'] ?? null) ? $entry['source'] : [];
            $ranges       = [];
            foreach (self::list($verification['ranges'] ?? []) as $range) {
                $url = self::string($range, 'url');
                if (!str_starts_with($url, 'https://')) {
                    throw self::invalid();
                }
                $format   = self::string($range, 'format');
                $ranges[] = new RangeSource($url, $format, $format === RangeSource::PREFIXES_JSON || in_array($format, $formats, true));
            }
            $purpose = Purpose::tryFrom(self::string($entry, 'purpose'));
            $control = $entry['control_token'] ?? null;
            $agent   = $verification['signature_agent'] ?? null;
            if ($purpose === null || !isset($groups[$operator]) || !is_bool($control) || ($agent !== null && !is_string($agent))) {
                throw self::invalid();
            }
            $entries[] = new CatalogEntry(
                self::string($entry, 'id'),
                $operator,
                $groups[$operator],
                self::string($entry, 'product'),
                $purpose,
                self::strings($entry['ua_tokens'] ?? null),
                self::strings($entry['robots_tokens'] ?? null),
                $control,
                self::string($entry, 'honours_robots'),
                $ranges,
                self::strings($verification['dns_suffixes'] ?? []),
                $agent,
                self::string($source, 'quality'),
            );
        }

        return ['version' => self::string($data, 'catalog_version'), 'entries' => $entries];
    }

    /**
     * A list of objects.
     *
     * @throws CatalogException
     *
     * @return list<array<mixed>>
     */
    private static function list(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid();
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw self::invalid();
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * A list of strings.
     *
     * @throws CatalogException
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid();
        }
        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item) || $item === '') {
                throw self::invalid();
            }
            $strings[] = $item;
        }

        return $strings;
    }

    /**
     * A non-empty string field.
     *
     * @param array<mixed> $object
     *
     * @throws CatalogException
     */
    private static function string(array $object, string $key): string
    {
        $value = $object[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw self::invalid();
        }

        return $value;
    }

    /**
     * The error of a malformed catalog.
     */
    private static function invalid(): CatalogException
    {
        return new CatalogException('CATALOG_INVALID', 'The AI crawler catalog does not have the expected shape.');
    }
}
