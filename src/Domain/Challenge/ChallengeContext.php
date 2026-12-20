<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Challenge;

/**
 * What a challenge provider needs to render its widget on the interstitial: the zone, the name of the form field the
 * solution is posted in, and the CSP nonce of the page (null when the host sets none).
 */
final readonly class ChallengeContext
{
    /** Default form field of the solution. */
    public const FIELD = 'ai_guard_solution';

    /**
     * Creates the challenge context.
     */
    public function __construct(public string $zone, public string $field = self::FIELD, public ?string $nonce = null)
    {
    }
}
