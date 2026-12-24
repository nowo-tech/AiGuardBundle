<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Catalog;

use DateTimeImmutable;
use JsonException;
use Nowo\AiGuardBundle\Application\Catalog\PlausibilityGate;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;

use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * The JSON document of the accepted vendor ranges (format 1), shared by the file store and, since 0.3, the cache
 * store: `{"format": 1, "sources": [{url, format, fetched_at, hash, prefixes, verified_at?}]}`. Decoding validates
 * every field and every prefix; anything else is `SNAPSHOT_UNREADABLE`. Stateless.
 */
final class RangesJsonCodec
{
    /** Format version of the document. */
    public const FORMAT = 1;

    /**
     * The document of `$ranges`.
     *
     * @param array<string, SourceRanges> $ranges
     *
     * @throws JsonException
     */
    public static function encode(array $ranges): string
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

        return json_encode(['format' => self::FORMAT, 'sources' => $sources], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The ranges of a document, by source URL.
     *
     * 0.3 (audit ZPP-2): a network broader than the feed floor ({@see PlausibilityGate::MIN_PREFIX_V4} /
     * {@see PlausibilityGate::MIN_PREFIX_V6}) refuses the whole document, as the sync refuses such a feed; with
     * `$allowedUrls`, a source that is not one of them (not a catalog source, nor the `rdns:` source of a catalog
     * entry) is dropped.
     *
     * @param array<string, true>|null $allowedUrls source URLs kept (null = every URL)
     *
     * @throws CatalogException `SNAPSHOT_UNREADABLE`
     *
     * @return array<string, SourceRanges>
     */
    public static function decode(string $body, ?array $allowedUrls = null): array
    {
        try {
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || !is_array($data['sources'] ?? null)) {
            throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges cannot be read.');
        }
        $ranges = [];
        foreach ($data['sources'] as $source) {
            $item = self::source($source);
            foreach ($item->ranges->networks() as $network) {
                if ($network->prefix < ($network->isIpv6() ? PlausibilityGate::MIN_PREFIX_V6 : PlausibilityGate::MIN_PREFIX_V4)) {
                    throw new CatalogException('SNAPSHOT_UNREADABLE', 'The stored AI crawler ranges hold an implausibly broad network.');
                }
            }
            if ($allowedUrls === null || isset($allowedUrls[$item->source->url])) {
                $ranges[$item->source->url] = $item;
            }
        }

        return $ranges;
    }

    /**
     * The source URLs a stored document may hold: every range source of the catalog and the `rdns:` source of every
     * entry.
     *
     * @return array<string, true>
     */
    public static function allowedUrls(CatalogDataInterface $data): array
    {
        $urls = [];
        foreach ($data->entries() as $entry) {
            $urls[RangeSource::rdns($entry->id)->url] = true;
            foreach ($entry->rangeSources as $source) {
                $urls[$source->url] = true;
            }
        }

        return $urls;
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
