<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiGuardBundle\Application\Challenge\ChallengeGate;
use Nowo\AiGuardBundle\Application\Challenge\PassIssuer;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Bridge\Altcha\AltchaChallengeProvider;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\PassTokenCodecInterface;
use Nowo\AiGuardBundle\Infrastructure\Challenge\HmacPassTokenCodec;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\ChallengeController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeRateLimiter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AltchaTypeBundle\NowoAltchaTypeBundle;
use Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry;
use Nowo\AltchaTypeBundle\Service\AltchaVerifierInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function class_exists;
use function in_array;
use function is_array;
use function is_string;
use function preg_quote;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;

/**
 * Registers the challenge services (0.2 S3) when at least one zone opted in: the pass codec (HMAC, env-only keys with
 * rotation), the gate of the request path, the pass issuer, the provider (the proof-of-work form bundle by default;
 * missing, the build fails, Q-AG2-2; appeals use it too, {@see AppealDefinitions}), the interstitial, the rate-limited verify endpoint and its route. The verify path
 * and the proof-of-work bundle's challenge path are exempt from classification.
 *
 * @phpstan-type ChallengeConfig array{provider: string, altcha_profile: string, pass_ttl: int, secret: ?string, key_id: string, previous: array<string, string>, path: string, rate_limit: array{per_minute: int, global_per_minute: int, cache_pool: string}}
 */
final class ChallengeDefinitions
{
    /** Parameter: the verify path, null when no zone opted in. */
    public const PATH_PARAMETER = 'nowo_ai_guard.challenge.path';

    /** Parameter: the proof-of-work profile, null without the default provider. */
    public const ALTCHA_PARAMETER = 'nowo_ai_guard.challenge.altcha_profile';

    /**
     * The exempt path patterns the challenge adds (none when no zone opted in): the verify path, and the proof-of-work
     * bundle's challenge path (also for the appeal form).
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @return list<string>
     */
    public static function exemptPaths(array $config): array
    {
        $zones   = ConfigurationTree::challengeZones($config) !== [];
        $appeals = ConfigurationTree::appealsEnabled($config);
        if ((!$zones && !$appeals) || !is_array($config['challenge'] ?? null) || !is_string($config['challenge']['path'] ?? null)) {
            return [];
        }
        $paths = $zones ? ['^' . preg_quote($config['challenge']['path']) . '$'] : [];
        if (($config['challenge']['provider'] ?? null) === ConfigurationTree::ALTCHA) {
            $paths[] = '^' . preg_quote(AltchaChallengeProvider::CHALLENGE_PATH) . '$';
        }

        return $paths;
    }

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException on a weak secret or a missing package
     */
    public static function register(ContainerBuilder $container, array $config, Reference $clock, Reference $events, Reference $logger): void
    {
        $container->setParameter(self::PATH_PARAMETER, null);
        $container->setParameter(self::ALTCHA_PARAMETER, null);
        if (ConfigurationTree::challengeZones($config) === []) {
            return;
        }
        /** @var ChallengeConfig $challenge */
        $challenge = $config['challenge'];
        $secret    = (string) $challenge['secret'];
        foreach (['secret' => $secret] + $challenge['previous'] as $id => $value) {
            // a parameter or an env placeholder is checked when the key is first used (HmacPassTokenCodec)
            if (!str_contains($value, '%') && !str_starts_with($value, 'env_') && strlen($value) < HmacPassTokenCodec::MIN_SECRET_BYTES) {
                throw new InvalidArgumentException(sprintf('nowo_ai_guard.challenge.%s: use at least %d bytes (a random value from the environment).', $id === 'secret' ? 'secret' : 'previous.' . $id, HmacPassTokenCodec::MIN_SECRET_BYTES));
            }
        }
        self::requirePackage(RateLimiterFactory::class, 'symfony/rate-limiter', 'the verify endpoint is rate-limited');
        $container->setParameter(self::PATH_PARAMETER, $challenge['path']);
        $container->setDefinition(HmacPassTokenCodec::class, new Definition(HmacPassTokenCodec::class, [$challenge['key_id'], $secret, $challenge['previous']]));
        $container->setAlias(PassTokenCodecInterface::class, HmacPassTokenCodec::class);
        $container->setDefinition(ChallengeGate::class, new Definition(ChallengeGate::class, [new Reference(PassTokenCodecInterface::class)]));
        $container->getDefinition(GuardRequest::class)->setArgument('$challenges', new Reference(ChallengeGate::class));
        $container->setDefinition(PassIssuer::class, (new Definition(PassIssuer::class, [
            new Reference(PassTokenCodecInterface::class),
            new Reference(AiGuardConfigProviderInterface::class),
            $clock,
            $events,
            $challenge['key_id'],
        ]))->setArgument('$fallback', new Reference(AiGuardSettings::class))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));

        self::provider($container, $challenge, 'a zone enables challenge');
        $container->setDefinition(ChallengeResponseFactory::class, new Definition(ChallengeResponseFactory::class, [
            new Reference(ChallengeProviderInterface::class),
            $challenge['path'],
            new Reference('twig', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('form.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        $storage = new Definition(CacheStorage::class, [new Reference($challenge['rate_limit']['cache_pool'])]);
        $container->setDefinition(ChallengeRateLimiter::class, new Definition(ChallengeRateLimiter::class, [
            new Definition(RateLimiterFactory::class, [['id' => 'nowo_ai_guard_challenge', 'policy' => 'sliding_window', 'limit' => $challenge['rate_limit']['per_minute'], 'interval' => '1 minute'], $storage]),
            $clock,
            $secret,
            new Definition(RateLimiterFactory::class, [['id' => 'nowo_ai_guard_challenge_global', 'policy' => 'sliding_window', 'limit' => $challenge['rate_limit']['global_per_minute'], 'interval' => '1 minute'], $storage]),
        ]));
        $container->setDefinition(ChallengeController::class, (new Definition(ChallengeController::class, [
            new Reference(PolicySet::class),
            new Reference(ChallengeProviderInterface::class),
            new Reference(PassIssuer::class),
            new Reference(ChallengeRateLimiter::class),
            new Reference(ChallengeResponseFactory::class),
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->addTag('controller.service_arguments')->setPublic(true));
        if ($container->hasDefinition(AiGuardListener::class)) {
            $container->getDefinition(AiGuardListener::class)->setArgument('$challenges', new Reference(ChallengeResponseFactory::class));
        }
    }

    /**
     * Fails the build when a class of a package the challenge needs is missing.
     *
     * @throws InvalidArgumentException when the class does not exist
     */
    public static function requirePackage(string $class, string $package, string $why): void
    {
        if (!class_exists($class)) {
            throw new InvalidArgumentException(sprintf('nowo_ai_guard.challenge: %s; composer require %s.', $why, $package));
        }
    }

    /**
     * The provider (challenges and appeals share it, registered once): the proof-of-work form bundle (registered, or
     * the build fails) or a host service.
     *
     * @param array{provider: string, altcha_profile: string} $challenge
     * @param string $why what needs it, for the error
     *
     * @throws InvalidArgumentException when the proof-of-work form bundle is missing
     */
    public static function provider(ContainerBuilder $container, array $challenge, string $why): void
    {
        if ($container->hasAlias(ChallengeProviderInterface::class)) {
            return;
        }
        if ($challenge['provider'] !== ConfigurationTree::ALTCHA) {
            $container->setAlias(ChallengeProviderInterface::class, $challenge['provider']);

            return;
        }
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
        if (!is_array($bundles) || !in_array(NowoAltchaTypeBundle::class, $bundles, true)) {
            throw new InvalidArgumentException('nowo_ai_guard.challenge: ' . $why . '; register Nowo\AltchaTypeBundle\NowoAltchaTypeBundle (composer require nowo-tech/altcha-type-bundle), or set challenge.provider to your ChallengeProviderInterface service.');
        }
        $container->setParameter(self::ALTCHA_PARAMETER, $challenge['altcha_profile']);
        $container->setDefinition(AltchaChallengeProvider::class, new Definition(AltchaChallengeProvider::class, [
            new Reference(AltchaVerifierInterface::class),
            new Reference(AltchaTypeProfileRegistry::class),
            new Reference('router'),
            new Reference('assets.packages'),
            $challenge['altcha_profile'],
        ]));
        $container->setAlias(ChallengeProviderInterface::class, AltchaChallengeProvider::class);
    }
}
