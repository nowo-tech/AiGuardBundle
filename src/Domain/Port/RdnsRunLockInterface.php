<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

/**
 * Keeps two reverse-DNS verify runs from overlapping (0.2.1, audit ZNW-L5): each run saves the verified set it built
 * from the state at its start, so an overlapping run would drop the other's new verifications.
 */
interface RdnsRunLockInterface
{
    /**
     * Runs `$work` while holding the lock; returns null without running it when another run holds the lock.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T|null
     */
    public function exclusive(callable $work): mixed;
}
