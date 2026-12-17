<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;

/**
 * Ranges kept in memory; `broken` makes `load()` fail.
 */
final class InMemoryRangesStore implements RangesStoreInterface
{
    public int $saves = 0;

    public int $loads = 0;

    public bool $broken = false;

    /**
     * @param array<string, SourceRanges> $ranges
     */
    public function __construct(public array $ranges = [], public ?string $stamp = null)
    {
    }

    public function load(): array
    {
        ++$this->loads;
        if ($this->broken) {
            throw new CatalogException('SNAPSHOT_UNREADABLE', 'Broken.');
        }

        return $this->ranges;
    }

    public function save(array $ranges): void
    {
        ++$this->saves;
        $this->ranges = $ranges;
        $this->stamp  = 'saved-' . $this->saves;
    }

    public function stamp(): ?string
    {
        return $this->stamp;
    }
}
