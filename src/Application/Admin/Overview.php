<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Admin;

/**
 * The traffic overview of the admin UI (from the daily aggregates): totals of the last 7 and 30 UTC days, what
 * observe zones would have blocked or challenged, spoofed claims, the zone × class × action breakdown and the top
 * operators.
 */
final readonly class Overview
{
    /** Operators listed in {@see self::$topOperators}. */
    public const TOP_OPERATORS = 10;

    /**
     * @param array{7: int, 30: int} $hits
     * @param array{7: int, 30: int} $blocked
     * @param array{7: int, 30: int} $wouldBlock
     * @param array{7: int, 30: int} $wouldChallenge
     * @param array{7: int, 30: int} $spoofed
     * @param list<array{zone: string, verdict_class: string, action: string, hits_7: int, hits_30: int, would_7: int}> $breakdown
     * @param list<array{operator: string, hits_7: int, hits_30: int}> $topOperators
     */
    public function __construct(
        public string $today,
        public array $hits,
        public array $blocked,
        public array $wouldBlock,
        public array $wouldChallenge,
        public array $spoofed,
        public array $breakdown,
        public array $topOperators,
    ) {
    }
}
