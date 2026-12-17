<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;

/**
 * Discards decisions (`decisions.store: none`): events and logs only.
 */
final readonly class NullDecisionSink implements DecisionSinkInterface
{
    /**
     * {@inheritDoc}
     */
    public function write(DecisionRecord $record): void
    {
    }
}
