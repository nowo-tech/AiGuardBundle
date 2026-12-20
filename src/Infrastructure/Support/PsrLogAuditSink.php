<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * The default audit sink: one record on the `ai_guard` log channel at `audit.log_level` (default `notice`), with the
 * entry's flat context (actor, action, record id, tenant, before / after codes).
 */
final readonly class PsrLogAuditSink implements AiGuardAuditSinkInterface
{
    /**
     * @param string $level a PSR-3 level
     */
    public function __construct(private ?LoggerInterface $logger = null, private string $level = LogLevel::NOTICE)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function record(AuditEntry $entry): void
    {
        $this->logger?->log($this->level, 'AI guard policy audit: {action} by {actor}.', $entry->toArray());
    }
}
