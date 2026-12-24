<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiCrawlerCatalog\AiCrawlerCatalog;
use Nowo\AiGuardBundle\Application\Admin\OverviewReport;
use Nowo\AiGuardBundle\Application\Catalog\CatalogStatus;
use Nowo\AiGuardBundle\Application\Catalog\CatalogSync;
use Nowo\AiGuardBundle\Application\Catalog\PlausibilityGate;
use Nowo\AiGuardBundle\Application\Catalog\RangesParser;
use Nowo\AiGuardBundle\Application\DecisionRecordFactory;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\Policy\SettingsManager;
use Nowo\AiGuardBundle\Application\PolicyEvaluator;
use Nowo\AiGuardBundle\Application\Purger;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Application\Sampler;
use Nowo\AiGuardBundle\Bridge\Messenger\MessengerDecisionSink;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecisionHandler;
use Nowo\AiGuardBundle\Domain\Exception\AiGuardException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Port\ActorResolverInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAccessCheckerInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReferenceBackfillInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\DetectorInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CompiledSnapshotProvider;
use Nowo\AiGuardBundle\Infrastructure\Catalog\JsonFileRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Catalog\PackageCatalogData;
use Nowo\AiGuardBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionReader;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\AiGuardBundle\Infrastructure\Http\GuardedRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\DisabledRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\InstanceTenantPolicy;
use Nowo\AiGuardBundle\Infrastructure\Support\NullCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionReader;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Infrastructure\Support\StoreDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\UuidIdGenerator;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute\AsAiGuardDetector;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\BackfillReferenceCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CatalogImportCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CatalogStatusCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\CatalogSyncCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\ClassifyCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\PurgeCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\AdminController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\PolicyController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\SimulatorController;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\AiGuardZonePass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AllowEntryType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\ConfirmChangeType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\DecisionFilterType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\SimulatorType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\BlockedResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AiGuardGuard;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\AllowAllAccessChecker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\ConfigurableAiGuardAccessChecker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Security\SecurityActorResolver;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\AdminPages;
use Nowo\AiGuardBundle\Infrastructure\Symfony\View\PolicyPages;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardInterface;
use Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Nowo\UiKitBundle\Dialog\RemoteDialogResponder;
use Nowo\UiKitBundle\NowoUiKitBundle;
use ReflectionClass;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function array_keys;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function parse_url;
use function sprintf;
use function strtolower;

use const PHP_URL_HOST;

/**
 * Registers the bundle's services from the processed configuration. Optional collaborators (logger, translator, Twig,
 * correlation id, Messenger) are wired only when present; required packages are checked with a clear message.
 *
 * @phpstan-import-type ZoneConfig from PolicyFactory
 * @phpstan-import-type AllowlistConfig from PolicyFactory
 *
 * @phpstan-type CatalogConfig array{file: ?string, store: string, snapshot_path: string, cache_pool: ?string, cache_key: string, cache_secret: string, cache_previous_secrets: list<string>, cache_max_bytes: int, max_age_days: int, refresh_seconds: int, formats: list<string>, outbound: array{enabled: bool, hosts: list<string>, timeout: float, max_bytes: int, max_change_ratio: float}}
 * @phpstan-type UiConfig array{enabled: bool, path_prefix: string, layout: ?string, per_page: int, simulator: bool}
 * @phpstan-type SecurityConfig array{access_roles: list<string>, manage_roles: list<string>, access_checker: ?string, allow_unauthenticated: bool}
 * @phpstan-type Config array{enabled: bool, mode: string, exempt_paths: list<string>, zones: array<string, ZoneConfig>, allowlist: AllowlistConfig, evidence_weights: array<string, float>, config_provider: ?string, tenant_resolver: ?string, tenant_policy_provider: ?string, catalog: CatalogConfig, decisions: array{store: string, transport: string, sample_rate: float, event_sample_rate: float}, retention: array{decisions_days: int, aggregates_days: int, allow_entries_days: int, catalog_states_per_source: int, appeals_days: int}, privacy: array{ip_hash_secret: string, store_ua_excerpt: bool}, doctrine: array{entity_manager: ?string, table_prefix: string, mapping: string}, write_unit: array{max_attempts: int}, ui: UiConfig, security: SecurityConfig, audit: array{auditkit: bool, sink: ?string, log_level: string}, challenge: array{pass_ttl: int, path: string, provider: string}, appeals: array{enabled: bool, collect_contact: bool, allow_days: int}, runtime: array<string, array{source: string, key: string, on_error: string, provider?: string|null}>}
 */
final class ServiceDefinitions
{
    /** Service and parameter prefix. */
    public const P = 'nowo_ai_guard.';

    /** Tag of evidence detectors. */
    public const DETECTOR_TAG = 'nowo_ai_guard.detector';

    /** 0.3: the ranges store the snapshot provider reads through with `catalog.store: cache` (keeps the last good copy). */
    public const RANGES_READER = 'nowo_ai_guard.catalog.ranges_reader';

    /** Console commands. */
    private const COMMANDS = [CatalogSyncCommand::class, CatalogStatusCommand::class, CatalogImportCommand::class, ClassifyCommand::class, PurgeCommand::class, BackfillReferenceCommand::class];

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException on an invalid policy or a missing package
     */
    public static function register(ContainerBuilder $container, array $config): void
    {
        /** @var Config $config */
        $clock  = new Reference('clock');
        $events = new Reference('event_dispatcher');
        $logger = new Reference('logger', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $policy = [$config['zones'], [...$config['exempt_paths'], ...ChallengeDefinitions::exemptPaths($config), ...AppealDefinitions::exemptPaths($config)], $config['allowlist'], [], $config['evidence_weights']];
        try {
            PolicyFactory::create(...$policy);
        } catch (AiGuardException $exception) {
            throw new InvalidArgumentException(sprintf('nowo_ai_guard: %s', $exception->getMessage()), 0, $exception);
        }
        $container->setParameter(AiGuardZonePass::ZONES_PARAMETER, array_keys($config['zones']));
        $container->setDefinition(PolicySet::class, (new Definition(PolicySet::class))->setFactory([PolicyFactory::class, 'create'])->setArguments($policy));

        $zoneModes = [];
        foreach ($config['zones'] as $id => $zone) {
            $zoneModes[(string) $id] = $zone['mode'];
        }
        $container->setDefinition(AiGuardSettings::class, (new Definition(AiGuardSettings::class))->setFactory([self::class, 'settings'])->setArguments([
            $config['mode'],
            $config['decisions']['sample_rate'],
            $config['decisions']['event_sample_rate'],
            $config['retention']['decisions_days'],
            $config['retention']['aggregates_days'],
            $config['retention']['allow_entries_days'],
            $config['challenge']['pass_ttl'],
            $config['appeals']['collect_contact'],
            $config['appeals']['allow_days'],
            $config['retention']['appeals_days'],
        ]));
        $container->setDefinition(StaticConfigProvider::class, new Definition(StaticConfigProvider::class, [new Reference(AiGuardSettings::class)]));
        $container->setAlias(AiGuardConfigProviderInterface::class, $config['config_provider'] ?? StaticConfigProvider::class);

        self::catalog($container, $config['catalog'], $config['retention']['catalog_states_per_source'], $clock, $events, $logger);
        self::storage($container, $config, $clock);
        PolicyDefinitions::register($container, $config, $clock, $events, $logger);
        $allowEntries = $config['allowlist']['database'] ?? false;

        $container->registerForAutoconfiguration(DetectorInterface::class)->addTag(self::DETECTOR_TAG);
        $container->registerAttributeForAutoconfiguration(AsAiGuardDetector::class, static function (ChildDefinition $definition, AsAiGuardDetector $attribute): void {
            $definition->addTag(self::DETECTOR_TAG, ['priority' => $attribute->priority]);
        });
        $container->setDefinition(RequestClassifier::class, new Definition(RequestClassifier::class, [
            new TaggedIteratorArgument(self::DETECTOR_TAG),
            $clock,
            $config['catalog']['max_age_days'] * 86400,
            $config['evidence_weights'],
        ]));
        $container->setDefinition(PolicyEvaluator::class, new Definition(PolicyEvaluator::class));
        $container->setDefinition(InstanceTenantPolicy::class, new Definition(InstanceTenantPolicy::class));
        $container->setAlias(TenantResolverInterface::class, $config['tenant_resolver'] ?? InstanceTenantPolicy::class);
        $container->setAlias(TenantPolicyProviderInterface::class, $config['tenant_policy_provider'] ?? InstanceTenantPolicy::class);
        $container->setDefinition(UuidIdGenerator::class, new Definition(UuidIdGenerator::class));
        $container->setAlias(IdGeneratorInterface::class, UuidIdGenerator::class);
        $container->setDefinition(Sampler::class, new Definition(Sampler::class));
        $container->setDefinition(DecisionRecordFactory::class, new Definition(DecisionRecordFactory::class, [$config['privacy']['ip_hash_secret'], new Reference(Sampler::class), $config['privacy']['store_ua_excerpt']]));
        $container->setDefinition(GuardRequest::class, (new Definition(GuardRequest::class, [
            new Reference(PolicySet::class),
            new Reference(AiGuardConfigProviderInterface::class),
            new Reference(CatalogSnapshotProviderInterface::class),
            new Reference(RequestClassifier::class),
            new Reference(PolicyEvaluator::class),
            new Reference(TenantResolverInterface::class),
            new Reference(TenantPolicyProviderInterface::class),
            new Reference(IdGeneratorInterface::class),
            new Reference(DecisionRecordFactory::class),
            new Reference(Sampler::class),
            $events,
            $clock,
        ]))->setArgument('$logger', $logger)->setArgument('$fallback', new Reference(AiGuardSettings::class))->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        if ($allowEntries) {
            $container->getDefinition(GuardRequest::class)
                ->setArgument('$allowEntries', new Reference(AllowSnapshotProviderInterface::class))
                ->setArgument('$prefixKeys', new Reference(AllowPrefixKey::class));
        }

        $container->setDefinition(Purger::class, (new Definition(Purger::class, [
            new Reference(DecisionStoreInterface::class),
            new Reference(CatalogStateStoreInterface::class),
            new Reference(AiGuardConfigProviderInterface::class),
            $clock,
            $config['retention']['catalog_states_per_source'],
            $allowEntries ? new Reference(AllowEntriesStoreInterface::class) : null,
            new Reference(AiGuardSettings::class),
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));

        if ($config['enabled']) {
            self::http($container, $logger);
        }
        ChallengeDefinitions::register($container, $config, $clock, $events, $logger);
        self::ui($container, $config['ui'], $config['security'], array_keys($config['zones']), $clock, $allowEntries);
        AppealDefinitions::register($container, $config, $clock, $events, $logger);
        foreach (self::COMMANDS as $command) {
            $definition = (new Definition($command))->setAutowired(true)->addTag('console.command', ['command' => self::commandName($command)]);
            if ($command === CatalogImportCommand::class) {
                $definition->setArgument('$maxBytes', $config['catalog']['outbound']['max_bytes']);
            }
            $container->setDefinition($command, $definition);
        }
        RdnsDefinitions::register($container, $config, $clock, $events, $logger);
    }

    /**
     * The settings from the configuration (container factory).
     */
    public static function settings(string $mode, float $sampleRate, float $eventSampleRate, int $decisionsDays, int $aggregatesDays, int $allowEntriesDays = 90, int $passTtl = 1800, bool $collectContact = false, int $appealAllowDays = 30, int $appealsDays = 90): AiGuardSettings
    {
        return new AiGuardSettings(Mode::from($mode), [], $sampleRate, $eventSampleRate, $decisionsDays, $aggregatesDays, $allowEntriesDays, $passTtl, $collectContact, $appealAllowDays, $appealsDays);
    }

    /**
     * The hosts of the catalog's ranges sources (default feed allowlist).
     *
     * @throws InvalidArgumentException when the catalog cannot be read
     *
     * @return list<string>
     */
    public static function catalogHosts(?string $file): array
    {
        try {
            $entries = PackageCatalogData::map(AiCrawlerCatalog::load($file))['entries'];
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('nowo_ai_guard.catalog.file: the catalog cannot be read.', 0, $exception);
        }
        $hosts = [];
        foreach ($entries as $entry) {
            foreach ($entry->rangeSources as $source) {
                $host = parse_url($source->url, PHP_URL_HOST);
                if (is_string($host)) {
                    $hosts[strtolower($host)] = true;
                }
            }
        }

        return array_keys($hosts);
    }

    /**
     * Catalog data, ranges store, snapshot, sync and status.
     *
     * @param CatalogConfig $catalog
     *
     * @throws InvalidArgumentException
     */
    private static function catalog(ContainerBuilder $container, array $catalog, int $keepStates, Reference $clock, Reference $events, Reference $logger): void
    {
        $container->setDefinition(PackageCatalogData::class, new Definition(PackageCatalogData::class, [$catalog['file'], array_values($catalog['formats'])]));
        $container->setAlias(CatalogDataInterface::class, PackageCatalogData::class);
        $reader = new Reference(RangesStoreInterface::class);
        if ($catalog['store'] === 'cache') {
            // 0.3 (Beacon spec 298): one copy of the ranges shared by every pod; each keeps its own compiled snapshot.
            // The writers (sync, import, rDNS, status) tell "nothing stored" from "lost" (ZPP-1); the snapshot provider
            // reads through its own instance that keeps the last good copy once it has seen a generation.
            $pool        = new Reference((string) $catalog['cache_pool']);
            $catalogData = new Reference(CatalogDataInterface::class);
            foreach ([CacheRangesStore::class => false, self::RANGES_READER => true] as $id => $keepLastGood) {
                $container->setDefinition($id, (new Definition(CacheRangesStore::class, [$pool, $catalog['cache_secret']]))
                    ->setArgument('$key', $catalog['cache_key'])
                    ->setArgument('$logger', $logger)
                    ->setArgument('$keepLastGood', $keepLastGood)
                    ->setArgument('$previousSecrets', array_values($catalog['cache_previous_secrets']))
                    ->setArgument('$maxBytes', $catalog['cache_max_bytes'])
                    ->setArgument('$data', $catalogData)
                    ->addTag('monolog.logger', ['channel' => 'ai_guard']));
            }
            $container->setAlias(RangesStoreInterface::class, CacheRangesStore::class);
            $reader = new Reference(self::RANGES_READER);
        } else {
            $container->setDefinition(JsonFileRangesStore::class, new Definition(JsonFileRangesStore::class, [$catalog['snapshot_path'], new Reference(CatalogDataInterface::class)]));
            $container->setAlias(RangesStoreInterface::class, JsonFileRangesStore::class);
        }
        $container->setDefinition(CompiledSnapshotProvider::class, (new Definition(CompiledSnapshotProvider::class, [
            new Reference(CatalogDataInterface::class),
            $reader,
            $clock,
            $catalog['refresh_seconds'],
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));
        $container->setAlias(CatalogSnapshotProviderInterface::class, CompiledSnapshotProvider::class)->setPublic(true);

        $outbound = $catalog['outbound'];
        if ($outbound['enabled']) {
            $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
            if (!is_array($bundles) || !in_array(NowoOutboundUrlGuardBundle::class, $bundles, true)) {
                throw new InvalidArgumentException('nowo_ai_guard.catalog.outbound: register Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle (vendor ranges are fetched through it), or set outbound.enabled: false.');
            }
            $hosts = $outbound['hosts'] !== [] ? array_values($outbound['hosts']) : self::catalogHosts($catalog['file']);
            $container->setDefinition(GuardedRangesFetcher::class, (new Definition(GuardedRangesFetcher::class, [
                new Reference(OutboundUrlGuardInterface::class),
                $hosts,
                $outbound['timeout'],
                $outbound['max_bytes'],
            ]))->setArgument('$client', new Reference('http_client', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)));
            $container->setAlias(RangesFetcherInterface::class, GuardedRangesFetcher::class);
        } else {
            $container->setDefinition(DisabledRangesFetcher::class, new Definition(DisabledRangesFetcher::class));
            $container->setAlias(RangesFetcherInterface::class, DisabledRangesFetcher::class);
        }
        $container->setDefinition(RangesParser::class, new Definition(RangesParser::class));
        $container->setDefinition(PlausibilityGate::class, new Definition(PlausibilityGate::class, [$outbound['max_change_ratio']]));
        $container->setDefinition(CatalogSync::class, (new Definition(CatalogSync::class, [
            new Reference(CatalogDataInterface::class),
            new Reference(RangesStoreInterface::class),
            new Reference(RangesFetcherInterface::class),
            new Reference(CatalogStateStoreInterface::class),
            new Reference(RangesParser::class),
            new Reference(PlausibilityGate::class),
            $events,
            $clock,
        ]))->setArgument('$logger', $logger)->setArgument('$outboundEnabled', $outbound['enabled'])->setArgument('$keepStates', $keepStates)
            ->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        $container->setDefinition(CatalogStatus::class, new Definition(CatalogStatus::class, [
            new Reference(CatalogDataInterface::class),
            new Reference(RangesStoreInterface::class),
            new Reference(CatalogStateStoreInterface::class),
            $clock,
            $catalog['max_age_days'] * 86400,
        ]));
    }

    /**
     * Decision and catalog-state stores, the write unit and the decision sink.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    private static function storage(ContainerBuilder $container, array $config, Reference $clock): void
    {
        /** @var array{decisions: array{store: string, transport: string}, doctrine: array{entity_manager: ?string, table_prefix: string}, write_unit: array{max_attempts: int}} $config */
        $p = self::P;
        if ($config['decisions']['store'] === 'none') {
            $container->setDefinition(NullDecisionStore::class, new Definition(NullDecisionStore::class));
            $container->setAlias(DecisionStoreInterface::class, NullDecisionStore::class);
            $container->setAlias(DecisionReferenceBackfillInterface::class, NullDecisionStore::class);
            $container->setDefinition(NullDecisionReader::class, new Definition(NullDecisionReader::class));
            $container->setAlias(DecisionReaderInterface::class, NullDecisionReader::class);
            $container->setDefinition(NullCatalogStateStore::class, new Definition(NullCatalogStateStore::class));
            $container->setAlias(CatalogStateStoreInterface::class, NullCatalogStateStore::class);
            $container->setDefinition(NullDecisionSink::class, new Definition(NullDecisionSink::class));
            $container->setAlias(DecisionSinkInterface::class, NullDecisionSink::class);

            return;
        }
        $doctrine = $config['doctrine'];
        $manager  = $doctrine['entity_manager'];
        $container->setAlias($p . 'entity_manager', is_string($manager) && $manager !== '' ? sprintf('doctrine.orm.%s_entity_manager', $manager) : 'doctrine.orm.entity_manager');
        $container->setDefinition($p . 'connection', (new Definition('Doctrine\DBAL\Connection'))->setFactory([new Reference($p . 'entity_manager'), 'getConnection']));
        $container->setDefinition(TableNames::class, new Definition(TableNames::class, [$doctrine['table_prefix']]));
        $container->setDefinition($p . 'write_unit', (new Definition(WriteUnit::class, [
            new Definition(ConnectionOnlyRegistry::class, [new Reference($p . 'connection')]),
            new Definition(WriteUnitPolicy::class, [$config['write_unit']['max_attempts']]),
            null,
            $clock,
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            null,
            new Reference('nowo_transaction_doctrine.commit_ledger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))->addTag('monolog.logger', ['channel' => 'ai_guard']));
        $container->setDefinition(DbalWriteRunner::class, new Definition(DbalWriteRunner::class, [
            new Reference($p . 'write_unit'),
            (new Definition(DoctrineTransactionRunner::class))->setFactory([DoctrineTransactionRunner::class, 'forConnection'])->setArguments([new Reference($p . 'connection'), 1, new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)]),
        ]));
        $container->setAlias(WriteRunnerInterface::class, DbalWriteRunner::class);
        $container->setDefinition(DbalDecisionStore::class, new Definition(DbalDecisionStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(WriteRunnerInterface::class)]))->setPublic(true);
        $container->setAlias(DecisionStoreInterface::class, DbalDecisionStore::class);
        $container->setAlias(DecisionReferenceBackfillInterface::class, DbalDecisionStore::class);
        $container->setDefinition(DbalDecisionReader::class, new Definition(DbalDecisionReader::class, [new Reference($p . 'connection'), new Reference(TableNames::class)]));
        $container->setAlias(DecisionReaderInterface::class, DbalDecisionReader::class);
        $container->setDefinition(DbalCatalogStateStore::class, new Definition(DbalCatalogStateStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(WriteRunnerInterface::class), new Reference(IdGeneratorInterface::class)]));
        $container->setAlias(CatalogStateStoreInterface::class, DbalCatalogStateStore::class);
        $container->setDefinition(SchemaMetadataListener::class, (new Definition(SchemaMetadataListener::class, [$doctrine['table_prefix']]))
            ->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']));

        if ($config['decisions']['transport'] === 'messenger') {
            $container->setDefinition(MessengerDecisionSink::class, new Definition(MessengerDecisionSink::class, [new Reference(MessageBusInterface::class)]));
            $container->setAlias(DecisionSinkInterface::class, MessengerDecisionSink::class);
            $container->setDefinition(RecordAiGuardDecisionHandler::class, (new Definition(RecordAiGuardDecisionHandler::class, [new Reference(DecisionStoreInterface::class)]))
                ->addTag('messenger.message_handler', ['handles' => RecordAiGuardDecision::class]));

            return;
        }
        $container->setDefinition(StoreDecisionSink::class, new Definition(StoreDecisionSink::class, [new Reference(DecisionStoreInterface::class)]));
        $container->setAlias(DecisionSinkInterface::class, StoreDecisionSink::class);
    }

    /**
     * The admin pages (`ui.enabled`): route loader, guard and checker (house access pattern), view builder,
     * controller. The route loader is always registered, so a host importing the routes with the pages off gets none.
     *
     * @param UiConfig $ui
     * @param SecurityConfig $security
     * @param list<string> $zones
     *
     * @throws InvalidArgumentException when a required bundle is missing
     */
    private static function ui(ContainerBuilder $container, array $ui, array $security, array $zones, Reference $clock, bool $allowEntries = false): void
    {
        $container->setParameter(self::P . 'ui.enabled', $ui['enabled']);
        $container->setDefinition(AiGuardRouteLoader::class, (new Definition(AiGuardRouteLoader::class, [$ui['enabled'] ? $ui['path_prefix'] : null, '%kernel.environment%', $allowEntries, '%' . ChallengeDefinitions::PATH_PARAMETER . '%']))->setArgument('$simulator', $ui['enabled'] && $ui['simulator'])->addTag('routing.loader'));
        if (!$ui['enabled']) {
            return;
        }
        $container->setParameter(self::P . 'ui.path_prefix', $ui['path_prefix']);
        $container->setParameter(self::P . 'security.allow_unauthenticated', $security['allow_unauthenticated']);
        $bundles  = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];
        $bundles  = is_array($bundles) ? $bundles : [];
        $required = ['NowoUiKitBundle (nowo-tech/ui-kit-bundle)' => NowoUiKitBundle::class, 'NowoFormKitBundle (nowo-tech/form-kit-bundle)' => NowoFormKitBundle::class, 'TwigBundle (symfony/twig-bundle)' => TwigBundle::class];
        if (!$security['allow_unauthenticated']) {
            $required['SecurityBundle (symfony/security-bundle)'] = SecurityBundle::class;
        }
        foreach ($required as $name => $class) {
            if (!in_array($class, $bundles, true)) {
                throw new InvalidArgumentException(sprintf('nowo_ai_guard.ui.enabled: register %s, or set ui.enabled: false.', $name));
            }
        }

        $container->setDefinition(ConfigurableAiGuardAccessChecker::class, new Definition(ConfigurableAiGuardAccessChecker::class, [$security['access_roles'], $security['manage_roles']]));
        $container->setDefinition(AllowAllAccessChecker::class, new Definition(AllowAllAccessChecker::class));
        $checker = $security['access_checker'] ?? ConfigurableAiGuardAccessChecker::class;
        $container->setAlias(AiGuardAccessCheckerInterface::class, $checker === ConfigurationTree::ALLOW_ALL ? AllowAllAccessChecker::class : $checker);
        $container->setDefinition(SecurityActorResolver::class, new Definition(SecurityActorResolver::class, [
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('security.role_hierarchy', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        $container->setAlias(ActorResolverInterface::class, SecurityActorResolver::class);
        $container->setDefinition(AiGuardGuard::class, new Definition(AiGuardGuard::class, [
            new Reference(AiGuardAccessCheckerInterface::class),
            new Reference(ActorResolverInterface::class),
            new Reference('event_dispatcher'),
            $security['allow_unauthenticated'],
        ]))->setPublic(true);
        $container->setDefinition(DecisionFilterType::class, (new Definition(DecisionFilterType::class))->addTag('form.type'));
        $container->setDefinition(OverviewReport::class, new Definition(OverviewReport::class, [new Reference(DecisionReaderInterface::class), $clock]));
        $container->setDefinition(AdminPages::class, (new Definition(AdminPages::class, [new Reference('router'), $ui['layout'], $allowEntries]))->setArgument('$simulator', $ui['simulator']));
        foreach ([AllowEntryType::class, AllowEntryFilterType::class, ConfirmChangeType::class] as $type) {
            $container->setDefinition($type, (new Definition($type))->addTag('form.type'));
        }
        $container->setDefinition(PolicyPages::class, new Definition(PolicyPages::class, [new Reference('router'), new Reference(AdminPages::class), new Reference('translator'), $ui['layout']]));
        $container->setDefinition(PolicyController::class, (new Definition(PolicyController::class, [
            new Reference(AiGuardGuard::class),
            new Reference(SettingsManager::class),
            new Reference(PolicySet::class),
            new Reference(PolicyPages::class),
            new Reference('twig'),
            new Reference('form.factory'),
            new Reference('translator'),
            new Reference(RemoteDialogResponder::class),
            new Reference('router'),
            $clock,
            $allowEntries ? new Reference(AllowlistManager::class) : null,
            $allowEntries ? new Reference(AllowEntriesStoreInterface::class) : null,
            $ui['per_page'],
        ]))->addTag('controller.service_arguments')->setPublic(true));
        if ($ui['simulator']) {
            $container->setDefinition(SimulatorType::class, (new Definition(SimulatorType::class))->addTag('form.type'));
            $container->setDefinition(SimulatorController::class, (new Definition(SimulatorController::class, [
                new Reference(AiGuardGuard::class),
                new Reference(GuardRequest::class),
                new Reference(PolicyPages::class),
                new Reference('twig'),
                new Reference('form.factory'),
                new Reference('translator'),
                new Reference('router'),
            ]))->addTag('controller.service_arguments')->setPublic(true));
        }
        $container->setDefinition(AdminController::class, (new Definition(AdminController::class, [
            new Reference(AiGuardGuard::class),
            new Reference(DecisionReaderInterface::class),
            new Reference(OverviewReport::class),
            new Reference(CatalogStatus::class),
            new Reference(AdminPages::class),
            new Reference('twig'),
            new Reference('form.factory'),
            new Reference('translator'),
            $zones,
            $ui['per_page'],
        ]))->addTag('controller.service_arguments')->setPublic(true));
    }

    /**
     * The edge listener, its facts factory and the blocked response.
     */
    private static function http(ContainerBuilder $container, Reference $logger): void
    {
        $container->setDefinition(RequestFactsFactory::class, (new Definition(RequestFactsFactory::class))
            ->setArgument('$correlation', new Reference(CorrelationIdProviderInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)));
        $container->setDefinition(BlockedResponseFactory::class, new Definition(BlockedResponseFactory::class, [
            new Reference('twig', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        $container->setDefinition(AiGuardListener::class, (new Definition(AiGuardListener::class, [
            new Reference(GuardRequest::class),
            new Reference(RequestFactsFactory::class),
            new Reference(BlockedResponseFactory::class),
            new Reference(DecisionSinkInterface::class),
        ]))
            ->setArgument('$logger', $logger)
            ->addTag('monolog.logger', ['channel' => 'ai_guard'])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => 16])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::TERMINATE, 'method' => 'onTerminate', 'priority' => 0]));
    }

    /**
     * The name of a command (from its `#[AsCommand]`).
     *
     * @param class-string $command
     */
    public static function commandName(string $command): string
    {
        return (new ReflectionClass($command))->getAttributes(AsCommand::class)[0]->newInstance()->name;
    }
}
