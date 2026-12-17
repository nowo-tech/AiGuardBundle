<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;

/**
 * Writes the decision directly (`decisions.transport: terminate`), after the response was sent.
 */
final readonly class StoreDecisionSink implements DecisionSinkInterface
{
    /**
     * Creates the store decision sink.
     */
    public function __construct(private DecisionStoreInterface $store)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function write(DecisionRecord $record): void
    {
        $this->store->record($record);
    }
}
