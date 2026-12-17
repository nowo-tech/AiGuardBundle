<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * UUID version 7 ids (time-ordered: rows of one day stay together in the index).
 */
final readonly class UuidIdGenerator implements IdGeneratorInterface
{
    /**
     * {@inheritDoc}
     */
    public function decisionId(): DecisionId
    {
        return new DecisionId(Uuid::v7()->toRfc4122());
    }

    /**
     * {@inheritDoc}
     */
    public function rowId(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
