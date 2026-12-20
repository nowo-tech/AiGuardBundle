<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

use Nowo\AiGuardBundle\Domain\Decision\DecisionCursor;

/**
 * One page of allow entries, newest first, and the cursor of the next page (null on the last one).
 */
final readonly class AllowEntryPage
{
    /**
     * @param list<AllowEntry> $rows
     */
    public function __construct(public array $rows, public ?DecisionCursor $next = null)
    {
    }
}
