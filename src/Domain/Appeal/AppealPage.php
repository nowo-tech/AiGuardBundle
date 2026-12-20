<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;

/**
 * One page of appeals, newest first, and the cursor of the next page (null on the last one).
 */
final readonly class AppealPage
{
    /**
     * @param list<Appeal> $rows
     */
    public function __construct(public array $rows, public ?DecisionCursor $next = null)
    {
    }
}
