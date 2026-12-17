<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Policy\Zone;

/**
 * Result of guarding one request: the decision, the zone it was taken in, and the record to write after the response
 * (null when it could not be built; the decision still applies).
 */
final readonly class GuardOutcome
{
    /**
     * Creates the guard outcome.
     */
    public function __construct(public Decision $decision, public Zone $zone, public ?DecisionRecord $record)
    {
    }
}
