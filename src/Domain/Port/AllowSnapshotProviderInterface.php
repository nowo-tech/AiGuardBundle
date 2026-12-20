<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshot;

/**
 * The database allow entries for the request path (0.2 S2, Q-AG2-3): from memory, replaced as a whole when the
 * snapshot changes. Never a query, a network call or a lock; never throws (an unreadable snapshot keeps the previous
 * one, or none).
 */
interface AllowSnapshotProviderInterface
{
    /**
     * The snapshot in force.
     */
    public function current(): AllowSnapshot;
}
