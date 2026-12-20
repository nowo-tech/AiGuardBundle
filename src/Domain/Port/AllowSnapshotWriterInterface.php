<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Exception\AiGuardException;

/**
 * Compiles the allow entries in force into this node's snapshot (after every change and from
 * `nowo:ai-guard:allowlist:compile`, scheduled every minute on every node). Atomic: readers see the old or the new
 * snapshot, never a part; concurrent compiles never leave an older state behind.
 */
interface AllowSnapshotWriterInterface
{
    /**
     * Writes the snapshot; returns the number of entries.
     *
     * @throws AiGuardException when the snapshot cannot be written
     */
    public function compile(): int;
}
