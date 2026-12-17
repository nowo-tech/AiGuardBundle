<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;

/**
 * Takes a decision after the response was sent (`kernel.terminate`): the default writes it through the decision
 * store; the Messenger sink dispatches it to the host's transport. Nothing is buffered between requests.
 */
interface DecisionSinkInterface
{
    /**
     * Hands over one decision.
     */
    public function write(DecisionRecord $record): void;
}
