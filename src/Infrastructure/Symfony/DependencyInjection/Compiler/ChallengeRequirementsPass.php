<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ChallengeDefinitions;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function is_array;
use function is_string;

/**
 * Fails the build when a zone enables challenge with the default provider (the proof-of-work form bundle) and what
 * the challenge relies on is missing: the bundle's single-use replay store (`nowo_altcha_type.replay_protection`;
 * without it a solved challenge could be replayed) or the asset packages of its widget script (`framework.assets`).
 * The profile (`challenge.altcha_profile`) is declared by this bundle when the host has none.
 */
final class ChallengeRequirementsPass implements CompilerPassInterface
{
    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        $profile = $container->hasParameter(ChallengeDefinitions::ALTCHA_PARAMETER) ? $container->getParameter(ChallengeDefinitions::ALTCHA_PARAMETER) : null;
        if (!is_string($profile)) {
            return;
        }
        $replay = $container->hasParameter('nowo_altcha_type.replay_protection') ? $container->getParameter('nowo_altcha_type.replay_protection') : [];
        if (!is_array($replay) || ($replay['enabled'] ?? false) !== true) {
            throw new InvalidArgumentException('nowo_ai_guard.challenge: enable nowo_altcha_type.replay_protection (a solved challenge must be single use).');
        }
        if (!$container->has('assets.packages')) {
            throw new InvalidArgumentException('nowo_ai_guard.challenge: the challenge widget needs symfony/asset (framework.assets).');
        }
    }
}
