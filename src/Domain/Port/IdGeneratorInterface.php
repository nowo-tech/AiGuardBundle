<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\DecisionId;

/**
 * New ids (default: UUID version 7).
 */
interface IdGeneratorInterface
{
    /**
     * A new decision id.
     */
    public function decisionId(): DecisionId;

    /**
     * A new opaque row id (UUID).
     */
    public function rowId(): string;
}
