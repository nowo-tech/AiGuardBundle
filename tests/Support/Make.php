<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Confidence;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Stage;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;

/**
 * Builders of test data: a small catalog (a training crawler with ranges, a search crawler with ranges, an unverifiable
 * crawler, a user fetcher and an agent with ranges), snapshots, facts and verdicts.
 */
final class Make
{
    /** Ranges URL of the training crawler. */
    public const TRAIN_URL = 'https://ranges.example.com/trainbot.json';

    /** Ranges URL of the search crawler. */
    public const SEARCH_URL = 'https://ranges.example.com/searchbot.json';

    /** Ranges URL of the agent. */
    public const AGENT_URL = 'https://ranges.example.org/agent.json';

    /** Fixed "now" of the tests. */
    public const NOW = '2026-12-17 10:00:00';

    /**
     * The test catalog entries.
     *
     * @return list<CatalogEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry('acme.trainbot', 'acme', 'ai', Purpose::Training, ['TrainBot'], [new RangeSource(self::TRAIN_URL, RangeSource::PREFIXES_JSON)]),
            self::entry('acme.user', 'acme', 'ai', Purpose::UserFetch, ['Acme-User'], []),
            self::entry('finder.searchbot', 'finder', 'search_engine', Purpose::Search, ['SearchBot'], [new RangeSource(self::SEARCH_URL, RangeSource::PREFIXES_JSON)]),
            self::entry('other.scraper', 'other', 'ai', Purpose::Training, ['Scraper-X'], [new RangeSource('https://other.example.net/sail', RangeSource::SAIL_TOML)]),
            self::entry('acme.agent', 'acme', 'ai', Purpose::Agent, [], [new RangeSource(self::AGENT_URL, RangeSource::PREFIXES_JSON)]),
        ];
    }

    /**
     * One entry.
     *
     * @param list<string> $tokens
     * @param list<RangeSource> $sources
     */
    public static function entry(string $id, string $operator, string $group, Purpose $purpose, array $tokens, array $sources): CatalogEntry
    {
        return new CatalogEntry($id, $operator, $group, $id, $purpose, $tokens, $tokens, false, 'yes', $sources, [], null, 'vendor');
    }

    /**
     * Accepted ranges: the training crawler in 192.0.2.0/24 and 2001:db8:1::/48, the search crawler in
     * 198.51.100.0/24, the agent in 203.0.113.0/24.
     *
     * @return array<string, SourceRanges>
     */
    public static function ranges(?DateTimeImmutable $fetchedAt = null): array
    {
        $at = $fetchedAt ?? new DateTimeImmutable(self::NOW);

        return [
            self::TRAIN_URL  => new SourceRanges(new RangeSource(self::TRAIN_URL, RangeSource::PREFIXES_JSON), IpRangeSet::fromStrings(['192.0.2.0/24', '2001:db8:1::/48']), $at, 'h1'),
            self::SEARCH_URL => new SourceRanges(new RangeSource(self::SEARCH_URL, RangeSource::PREFIXES_JSON), IpRangeSet::fromStrings(['198.51.100.0/24']), $at, 'h2'),
            self::AGENT_URL  => new SourceRanges(new RangeSource(self::AGENT_URL, RangeSource::PREFIXES_JSON), IpRangeSet::fromStrings(['203.0.113.0/24']), $at, 'h3'),
        ];
    }

    /**
     * A snapshot of the test catalog.
     *
     * @param array<string, SourceRanges>|null $ranges null = {@see ranges()}
     */
    public static function snapshot(?array $ranges = null): CatalogSnapshot
    {
        return new CatalogSnapshot('test+1', new DateTimeImmutable(self::NOW), self::entries(), $ranges ?? self::ranges());
    }

    /**
     * Request facts.
     *
     * @param array<string, string> $headers
     */
    public static function facts(string $userAgent = 'Mozilla/5.0', string $ip = '192.0.2.10', string $path = '/kb/page', ?string $route = null, ?string $controller = null, bool $authenticated = false, ?string $tenant = null, string $method = 'GET', array $headers = []): RequestFacts
    {
        return new RequestFacts($method, 'https', 'www.example.com', $path, $ip, $userAgent, $headers, $route, $controller, $authenticated, $tenant === null ? null : new TenantRef($tenant), 'corr-1');
    }

    /**
     * A verdict.
     */
    public static function verdict(VerdictClass $class, ?string $entry = 'acme.trainbot', string $operator = 'acme', string $group = 'ai', Purpose $purpose = Purpose::Training, Band $band = Band::High): Verdict
    {
        return new Verdict($class, $entry, $entry === null ? null : $operator, $entry === null ? null : $group, $purpose, new Confidence($band === Band::Low ? 0.1 : 0.9, $band), ['UA_TOKEN:x'], Stage::Edge, 'test+1', new DateTimeImmutable(self::NOW));
    }
}
