<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A request got the challenge interstitial (0.2 S3). Dispatched on every issue, before the response: ids and codes
 * only, listeners must be cheap.
 */
final readonly class AiChallengeIssued
{
    /**
     * Creates the ai challenge issued.
     */
    public function __construct(
        public DecisionId $decisionId,
        public ZoneId $zone,
        public VerdictClass $verdictClass,
        public ReasonCode $reason,
        public string $ruleRef,
    ) {
    }
}
