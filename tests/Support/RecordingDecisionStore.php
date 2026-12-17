<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;

/**
 * Keeps the recorded decisions and the purge cut-offs.
 */
final class RecordingDecisionStore implements DecisionStoreInterface
{
    /** @var list<DecisionRecord> */
    public array $records = [];

    /** @var list<string> */
    public array $purges = [];

    public function record(DecisionRecord $record): void
    {
        $this->records[] = $record;
    }

    public function purgeDecisions(DateTimeImmutable $before, int $chunk = 1000): int
    {
        $this->purges[] = 'decisions<' . $before->format('Y-m-d');

        return 3;
    }

    public function purgeAggregates(DateTimeImmutable $before): int
    {
        $this->purges[] = 'aggregates<' . $before->format('Y-m-d');

        return 2;
    }
}
