<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogState;

/**
 * Health of one ranges source: its accepted ranges (age, size) and its last sync outcome.
 */
final readonly class SourceStatus
{
    /**
     * @param list<string> $entries entry ids using the source
     * @param bool $supported whether its format is read (readable and enabled in `catalog.formats`)
     */
    public function __construct(
        public string $url,
        public string $format,
        public array $entries,
        public ?DateTimeImmutable $acceptedAt,
        public int $networks,
        public ?CatalogState $lastState,
        public bool $stale,
        public bool $supported = true,
    ) {
    }
}
