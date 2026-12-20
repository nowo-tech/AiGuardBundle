<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;

/**
 * Where the policy audit trail goes (0.2 S2): the `ai_guard` log channel by default, the host's audit log through the
 * bridge (`audit.auditkit`), or a host sink (`audit.sink`). Entries carry ids and codes only.
 */
interface AiGuardAuditSinkInterface
{
    /**
     * Records one entry.
     */
    public function record(AuditEntry $entry): void;
}
