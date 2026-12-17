<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

/**
 * Evidence scoring of a zone (contract section 4.3): the prior probability of automation and the band thresholds.
 */
final readonly class Scoring
{
    /**
     * @param float $prior prior probability (0 < p < 1), default 0.05
     * @param float $mediumAt lowest score of the medium band
     * @param float $highAt lowest score of the high band
     *
     * @throws InvalidValueException when the values are out of range or not ordered
     */
    public function __construct(public float $prior = 0.05, public float $mediumAt = 0.5, public float $highAt = 0.85)
    {
        if ($prior <= 0.0 || $prior >= 1.0 || $mediumAt <= 0.0 || $highAt > 1.0 || $mediumAt >= $highAt) {
            throw InvalidValueException::of('scoring');
        }
    }
}
