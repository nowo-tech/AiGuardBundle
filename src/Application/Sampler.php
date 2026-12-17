<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use Random\Randomizer;

/**
 * Draws sampling decisions (stored `allow` rows, `unknown` events). Holds only the random engine.
 */
final readonly class Sampler
{
    /** Resolution of a draw. */
    private const SCALE = 1_000_000;

    /**
     * Creates the sampler.
     */
    public function __construct(private Randomizer $random = new Randomizer())
    {
    }

    /**
     * Whether a draw at the rate hits (0 never, 1 always).
     */
    public function hit(float $rate): bool
    {
        if ($rate <= 0.0) {
            return false;
        }
        if ($rate >= 1.0) {
            return true;
        }

        return $this->random->getInt(0, self::SCALE - 1) < (int) ($rate * self::SCALE);
    }
}
