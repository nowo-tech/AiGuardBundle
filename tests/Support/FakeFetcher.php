<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;

use function json_encode;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * Answers ranges URLs from a map; unknown URLs fail with `RANGES_FETCH_FAILED`.
 */
final class FakeFetcher implements RangesFetcherInterface
{
    /** @var list<string> */
    public array $fetched = [];

    /**
     * @param array<string, string> $bodies
     */
    public function __construct(public array $bodies = [])
    {
    }

    /**
     * A `prefixes_json` body.
     *
     * @param list<string> $cidrs
     */
    public static function body(array $cidrs): string
    {
        $prefixes = [];
        foreach ($cidrs as $cidr) {
            $prefixes[] = [str_contains($cidr, ':') ? 'ipv6Prefix' : 'ipv4Prefix' => $cidr];
        }

        return json_encode(['creationTime' => '2026-12-17T00:00:00', 'prefixes' => $prefixes], JSON_THROW_ON_ERROR);
    }

    public function fetch(string $url): string
    {
        $this->fetched[] = $url;
        if (!isset($this->bodies[$url])) {
            throw new CatalogException('RANGES_FETCH_FAILED', 'Unreachable.');
        }

        return $this->bodies[$url];
    }
}
