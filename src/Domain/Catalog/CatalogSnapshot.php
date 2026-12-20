<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Model\Purpose;

use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function inet_pton;
use function preg_match_all;
use function preg_quote;
use function strlen;
use function strtolower;
use function usort;

/**
 * The immutable, compiled catalog the request path reads (contract section 15.1): entries, a single User-Agent token
 * pattern, and per entry the union of the ranges accepted from its sources. Built once per catalog version; it holds
 * no request data.
 */
final readonly class CatalogSnapshot
{
    /** @var array<string, CatalogEntry> */
    private array $entries;

    /** @var array<string, string> lowercase token => entry id */
    private array $tokens;

    private string $pattern;

    /** @var array<string, IpRangeSet> */
    private array $rangesByEntry;

    /** @var array<string, DateTimeImmutable> oldest fetch of the entry's sources */
    private array $fetchedByEntry;

    /** @var array<string, array<string, int>> entry id => packed address => Unix time of its reverse-DNS verification */
    private array $rdnsByEntry;

    /**
     * @param string $version catalog version plus a hash of the accepted ranges
     * @param list<CatalogEntry> $entries
     * @param array<string, SourceRanges> $sources accepted ranges by source URL
     */
    public function __construct(public string $version, public DateTimeImmutable $builtAt, array $entries, private array $sources)
    {
        $byId   = [];
        $tokens = [];
        $ranges = [];
        $fetch  = [];
        foreach ($entries as $entry) {
            $byId[$entry->id] = $entry;
            foreach ($entry->uaTokens as $token) {
                $tokens[strtolower($token)] ??= $entry->id;
            }
            $networks = [];
            $oldest   = null;
            foreach ($entry->rangeSources as $source) {
                $accepted = $sources[$source->url] ?? null;
                if (!$source->isSupported() || !$accepted instanceof SourceRanges) {
                    continue;
                }
                foreach ($accepted->ranges->networks() as $network) {
                    $networks[] = $network;
                }
                $oldest = !$oldest instanceof DateTimeImmutable || $accepted->fetchedAt < $oldest ? $accepted->fetchedAt : $oldest;
            }
            if ($oldest instanceof DateTimeImmutable) {
                $ranges[$entry->id] = new IpRangeSet($networks);
                $fetch[$entry->id]  = $oldest;
            }
        }
        $rdns = [];
        foreach ($sources as $accepted) {
            $entryId = $accepted->source->rdnsEntry();
            if ($entryId === null || !isset($byId[$entryId])) {
                continue;
            }
            foreach ($accepted->verifiedAt as $address => $verifiedAt) {
                $packed = @inet_pton((string) $address);
                if ($packed !== false) {
                    $rdns[$entryId][$packed] = $verifiedAt;
                }
            }
        }
        $this->rdnsByEntry    = $rdns;
        $this->entries        = $byId;
        $this->tokens         = $tokens;
        $this->rangesByEntry  = $ranges;
        $this->fetchedByEntry = $fetch;
        $this->pattern        = self::pattern(array_keys($tokens));
    }

    /**
     * The entry ids whose tokens appear in a User-Agent, in order of first appearance, without duplicates.
     *
     * @return list<string>
     */
    public function matchUserAgent(string $userAgent): array
    {
        if ($this->pattern === '' || $userAgent === '' || preg_match_all($this->pattern, $userAgent, $matches) < 1) {
            return [];
        }
        $ids = [];
        foreach ($matches[0] as $token) {
            $id = $this->tokens[strtolower($token)] ?? null;
            if ($id !== null && !isset($ids[$id])) {
                $ids[$id] = $id;
            }
        }

        return array_keys($ids);
    }

    /**
     * An entry by id.
     */
    public function entry(string $id): ?CatalogEntry
    {
        return $this->entries[$id] ?? null;
    }

    /**
     * All entries.
     *
     * @return list<CatalogEntry>
     */
    public function entries(): array
    {
        return array_values($this->entries);
    }

    /**
     * The accepted ranges of an entry, or null when none of its sources has been accepted yet.
     */
    public function rangesOf(string $entryId): ?IpRangeSet
    {
        return $this->rangesByEntry[$entryId] ?? null;
    }

    /**
     * When the oldest accepted source of an entry was fetched.
     */
    public function rangesFetchedAt(string $entryId): ?DateTimeImmutable
    {
        return $this->fetchedByEntry[$entryId] ?? null;
    }

    /**
     * When the reverse-DNS check (0.2.1) verified that an address belongs to an entry's operator (Unix time), or null.
     * An O(1) lookup in memory: no DNS on the request path.
     */
    public function rdnsVerifiedAt(string $entryId, string $ip): ?int
    {
        $packed = $ip === '' ? false : @inet_pton(Cidr::unmap($ip));

        return $packed === false ? null : $this->rdnsByEntry[$entryId][$packed] ?? null;
    }

    /**
     * The agent entry whose published ranges hold an address (contract section 4.2 step 5), if any.
     */
    public function agentByNetwork(string $ip): ?CatalogEntry
    {
        foreach ($this->rangesByEntry as $id => $ranges) {
            $entry = $this->entries[$id];
            if ($entry->purpose === Purpose::Agent && $ranges->contains($ip)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The accepted ranges by source URL.
     *
     * @return array<string, SourceRanges>
     */
    public function sources(): array
    {
        return $this->sources;
    }

    /**
     * One case-insensitive pattern of all tokens, longest first, bounded by non-alphanumerics.
     *
     * @param list<string> $tokens
     */
    private static function pattern(array $tokens): string
    {
        if ($tokens === []) {
            return '';
        }
        usort($tokens, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return '/(?<![a-z0-9])(?:' . implode('|', array_map(static fn (string $token): string => preg_quote($token, '/'), $tokens)) . ')(?![a-z0-9])/i';
    }
}
