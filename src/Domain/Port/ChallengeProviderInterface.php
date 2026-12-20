<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;

/**
 * The proof-of-work behind the challenge interstitial (0.2 S3). The default adapter uses the proof-of-work form bundle
 * (AltchaTypeBundle, profile `ai_guard`); a host can alias `challenge.provider` to its own service.
 */
interface ChallengeProviderInterface
{
    /**
     * The HTML of the widget (placed inside the interstitial's form; it must post the solution in `$context->field`).
     */
    public function render(ChallengeContext $context): string;

    /**
     * Whether a posted solution is valid and was not used before (single use within its window).
     */
    public function verify(string $payload): bool;
}
