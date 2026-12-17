<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;

/**
 * Where the accepted vendor ranges live between syncs (default: one JSON file, replaced atomically).
 */
interface RangesStoreInterface
{
    /**
     * The accepted ranges by source URL (empty before the first sync).
     *
     * @return array<string, SourceRanges>
     */
    public function load(): array;

    /**
     * Replaces the accepted ranges atomically.
     *
     * @param array<string, SourceRanges> $ranges
     */
    public function save(array $ranges): void;

    /**
     * A cheap stamp that changes whenever `save()` ran (for example the file's modification time and size); null when
     * nothing was saved yet.
     */
    public function stamp(): ?string;
}
