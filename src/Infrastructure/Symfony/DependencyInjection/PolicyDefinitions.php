<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\Policy\PolicyAuditor;
use Nowo\AiGuardBundle\Application\Policy\SettingsManager;
use Nowo\AiGuardBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\AiGuardSettingValidator;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingSettingsWriter;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowEntriesStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Nowo\AiGuardBundle\Domain\Port\IdGeneratorInterface;
use Nowo\AiGuardBundle\Domain\Port\WriteRunnerInterface;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotWriter;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\CompiledAllowSnapshotProvider;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalAllowEntriesStore;
use Nowo\AiGuardBundle\Infrastructure\Dbal\TableNames;
use Nowo\AiGuardBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\AiGuardBundle\Infrastructure\Support\ReadOnlySettingsWriter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\AllowlistAddCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\AllowlistCompileCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\AllowlistListCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Command\AllowlistRevokeCommand;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\RuntimeSettingsPass;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

use function array_keys;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strlen;

/**
 * Registers the policy-at-runtime services (0.2 S2): runtime setting definitions and the settings writer, the audit
 * sinks, the settings manager and, with `allowlist.database`, the allow entry store, the per-node snapshot (writer,
 * reader) and the allowlist manager and commands.
 *
 * @phpstan-type RuntimeNode array{source: string, key: string, on_error: string, provider?: string|null}
 * @phpstan-type PolicyConfig array{
 *     mode: string,
 *     zones: array<string, mixed>,
 *     config_provider: ?string,
 *     allowlist: array{database: bool, snapshot_path: string, max_days: int, prefix_key_secret: string},
 *     catalog: array{refresh_seconds: int},
 *     decisions: array{store: string, sample_rate: float, event_sample_rate: float},
 *     retention: array{decisions_days: int, aggregates_days: int, allow_entries_days: int, appeals_days: int},
 *     audit: array{auditkit: bool, sink: ?string, log_level: string},
 *     challenge: array{pass_ttl: int},
 *     appeals: array{collect_contact: bool, allow_days: int},
 *     runtime: array<string, RuntimeNode>,
 * }
 */
final class PolicyDefinitions
{
    /** Validator kind and bounds per declared key. */
    private const VALIDATORS = [
        'mode'                         => [AiGuardSettingValidator::MODE, RuntimeSettingType::String, 1, 1],
        'zone_modes'                   => [AiGuardSettingValidator::ZONE_MODES, RuntimeSettingType::String, 1, 1],
        'decisions.sample_rate'        => [AiGuardSettingValidator::RATE, RuntimeSettingType::Float, 0, 1],
        'decisions.event_sample_rate'  => [AiGuardSettingValidator::RATE, RuntimeSettingType::Float, 0, 1],
        'retention.decisions_days'     => [AiGuardSettingValidator::DAYS, RuntimeSettingType::Int, 1, 365],
        'retention.aggregates_days'    => [AiGuardSettingValidator::DAYS, RuntimeSettingType::Int, 1, 3650],
        'retention.allow_entries_days' => [AiGuardSettingValidator::DAYS, RuntimeSettingType::Int, 1, 365],
        'challenge.pass_ttl'           => [AiGuardSettingValidator::SECONDS, RuntimeSettingType::Int, AiGuardSettings::MIN_PASS_TTL, AiGuardSettings::MAX_PASS_TTL],
        'appeals.collect_contact'      => [AiGuardSettingValidator::BOOL, RuntimeSettingType::Bool, 0, 1],
        'appeals.allow_days'           => [AiGuardSettingValidator::DAYS, RuntimeSettingType::Int, 1, 365],
        'retention.appeals_days'       => [AiGuardSettingValidator::DAYS, RuntimeSettingType::Int, 1, 365],
    ];

    /** Allowlist commands. */
    public const ALLOWLIST_COMMANDS = [AllowlistCompileCommand::class, AllowlistListCommand::class, AllowlistAddCommand::class, AllowlistRevokeCommand::class];

    /**
     * Registers the services.
     *
     * @param array<string, mixed> $config the processed configuration
     *
     * @throws InvalidArgumentException on a weak prefix key secret
     */
    public static function register(ContainerBuilder $container, array $config, Reference $clock, Reference $events, Reference $logger): void
    {
        /** @var PolicyConfig $config */
        $p     = ServiceDefinitions::P;
        $zones = array_keys($config['zones']);
        self::runtime($container, $config, $zones);
        self::audit($container, $config['audit'], $logger);

        $container->setDefinition(ReadOnlySettingsWriter::class, new Definition(ReadOnlySettingsWriter::class));
        $sources = [];
        foreach (ConfigurationTree::RUNTIME as $name => [$key]) {
            $sources[$key] = $config['runtime'][$name]['source'];
        }
        $container->setDefinition(SettingsManager::class, (new Definition(SettingsManager::class, [
            new Reference(AiGuardConfigProviderInterface::class),
            new Reference(AiGuardSettingsWriterInterface::class),
            new Reference(DecisionReaderInterface::class),
            new Reference(PolicyAuditor::class),
            $events,
            $clock,
            new Reference(AiGuardSettings::class),
            $sources,
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));

        $allowlist = $config['allowlist'];
        $container->setParameter($p . 'allowlist.database', $allowlist['database']);
        if (!$allowlist['database']) {
            return;
        }
        $secret = $allowlist['prefix_key_secret'];
        // a parameter or an env placeholder is checked when the key is first used (AllowPrefixKey)
        if (!str_contains($secret, '%') && !str_starts_with($secret, 'env_') && strlen($secret) < AllowPrefixKey::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException(sprintf('nowo_ai_guard.allowlist.prefix_key_secret: use at least %d bytes (a random value from the environment).', AllowPrefixKey::MIN_SECRET_BYTES));
        }
        $container->setDefinition(DbalAllowEntriesStore::class, new Definition(DbalAllowEntriesStore::class, [new Reference($p . 'connection'), new Reference(TableNames::class), new Reference(WriteRunnerInterface::class)]));
        $container->setAlias(AllowEntriesStoreInterface::class, DbalAllowEntriesStore::class)->setPublic(true);
        $container->setDefinition(AllowSnapshotFile::class, new Definition(AllowSnapshotFile::class, [$allowlist['snapshot_path']]));
        $container->setDefinition(AllowSnapshotWriter::class, new Definition(AllowSnapshotWriter::class, [new Reference(AllowEntriesStoreInterface::class), new Reference(AllowSnapshotFile::class), $clock]));
        $container->setAlias(AllowSnapshotWriterInterface::class, AllowSnapshotWriter::class)->setPublic(true);
        $container->setDefinition(CompiledAllowSnapshotProvider::class, (new Definition(CompiledAllowSnapshotProvider::class, [new Reference(AllowSnapshotFile::class), $clock, $config['catalog']['refresh_seconds']]))
            ->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));
        $container->setAlias(AllowSnapshotProviderInterface::class, CompiledAllowSnapshotProvider::class)->setPublic(true);
        $container->setDefinition(AllowPrefixKey::class, new Definition(AllowPrefixKey::class, [$secret]));
        $container->setDefinition(AllowlistManager::class, (new Definition(AllowlistManager::class, [
            new Reference(AllowEntriesStoreInterface::class),
            new Reference(AllowSnapshotWriterInterface::class),
            new Reference(AllowPrefixKey::class),
            new Reference(CatalogDataInterface::class),
            new Reference(IdGeneratorInterface::class),
            new Reference(PolicyAuditor::class),
            $events,
            $clock,
            $zones,
            $allowlist['max_days'],
        ]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard'])->setPublic(true));
        foreach (self::ALLOWLIST_COMMANDS as $command) {
            $container->setDefinition($command, (new Definition($command))->setAutowired(true)->addTag('console.command', ['command' => ServiceDefinitions::commandName($command)]));
        }
    }

    /**
     * One runtime setting definition per declared key, its validator, the runtime config provider and the settings
     * writer ({@see RuntimeSettingsPass} keeps or drops them by what the host registered).
     *
     * @param PolicyConfig $config
     * @param list<string> $zones
     */
    private static function runtime(ContainerBuilder $container, array $config, array $zones): void
    {
        $p          = ServiceDefinitions::P;
        $configured = [
            'mode'                         => $config['mode'],
            'zone_modes'                   => '{}',
            'decisions.sample_rate'        => $config['decisions']['sample_rate'],
            'decisions.event_sample_rate'  => $config['decisions']['event_sample_rate'],
            'retention.decisions_days'     => $config['retention']['decisions_days'],
            'retention.aggregates_days'    => $config['retention']['aggregates_days'],
            'retention.allow_entries_days' => $config['retention']['allow_entries_days'],
            'challenge.pass_ttl'           => $config['challenge']['pass_ttl'],
            'appeals.collect_contact'      => $config['appeals']['collect_contact'],
            'appeals.allow_days'           => $config['appeals']['allow_days'],
            'retention.appeals_days'       => $config['retention']['appeals_days'],
        ];
        $definitions = [];
        $database    = false;
        foreach (ConfigurationTree::RUNTIME as $name => [$key]) {
            $runtime                   = $config['runtime'][$name];
            $database                  = $database || $runtime['source'] !== 'env';
            [$kind, $type, $min, $max] = self::VALIDATORS[$key];
            $validator                 = $p . 'runtime_validator.' . $name;
            $container->setDefinition($validator, new Definition(AiGuardSettingValidator::class, [$kind, $zones, $min, $max]));
            $id = $p . 'runtime_setting.' . $name;
            if (str_starts_with($key, 'retention.')) {
                // a retention that cannot be used must reach the purge, which then deletes nothing for that key
                $runtime['on_error'] = 'fail_closed';
            }
            // the configured value is the default too, so `db` without a stored value uses it
            RuntimeSettingsConfiguration::registerDefinition($container, $id, $runtime, $type, $configured[$key], false, $validator, $configured[$key]);
            $definitions[$key] = new Reference($id);
        }
        $container->setParameter(RuntimeSettingsPass::PARAMETER, $database);
        $container->setParameter(RuntimeSettingsPass::HOST_PROVIDER, $config['config_provider'] !== null);
        $container->setDefinition(RuntimeSettingConfigProvider::class, new Definition(RuntimeSettingConfigProvider::class, [
            new Reference(RuntimeSettingsPass::RESOLVER, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $definitions,
            new Reference(AiGuardSettings::class),
        ]));
        $container->setDefinition(RuntimeSettingSettingsWriter::class, new Definition(RuntimeSettingSettingsWriter::class, [
            new Reference(RuntimeSettingsPass::UPDATER, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $definitions,
        ]));
    }

    /**
     * The audit sinks: the log sink (default), a host sink (`audit.sink`) or the audit bundle's action log
     * (`audit.auditkit`, when its recorder exists), behind {@see PolicyAuditor}.
     *
     * @param array{auditkit: bool, sink: ?string, log_level: string} $audit
     */
    private static function audit(ContainerBuilder $container, array $audit, Reference $logger): void
    {
        $container->setDefinition(PsrLogAuditSink::class, (new Definition(PsrLogAuditSink::class, [$logger, $audit['log_level']]))->addTag('monolog.logger', ['channel' => 'ai_guard']));
        $container->setAlias(AiGuardAuditSinkInterface::class, $audit['sink'] ?? PsrLogAuditSink::class);
        if ($audit['sink'] === null && $audit['auditkit']) {
            $container->setDefinition(AuditKitAuditSink::class, new Definition(AuditKitAuditSink::class, [new Reference('Nowo\\AuditKitBundle\\ActionLog\\ActionLogRecorderInterface', ContainerInterface::NULL_ON_INVALID_REFERENCE)]));
        }
        $container->setDefinition(PolicyAuditor::class, (new Definition(PolicyAuditor::class, [new Reference(AiGuardAuditSinkInterface::class)]))->setArgument('$logger', $logger)->addTag('monolog.logger', ['channel' => 'ai_guard']));
    }
}
