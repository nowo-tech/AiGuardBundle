<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\Messenger;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;

/**
 * Writes a decision received from the transport. A redelivered message does not duplicate a stored row (insert by id).
 */
final readonly class RecordAiGuardDecisionHandler
{
    /**
     * Creates the record ai guard decision handler.
     */
    public function __construct(private DecisionStoreInterface $store)
    {
    }

    /**
     * Handles one message.
     */
    public function __invoke(RecordAiGuardDecision $message): void
    {
        $this->store->record(DecisionRecord::fromArray($message->record));
    }
}
