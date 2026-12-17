<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A request was stopped, or would have been in `enforce` (`action` differs from `wouldAction` in `observe` mode and
 * for dry-run rules). Dispatched once the decision is final, before the response.
 */
final readonly class AiPolicyEnforced
{
    /**
     * Creates the ai policy enforced.
     */
    public function __construct(
        public DecisionId $decisionId,
        public ZoneId $zone,
        public Mode $mode,
        public Action $action,
        public Action $wouldAction,
        public ReasonCode $reason,
        public string $ruleRef,
    ) {
    }
}
