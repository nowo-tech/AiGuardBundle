<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Allowlist;

use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Psr\Clock\ClockInterface;

use function array_map;
use function count;

/**
 * Compiles the allow entries in force into this node's snapshot file (Q-AG2-3): after every change, and from
 * `nowo:ai-guard:allowlist:compile` (schedule it every minute on every node; it also drops expired entries). The
 * database is read while the node's writer lock is held, so a compile that read older rows can never rename its file
 * over a newer one; an unchanged snapshot is not rewritten (workers keep theirs).
 */
final readonly class AllowSnapshotWriter implements AllowSnapshotWriterInterface
{
    /**
     * Creates the writer.
     */
    public function __construct(private AllowEntriesStoreInterface $store, private AllowSnapshotFile $file, private ClockInterface $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function compile(): int
    {
        // @igor-ignore - runs the closure at once under the node lock; nothing kept
        return $this->file->exclusive(function (): int {
            $entries = array_map(AllowSnapshotEntry::of(...), $this->store->active($this->clock->now()));
            try {
                $current = $this->file->load()->version;
            } catch (SnapshotException) {
                $current = null;
            }
            if ($current !== AllowSnapshotFile::versionOf($entries)) {
                $this->file->save($entries);
            }

            return count($entries);
        });
    }
}
