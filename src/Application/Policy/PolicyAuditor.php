<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Policy;

use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Writes policy audit entries through the sink, after the change committed. A failing sink is logged (action and
 * exception class only) and never undoes or hides the change.
 */
final readonly class PolicyAuditor
{
    /**
     * Creates the auditor.
     */
    public function __construct(private AiGuardAuditSinkInterface $sink, private LoggerInterface $logger = new NullLogger())
    {
    }

    /**
     * Records an entry.
     */
    public function record(AuditEntry $entry): void
    {
        try {
            $this->sink->record($entry);
        } catch (Throwable $exception) {
            $this->logger->error('AI guard audit sink failed; the change is kept.', ['action' => $entry->action, 'exception' => $exception::class]);
        }
    }
}
