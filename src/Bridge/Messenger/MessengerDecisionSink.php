<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\Messenger;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dispatches each decision to the host's bus on `kernel.terminate` (route `RecordAiGuardDecision` to an async
 * transport). Nothing is buffered in the service: one message per request, sent before the next request starts.
 */
final readonly class MessengerDecisionSink implements DecisionSinkInterface
{
    /**
     * Creates the messenger decision sink.
     */
    public function __construct(private MessageBusInterface $bus)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function write(DecisionRecord $record): void
    {
        $this->bus->dispatch(new RecordAiGuardDecision($record->toArray()));
    }
}
