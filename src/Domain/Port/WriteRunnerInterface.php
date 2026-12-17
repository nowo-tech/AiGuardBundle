<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

/**
 * Runs a write unit: one transaction on the bundle's connection, replayed after a deadlock, lock-wait timeout or
 * serialization failure (REQ-RUNTIME-003). The work must be idempotent per attempt; it receives the attempt number.
 */
interface WriteRunnerInterface
{
    /**
     * Runs the work inside the unit and returns its result.
     *
     * @template T
     *
     * @param callable(int): T $work
     *
     * @return T
     */
    public function write(callable $work): mixed;
}
