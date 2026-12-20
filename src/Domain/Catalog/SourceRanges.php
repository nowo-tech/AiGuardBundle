<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use DateTimeImmutable;

/**
 * The ranges last accepted from one source: the networks, when they were fetched and the hash of the fetched body. A
 * synthetic reverse-DNS source (0.2.1) also carries when each of its addresses was verified.
 */
final readonly class SourceRanges
{
    /**
     * @param array<string, int> $verifiedAt reverse-DNS sources: address (as listed in `$ranges`) ⇒ Unix time of its
     *                                       verification
     */
    public function __construct(
        public RangeSource $source,
        public IpRangeSet $ranges,
        public DateTimeImmutable $fetchedAt,
        public string $contentHash,
        public array $verifiedAt = [],
    ) {
    }
}
