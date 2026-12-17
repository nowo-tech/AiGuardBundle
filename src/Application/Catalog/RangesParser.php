<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use JsonException;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function array_is_list;
use function count;
use function is_array;
use function is_string;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Reads a `prefixes_json` ranges file strictly: an object with a `prefixes` list of objects holding exactly one of
 * `ipv4Prefix` / `ipv6Prefix` (other top-level keys such as `creationTime` are ignored). At most `maxPrefixes`.
 */
final readonly class RangesParser
{
    /**
     * Creates the ranges parser.
     */
    public function __construct(private int $maxPrefixes = 50_000)
    {
    }

    /**
     * The networks of the file.
     *
     * @throws CatalogException `RANGES_INVALID` when the body does not have the expected shape
     */
    public function parse(string $body): IpRangeSet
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
        $networks = [];
        foreach ($prefixes as $prefix) {
            $value = is_array($prefix) && count($prefix) === 1 ? ($prefix['ipv4Prefix'] ?? $prefix['ipv6Prefix'] ?? null) : null;
            if (!is_string($value)) {
                throw new CatalogException('RANGES_INVALID', 'The ranges file holds an invalid prefix entry.');
            }
            try {
                $networks[] = Cidr::parse($value);
            } catch (InvalidValueException $exception) {
                throw new CatalogException('RANGES_INVALID', 'The ranges file holds an invalid prefix.', $exception);
            }
        }

        return new IpRangeSet($networks);
    }
}
