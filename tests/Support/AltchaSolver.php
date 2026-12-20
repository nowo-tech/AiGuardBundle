<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\Solution;
use AltchaOrg\Altcha\SolveChallengeOptions;
use LogicException;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry;
use Nowo\AltchaTypeBundle\Service\AltchaChallengeFactory;
use Nowo\AltchaTypeBundle\Service\AltchaClientFactory;

/**
 * Solves proof-of-work challenges of the test kernel's cheap `ai_guard` profile (what the browser widget does).
 */
final class AltchaSolver
{
    /**
     * A solved payload, as the widget posts it.
     */
    public static function payload(): string
    {
        $profile   = ['cost' => 10, 'counter_min' => 3, 'counter_max' => 3, 'timeout' => 30.0, 'expires' => '+1 hour', 'floating' => false, 'hide_logo' => false, 'hide_footer' => false, 'algorithm' => 'PBKDF2', 'memory_cost' => null, 'parallelism' => null];
        $client    = new AltchaClientFactory(TestKernel::ALTCHA_HMAC, null, 'SHA-256');
        $challenge = (new AltchaChallengeFactory($client, new AltchaTypeProfileRegistry('ai_guard', ['ai_guard' => $profile])))->create('ai_guard');
        $solution  = $client->createClient()->solveChallenge(new SolveChallengeOptions(challenge: $challenge, algorithm: $client->createAlgorithm('PBKDF2'), timeout: 30.0));
        if (!$solution instanceof Solution) {
            throw new LogicException('unsolved');
        }

        return (new Payload($challenge, $solution))->toBase64();
    }
}
