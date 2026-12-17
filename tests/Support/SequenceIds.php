<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;

use function sprintf;

/**
 * Predictable ids.
 */
final class SequenceIds implements IdGeneratorInterface
{
    private int $next = 0;

    public function decisionId(): DecisionId
    {
        return new DecisionId($this->rowId());
    }

    public function rowId(): string
    {
        return sprintf('00000000-0000-7000-8000-%012d', ++$this->next);
    }
}
