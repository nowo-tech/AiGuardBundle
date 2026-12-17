<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * Confidence band of a verdict: facts are `high`; an evidence score is cut at the zone thresholds.
 */
enum Band: string
{
    case Low    = 'low';
    case Medium = 'medium';
    case High   = 'high';

    /**
     * The band of a score.
     *
     * @param float $mediumAt lowest score of the medium band
     * @param float $highAt lowest score of the high band
     */
    public static function of(float $score, float $mediumAt, float $highAt): self
    {
        return match (true) {
            $score >= $highAt   => self::High,
            $score >= $mediumAt => self::Medium,
            default             => self::Low,
        };
    }
}
