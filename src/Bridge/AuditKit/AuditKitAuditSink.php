<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\AuditKit;

use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;

/**
 * Records the policy audit trail in the audit bundle's action log (`audit.auditkit`, default on when its recorder
 * exists): action `ai_guard.<action>`, the tenant as scope, the entry's flat context (ids and codes only).
 */
final readonly class AuditKitAuditSink implements AiGuardAuditSinkInterface
{
    /**
     * Creates the sink.
     */
    public function __construct(private ActionLogRecorderInterface $recorder)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(AuditEntry $entry): void
    {
        $this->recorder->recordAndFlush('ai_guard.' . $entry->action, null, null, $entry->toArray(), $entry->tenant);
    }
}
