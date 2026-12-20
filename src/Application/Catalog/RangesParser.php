<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use JsonException;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Reads a ranges file strictly, in one of three formats, with the same caps (at most `maxPrefixes` networks, at most
 * {@see self::MAX_BYTES}, bounded nesting):
 *
 * - `prefixes_json`: an object with a `prefixes` list of objects holding exactly one of `ipv4Prefix` / `ipv6Prefix`
 *   (other top-level keys such as `creationTime` are ignored);
 * - `sail_toml` (0.2.1): a SAIL document in a strict TOML subset ({@see TomlSubsetReader}): `[[prefix_sets]]` with
 *   `ipv4_prefixes`, `ipv6_prefixes` or `prefixes` lists. When the document has `[[services]]`, only the prefix sets
 *   of the services named like one of the entry's tokens that declare `exhaustive = true` are read (a list that is not
 *   exhaustive cannot prove a spoof); no such service ⇒ refused;
 * - `cidr_text` (0.2.1): one network per line, `#` comments and blank lines ignored.
 */
final readonly class RangesParser
{
    /** Largest body read. */
    public const MAX_BYTES = 1_048_576;

    /**
     * Creates the ranges parser.
     */
    public function __construct(private int $maxPrefixes = 50_000, private TomlSubsetReader $toml = new TomlSubsetReader())
    {
    }

    /**
     * The networks of the file.
     *
     * @param list<string> $services the User-Agent tokens of the entries using the source (SAIL service names)
     *
     * @throws CatalogException `RANGES_INVALID` when the body does not have the expected shape, `FORMAT_NOT_SUPPORTED`
     *                          for a format this version cannot read
     */
    public function parse(string $body, string $format = RangeSource::PREFIXES_JSON, array $services = []): IpRangeSet
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new CatalogException('RANGES_INVALID', 'The ranges file is larger than allowed.');
        }

        return match ($format) {
            RangeSource::PREFIXES_JSON => $this->json($body),
            RangeSource::SAIL_TOML     => $this->sail($body, $services),
            RangeSource::CIDR_TEXT     => $this->text($body),
            default                    => throw new CatalogException('FORMAT_NOT_SUPPORTED', 'This source format cannot be read by this version.'),
        };
    }

    /**
     * `prefixes_json`.
     *
     * @throws CatalogException
     */
    private function json(string $body): IpRangeSet
    {
        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new CatalogException('RANGES_INVALID', 'The ranges file is not valid JSON.', $exception);
        }
        $prefixes = is_array($data) ? ($data['prefixes'] ?? null) : null;
        if (!is_array($prefixes) || !array_is_list($prefixes) || count($prefixes) > $this->maxPrefixes) {
            throw new CatalogException('RANGES_INVALID', 'The ranges file has no valid prefixes list.');
        }
        $values = [];
        foreach ($prefixes as $prefix) {
            $value = is_array($prefix) && count($prefix) === 1 ? ($prefix['ipv4Prefix'] ?? $prefix['ipv6Prefix'] ?? null) : null;
            if (!is_string($value)) {
                throw new CatalogException('RANGES_INVALID', 'The ranges file holds an invalid prefix entry.');
            }
            $values[] = $value;
        }

        return self::networks($values);
    }

    /**
     * `sail_toml`.
     *
     * @param list<string> $services
     *
     * @throws CatalogException
     */
    private function sail(string $body, array $services): IpRangeSet
    {
        $tables = $this->toml->read($body);
        $sets   = [];
        foreach ($tables['prefix_sets'] ?? [] as $set) {
            $name   = $set['name'] ?? '';
            $values = [];
            foreach (['ipv4_prefixes', 'ipv6_prefixes', 'prefixes'] as $key) {
                $list = $set[$key] ?? [];
                if (!is_array($list)) {
                    throw self::invalidSail();
                }
                foreach ($list as $value) {
                    if (!is_string($value)) {
                        throw self::invalidSail();
                    }
                    $values[] = $value;
                }
            }
            if (!is_string($name) || isset($sets[$name])) {
                throw self::invalidSail();
            }
            $sets[$name] = $values;
        }
        if ($sets === []) {
            throw new CatalogException('RANGES_INVALID', 'The SAIL document has no prefix sets.');
        }
        $values = [];
        foreach ($this->selected($tables['services'] ?? [], $services, $sets) as $name) {
            foreach ($sets[$name] as $value) {
                $values[] = $value;
            }
        }
        if (count($values) > $this->maxPrefixes) {
            throw new CatalogException('RANGES_INVALID', 'The SAIL document lists more networks than allowed.');
        }

        return self::networks($values);
    }

    /**
     * The prefix sets to read: every set without `[[services]]` (or without tokens to match), else the sets of the
     * matching exhaustive services.
     *
     * @param list<array<string, mixed>> $declared the `[[services]]` tables
     * @param list<string> $tokens
     * @param array<string, list<string>> $sets
     *
     * @throws CatalogException
     *
     * @return list<string>
     */
    private function selected(array $declared, array $tokens, array $sets): array
    {
        if ($declared === [] || $tokens === []) {
            return array_map(static fn (int|string $name): string => (string) $name, array_keys($sets));
        }
        $tokens   = array_map(strtolower(...), $tokens);
        $selected = [];
        foreach ($declared as $service) {
            $name  = $service['name'] ?? null;
            $lists = $service['prefix_sets'] ?? null;
            if (!is_string($name) || !is_array($lists)) {
                throw self::invalidSail();
            }
            if (($service['exhaustive'] ?? false) !== true || !in_array(strtolower($name), $tokens, true)) {
                continue;
            }
            foreach ($lists as $list) {
                if (!is_string($list) || !isset($sets[$list])) {
                    throw self::invalidSail();
                }
                $selected[$list] = $list;
            }
        }
        if ($selected === []) {
            throw new CatalogException('RANGES_INVALID', 'The SAIL document names no exhaustive service for this entry.');
        }

        return array_values($selected);
    }

    /**
     * `cidr_text`.
     *
     * @throws CatalogException
     */
    private function text(string $body): IpRangeSet
    {
        $values = [];
        foreach (explode("\n", $body) as $line) {
            $comment = strpos($line, '#');
            $line    = trim($comment === false ? $line : substr($line, 0, $comment));
            if ($line === '') {
                continue;
            }
            $values[] = $line;
            if (count($values) > $this->maxPrefixes) {
                throw new CatalogException('RANGES_INVALID', 'The ranges file lists more networks than allowed.');
            }
        }

        return self::networks($values);
    }

    /**
     * The networks of a list of CIDR strings.
     *
     * @param list<string> $values
     *
     * @throws CatalogException
     */
    private static function networks(array $values): IpRangeSet
    {
        $networks = [];
        foreach ($values as $value) {
            try {
                $networks[] = Cidr::parse($value);
            } catch (InvalidValueException $exception) {
                throw new CatalogException('RANGES_INVALID', 'The ranges file holds an invalid prefix.', $exception);
            }
        }

        return new IpRangeSet($networks);
    }

    /**
     * The error of a SAIL document of an unexpected shape.
     */
    private static function invalidSail(): CatalogException
    {
        return new CatalogException('RANGES_INVALID', 'The SAIL document has an invalid prefix set or service.');
    }
}
