<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A request was classified (contract section 12): dispatched for every class other than `unknown`, and for a sample
 * of `unknown` (`decisions.event_sample_rate`). Ids, enums and codes only. Listeners run on the request path: keep
 * them cheap.
 */
final readonly class AiTrafficClassified
{
    /**
     * Creates the ai traffic classified.
     */
    public function __construct(
        public DecisionId $decisionId,
        public ZoneId $zone,
        public VerdictClass $class,
        public ?string $entryId,
        public ?string $operatorId,
        public Purpose $purpose,
        public Band $band,
        public Action $action,
        public string $catalogVersion,
    ) {
    }
}
