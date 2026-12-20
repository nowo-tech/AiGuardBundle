<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

/**
 * One page of the decision list, newest first, with the cursor of the next (older) page when there is one.
 */
final readonly class DecisionPage
{
    /**
     * @param list<StoredDecision> $rows
     */
    public function __construct(public array $rows, public ?DecisionCursor $next = null)
    {
    }
}
