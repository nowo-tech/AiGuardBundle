<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Application\Appeal\AppealReviewer;
use Nowo\AiGuardBundle\Application\Appeal\AppealSubmitter;
use Nowo\AiGuardBundle\Application\DecisionRecordFactory;
use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\Policy\PolicyAuditor;
use Nowo\AiGuardBundle\Application\Purger;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardPersonalDataInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AppealStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAppealStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalPersonalData;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\PersonalDataCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AppealAdminController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AppealController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealDecisionType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealLinker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealRateLimiter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\BlockedResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AdminPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AppealPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\PolicyPages;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

use function array_keys;
use function class_exists;
use function in_array;
use function interface_exists;
use function is_array;
use function preg_quote;

/**
 * Registers the appeal services (0.2 S4) with `appeals.enabled`: the keyed tokens, the submitter and the reviewer, the
 * DBAL store and the personal data operations, the public form (rate-limited, with the challenge provider's proof of
 * work; the proof-of-work form bundle by default, missing, the build fails), the link of the 403 and challenge pages,
 * the purge of old appeals, the console command, and with `ui.enabled` the admin queue and review. The form path is
 * exempt from classification. Appeals need `allowlist.database` (checked by the configuration).
 *
 * @phpstan-type AppealsConfig array{enabled: bool, path: string, collect_contact: bool, allow_days: int, message_max: int, max_open: int, rate_limit: array{per_prefix: int, per_reference: int, global: int, status_per_prefix: int, cache_pool: string}}
 */
final class AppealDefinitions
{
    /** Parameter: the appeal path, null while appeals are off. */
    public const PATH_PARAMETER = 'nowo_ai_guard.appeals.path';

    /**
     * The exempt path patterns of the appeal form (none while appeals are off).
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @return list<string>
     */
    public static function exemptPaths(array $config): array
    {
        if (!ConfigurationTree::appealsEnabled($config)) {
            return [];
        }
        /** @var AppealsConfig $appeals */
        $appeals = $config['appeals'];

        return ['^' . preg_quote($appeals['path']) . '/'];
    }

    /**
     * Registers the services (after the challenge, the HTTP and the page services).
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException when a package the form needs is missing
     */
    public static function register(ContainerBuilder $container, array $config, Reference $clock, Reference $events, Reference $logger): void
    {
        $container->setParameter(self::PATH_PARAMETER, null);
        if (!ConfigurationTree::appealsEnabled($config)) {
            return;
        }
        /** @var AppealsConfig $appeals */
        $appeals = $config['appeals'];
        /** @var array{provider: string, altcha_profile: string} $challenge */
        $challenge = $config['challenge'];
        /** @var array{prefix_key_secret: string} $allowlist */
        $allowlist = $config['allowlist'];
        $bundles   = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
        if (!class_exists(RateLimiterFactory::class) || !interface_exists(FormFactoryInterface::class) || !is_array($bundles) || !in_array(TwigBundle::class, $bundles, true)) {
            throw new InvalidArgumentException('nowo_ai_guard.appeals.enabled: the appeal form needs symfony/rate-limiter, symfony/form and TwigBundle (symfony/twig-bundle).');
        }
        $p = ServiceDefinitions::P;
        $container->setParameter(self::PATH_PARAMETER, $appeals['path']);
        ChallengeDefinitions::provider($container, $challenge, 'appeals.enabled');

        $container->setDefinition(AppealKeys::class, new Definition(AppealKeys::class, [$allowlist['prefix_key_secret']]));
        $container->setDefinition(DbalAppealStore::class, new Definition(DbalAppealStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(WriteRunnerInterface::class)]));
        $container->setAlias(AppealStoreInterface::class, DbalAppealStore::class)->setPublic(true);
        $container->setDefinition(DbalPersonalData::class, new Definition(DbalPersonalData::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(WriteRunnerInterface::class), new Reference(AppealKeys::class)]));
        $container->setAlias(AiGuardPersonalDataInterface::class, DbalPersonalData::class)->setPublic(true);
        $container->setDefinition(AppealSubmitter::class, (new Definition(AppealSubmitter::class, [
            new Reference(AppealStoreInterface::class),
            new Reference(DecisionReaderInterface::class),
            new Reference(DecisionRecordFactory::class),
            new Reference(AllowPrefixKey::class),
            new Reference(AppealKeys::class),
            new Reference(IdGeneratorInterface::class),
            new Reference(AiGuardConfigProviderInterface::class),
            $events,
            $clock,
            $appeals['message_max'],
            $appeals['max_open'],
            new Reference(AiGuardSettings::class),
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        $container->setDefinition(AppealReviewer::class, (new Definition(AppealReviewer::class, [
            new Reference(AppealStoreInterface::class),
            new Reference(DecisionReaderInterface::class),
            new Reference(AllowlistManager::class),
            new Reference(AllowEntriesStoreInterface::class),
            new Reference(WriteRunnerInterface::class),
            new Reference(PolicyAuditor::class),
            $events,
            $clock,
            new Reference(AiGuardConfigProviderInterface::class),
            new Reference(AiGuardSettings::class),
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        $container->getDefinition(Purger::class)->setArgument('$appeals', new Reference(AppealStoreInterface::class));

        $limits  = $appeals['rate_limit'];
        $storage = new Definition(CacheStorage::class, [new Reference($limits['cache_pool'])]);
        $factory = static fn (string $id, int $limit): Definition => new Definition(RateLimiterFactory::class, [['id' => 'nowo_ai_guard_appeal_' . $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'], $storage]);
        $container->setDefinition(AppealRateLimiter::class, new Definition(AppealRateLimiter::class, [
            $factory('prefix', $limits['per_prefix']),
            $factory('reference', $limits['per_reference']),
            $factory('global', $limits['global']),
            $factory('status', $limits['status_per_prefix']),
            new Reference(AppealKeys::class),
            $clock,
        ]));
        $container->setDefinition(AppealLinker::class, (new Definition(AppealLinker::class, [new Reference(AppealKeys::class), $clock, $appeals['path']]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));
        $container->setDefinition(AppealType::class, (new Definition(AppealType::class))->addTag('form.type'));
        $container->setDefinition(AppealController::class, (new Definition(AppealController::class, [
            new Reference(AppealSubmitter::class),
            new Reference(AppealKeys::class),
            new Reference(AppealLinker::class),
            new Reference(AppealRateLimiter::class),
            new Reference(ChallengeProviderInterface::class),
            new Reference('twig'),
            new Reference('form.factory'),
            $clock,
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->addTag('controller.service_arguments')->setPublic(true));
        foreach ([BlockedResponseFactory::class, ChallengeResponseFactory::class] as $page) {
            if ($container->hasDefinition($page)) {
                $container->getDefinition($page)->setArgument('$appeals', new Reference(AppealLinker::class));
            }
        }
        $container->getDefinition(AiGuardRouteLoader::class)->setArgument('$appeal', $appeals['path']);
        $container->setDefinition(PersonalDataCommand::class, (new Definition(PersonalDataCommand::class, [new Reference(AiGuardPersonalDataInterface::class)]))
            ->addTag('console.command', ['command' => ServiceDefinitions::commandName(PersonalDataCommand::class)]));

        if ($container->hasDefinition(AdminPages::class)) {
            self::admin($container, $config, $clock);
        }
    }

    /**
     * The admin queue and review (with `ui.enabled`).
     *
     * @param array<string, mixed> $config
     */
    private static function admin(ContainerBuilder $container, array $config, Reference $clock): void
    {
        /** @var array{per_page: int, layout: ?string} $ui */
        $ui = $config['ui'];
        /** @var array<string, mixed> $zones */
        $zones = $config['zones'];
        $container->getDefinition(AdminPages::class)->setArgument('$appeals', true);
        foreach ([AppealFilterType::class, AppealDecisionType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag('form.type'));
        }
        $container->setDefinition(AppealPages::class, new Definition(AppealPages::class, [new Reference('router'), new Reference(AdminPages::class), new Reference(PolicyPages::class), $ui['layout']]));
        $container->setDefinition(AppealAdminController::class, (new Definition(AppealAdminController::class, [
            new Reference(AiGuardGuard::class),
            new Reference(AppealStoreInterface::class),
            new Reference(AppealReviewer::class),
            new Reference(AppealPages::class),
            new Reference(PolicyPages::class),
            new Reference('twig'),
            new Reference('form.factory'),
            new Reference('translator'),
            new Reference(RemoteDialogResponder::class),
            new Reference('router'),
            $clock,
            array_keys($zones),
            $ui['per_page'],
        ]))->addTag('controller.service_arguments')->setPublic(true));
    }
}
