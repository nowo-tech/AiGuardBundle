<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function is_finite;

/**
 * Score (0…1) and band of a verdict; facts and claims are 1.0 / high.
 */
final readonly class Confidence
{
    /**
     * @throws InvalidValueException when the score is outside 0…1
     */
    public function __construct(public float $score, public Band $band)
    {
        if (!is_finite($score) || $score < 0.0 || $score > 1.0) {
            throw InvalidValueException::of('confidence score');
        }
    }

    /**
     * Full confidence (a fact or a self-declaration).
     */
    public static function certain(): self
    {
        return new self(1.0, Band::High);
    }
}
