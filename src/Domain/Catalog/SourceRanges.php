<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use DateTimeImmutable;

/**
 * The ranges last accepted from one source: the networks, when they were fetched and the hash of the fetched body.
 */
final readonly class SourceRanges
{
    /**
     * Creates the source ranges.
     */
    public function __construct(
        public RangeSource $source,
        public IpRangeSet $ranges,
        public DateTimeImmutable $fetchedAt,
        public string $contentHash,
    ) {
    }
}
