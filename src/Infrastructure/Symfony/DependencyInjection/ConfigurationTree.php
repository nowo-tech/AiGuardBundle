<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use BackedEnum;
use InvalidArgumentException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

use function array_map;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * The strict configuration tree of `nowo_ai_guard` (contract sections 10, 13, 15, 17; REQ-SF-006). Unknown keys fail
 * the build; actions planned for later versions (`challenge` 0.2, `throttle` / `flag` 0.4) are refused with a clear
 * message. Patterns are compiled when the services are registered ({@see PolicyFactory}).
 */
final class ConfigurationTree
{
    /** Actions refused in this version, with the version that adds them. */
    public const LATER_ACTIONS = ['challenge' => '0.2', 'throttle' => '0.4', 'flag' => '0.4'];

    /** `security.access_checker` value of the demo checker. */
    public const ALLOW_ALL = 'allow_all';

    /**
     * Runtime settings (nowo-tech/runtime-setting-contract): `runtime.<name>` => [declared key, default id].
     */
    public const RUNTIME = [
        'mode'               => ['mode', 'ai_guard.mode'],
        'zone_modes'         => ['zone_modes', 'ai_guard.zone_modes'],
        'sample_rate'        => ['decisions.sample_rate', 'ai_guard.decisions.sample_rate'],
        'event_sample_rate'  => ['decisions.event_sample_rate', 'ai_guard.decisions.event_sample_rate'],
        'decisions_days'     => ['retention.decisions_days', 'ai_guard.retention.decisions_days'],
        'aggregates_days'    => ['retention.aggregates_days', 'ai_guard.retention.aggregates_days'],
        'allow_entries_days' => ['retention.allow_entries_days', 'ai_guard.retention.allow_entries_days'],
    ];

    /** Release of the identity stage (`authenticated` conditions, `allow_evidence_block`). */
    public const IDENTITY_STAGE = '0.4';

    /**
     * Defines the tree under the root node.
     */
    public static function define(ArrayNodeDefinition $root): void
    {
        $children = $root->children();
        $children
            ->booleanNode('enabled')->info('Registers the request listener.')->defaultTrue()->end()
            ->enumNode('mode')->info('Global ceiling: off, observe (classify and log, never act) or enforce. Runtime setting.')->values(self::values(Mode::cases()))->defaultValue('observe')->end()
            ->arrayNode('exempt_paths')->info('PCRE bodies of paths never classified (assets, health probes).')->scalarPrototype()->end()->defaultValue([])->end();
        self::zones($children);
        self::allowlist($children);
        $children
            ->arrayNode('evidence_weights')->info('Weight per evidence code (-3..3), replacing the detector weight.')->useAttributeAsKey('code')->floatPrototype()->min(-3.0)->max(3.0)->end()->defaultValue([])->end()
            ->scalarNode('config_provider')->info('Service id of an AiGuardConfigProviderInterface (runtime settings; must cache).')->defaultNull()->end()
            ->scalarNode('tenant_resolver')->info('Service id of a TenantResolverInterface (default: no tenant).')->defaultNull()->end()
            ->scalarNode('tenant_policy_provider')->info('Service id of a TenantPolicyProviderInterface (default: instance policy).')->defaultNull()->end();
        self::catalog($children);
        self::storage($children);
        self::ui($children);
        $children
            ->arrayNode('audit')
                ->info('Audit trail of policy changes (0.2 S2).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('auditkit')->info('Write it to the audit bundle\'s action log when its recorder exists.')->defaultTrue()->end()
                    ->scalarNode('sink')->info('Service id of an AiGuardAuditSinkInterface instead.')->defaultNull()->end()
                    ->enumNode('log_level')->info('Level of the log sink (ai_guard channel).')->values([LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING])->defaultValue(LogLevel::NOTICE)->end()
                ->end()
            ->end();
        $children->end();
        $runtime = [];
        foreach (self::RUNTIME as $name => [, $key]) {
            $runtime[$name] = ['key' => $key, 'on_error' => 'fallback'];
        }
        RuntimeSettingsConfiguration::appendTo($root, $runtime);
        $root
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['security'] ?? null) && ($config['security']['access_checker'] ?? null) === self::ALLOW_ALL && ($config['security']['allow_unauthenticated'] ?? false) !== true)
                ->thenInvalid('nowo_ai_guard.security.access_checker: allow_all lets anybody in and is for demos only; it needs security.allow_unauthenticated: true.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['allowlist'] ?? null) && ($config['allowlist']['database'] ?? false) === true && is_array($config['decisions'] ?? null) && ($config['decisions']['store'] ?? null) === 'none')
                ->thenInvalid('nowo_ai_guard.allowlist.database: database allow entries need decisions.store: dbal (the bundle\'s tables).')
            ->end();
    }

    /**
     * `zones`.
     */
    private static function zones(NodeBuilder $children): void
    {
        $rule = $children
            ->arrayNode('zones')
                ->info('Zones in match order; a zone named "default" holds unmatched requests (mode off unless set).')
                ->useAttributeAsKey('id')
                ->defaultValue([])
                ->validate()
                    ->ifTrue(static function (mixed $zones): bool {
                        foreach (is_array($zones) ? $zones : [] as $id => $zone) {
                            if (preg_match('/^[a-z][a-z0-9_]{0,63}$/D', (string) $id) !== 1) {
                                return true;
                            }
                        }

                        return false;
                    })
                    ->thenInvalid('nowo_ai_guard.zones: zone ids are lowercase letters, digits and underscores (max 64).')
                ->end()
                ->arrayPrototype()
                    ->children()
                        ->arrayNode('match')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('paths')->info('PCRE bodies, for example ^/kb(/|$).')->scalarPrototype()->end()->defaultValue([])->end()
                                ->arrayNode('route_globs')->info('Route-name globs, for example dashboard_*.')->scalarPrototype()->end()->defaultValue([])->end()
                                ->arrayNode('hosts')->info('Host names or globs.')->scalarPrototype()->end()->defaultValue([])->end()
                            ->end()
                        ->end()
                        ->enumNode('mode')->values(self::values(Mode::cases()))->defaultValue('observe')->end()
                        ->enumNode('default_action')->values(Action::SUPPORTED)->defaultValue('allow')->end()
                        ->enumNode('response')->info('Blocked response: auto (JSON when preferred), html or json.')->values(['auto', 'html', 'json'])->defaultValue('auto')->end()
                        ->booleanNode('fail_closed')->info('Env-only. Block when classification fails (enforce only).')->defaultFalse()->end()
                        ->booleanNode('allow_evidence_block')
                            ->info('Refused until the identity stage (0.4): evidence alone never blocks at the edge.')
                            ->defaultFalse()
                            ->validate()
                                ->ifTrue(static fn (mixed $value): bool => $value === true)
                                ->then(static function (): never {
                                    throw new InvalidArgumentException(sprintf('allow_evidence_block is available from AiGuardBundle %s (identity stage): the edge stage cannot tell signed-in users apart, so evidence alone never blocks.', self::IDENTITY_STAGE));
                                })
                            ->end()
                        ->end()
                        ->arrayNode('tenant_overridable')
                            ->info('Actions a tenant override may choose.')
                            ->enumPrototype()->values(Action::SUPPORTED)->end()
                            ->defaultValue(Action::SUPPORTED)
                        ->end()
                        ->arrayNode('scoring')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->floatNode('prior')->defaultValue(0.05)->end()
                                ->floatNode('medium_at')->defaultValue(0.5)->end()
                                ->floatNode('high_at')->defaultValue(0.85)->end()
                            ->end()
                        ->end()
                        ->arrayNode('rules')
                            ->info('First match wins.')
                            ->arrayPrototype()
                                ->children();
        $when = $rule->arrayNode('when')->isRequired();
        self::condition($when->children());
        $when->end();
        $rule
                                    ->scalarNode('action')
                                        ->isRequired()
                                        ->validate()
                                            ->ifTrue(static fn (mixed $action): bool => is_string($action) && isset(self::LATER_ACTIONS[$action]))
                                            ->then(static function (string $action): never {
                                                throw new InvalidArgumentException(sprintf('The action "%s" is available from AiGuardBundle %s; use allow, log or block.', $action, self::LATER_ACTIONS[$action]));
                                            })
                                        ->end()
                                        ->validate()
                                            ->ifNotInArray(Action::SUPPORTED)
                                            ->thenInvalid('Unknown action %s; use allow, log or block.')
                                        ->end()
                                    ->end()
                                    ->booleanNode('dry_run')->info('Log what the rule would do.')->defaultFalse()->end()
                                ->end()
                            ->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * The `when` of a rule. Every criterion takes one value or a list.
     */
    private static function condition(NodeBuilder $when): void
    {
        $lists = [
            'class'          => self::values(VerdictClass::cases()),
            'purpose'        => self::values(Purpose::cases()),
            'band'           => self::values(Band::cases()),
            'operator'       => null,
            'operator_group' => null,
            'entry'          => null,
            'method'         => null,
            'tenant'         => null,
        ];
        foreach ($lists as $key => $allowed) {
            $node = $when->arrayNode($key)
                ->beforeNormalization()->ifString()->then(static fn (string $value): array => [$value])->end()
                ->scalarPrototype()->end();
            if ($allowed !== null) {
                $node->validate()
                    ->ifTrue(static fn (array $values): bool => !self::within($values, $allowed))
                    ->thenInvalid('Unknown value in %s; allowed: ' . implode(', ', $allowed) . '.')
                ->end();
            }
            $node->end();
        }
        $when
            ->booleanNode('verified')->defaultNull()->end()
            ->booleanNode('authenticated')
                ->info('Refused until the identity stage (0.4): the edge runs before the firewall and cannot see the principal.')
                ->defaultNull()
                ->validate()
                    ->ifTrue(static fn (mixed $value): bool => $value !== null)
                    ->then(static function (): never {
                        throw new InvalidArgumentException(sprintf('The rule condition "authenticated" is available from AiGuardBundle %s (identity stage): the edge stage runs before the firewall and cannot see the user.', self::IDENTITY_STAGE));
                    })
                ->end()
            ->end();
    }

    /**
     * `allowlist`.
     */
    private static function allowlist(NodeBuilder $children): void
    {
        $children
            ->arrayNode('allowlist')
                ->info('Checked before every rule; never covers a spoofed bot.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->arrayNode('operators')->info('Verified operators (catalog ids).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->arrayNode('operator_groups')->info('Verified operator groups: ai, search_engine, archive.')->scalarPrototype()->end()->defaultValue(['search_engine'])->end()
                    ->arrayNode('purposes')
                        ->info('Verified purposes.')
                        ->enumPrototype()->values(self::values(Purpose::cases()))->end()
                        ->defaultValue([])
                    ->end()
                    ->arrayNode('cidrs')->info('Networks always allowed (your monitoring).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->booleanNode('database')->info('0.2 S2: allow entries managed in the admin pages and the console, compiled into a snapshot file per node.')->defaultFalse()->end()
                    ->scalarNode('snapshot_path')->info('The compiled allow entries of this node.')->cannotBeEmpty()->defaultValue('%kernel.project_dir%/var/ai_guard/allowlist.json')->end()
                    ->integerNode('max_days')->info('Longest expiry of a database entry.')->min(1)->max(365)->defaultValue(90)->end()
                    ->scalarNode('prefix_key_secret')->info('Env-only. Stable key of prefix entries (at least 32 bytes; default kernel.secret).')->cannotBeEmpty()->defaultValue('%kernel.secret%')->end()
                ->end()
            ->end();
    }

    /**
     * `catalog`.
     */
    private static function catalog(NodeBuilder $children): void
    {
        $children
            ->arrayNode('catalog')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('file')->info('Catalog file of the ai-crawler-catalog format (default: the package data).')->defaultNull()->end()
                    ->scalarNode('snapshot_path')->info('Accepted vendor ranges (one file per node).')->defaultValue('%kernel.project_dir%/var/ai_guard/ranges.json')->end()
                    ->integerNode('max_age_days')->info('Ranges older than this cannot prove a spoof.')->min(1)->max(90)->defaultValue(14)->end()
                    ->integerNode('refresh_seconds')->info('How often a worker checks the ranges file stamp.')->min(1)->max(300)->defaultValue(5)->end()
                    ->arrayNode('outbound')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->booleanNode('enabled')->info('Env-only. False = air-gapped: catalog:import only.')->defaultTrue()->end()
                            ->arrayNode('hosts')->info('Env-only. Allowed hosts (default: the hosts of the catalog sources).')->scalarPrototype()->end()->defaultValue([])->end()
                            ->floatNode('timeout')->min(1.0)->max(60.0)->defaultValue(10.0)->end()
                            ->integerNode('max_bytes')->min(1024)->max(16_777_216)->defaultValue(1_048_576)->end()
                            ->floatNode('max_change_ratio')->info('Largest accepted change of a source size (0.5 = 50 %).')->min(0.05)->max(10.0)->defaultValue(0.5)->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * `decisions`, `retention`, `privacy`, `doctrine`, `write_unit`.
     */
    private static function storage(NodeBuilder $children): void
    {
        $children
            ->arrayNode('decisions')
                ->addDefaultsIfNotSet()
                ->children()
                    ->enumNode('store')->info('dbal or none (events and logs only).')->values(['dbal', 'none'])->defaultValue('dbal')->end()
                    ->enumNode('transport')->info('terminate (after the response) or messenger (RecordAiGuardDecision).')->values(['terminate', 'messenger'])->defaultValue('terminate')->end()
                    ->floatNode('sample_rate')->info('Share of allow decisions stored as rows. Runtime setting.')->min(0.0)->max(1.0)->defaultValue(0.0)->end()
                    ->floatNode('event_sample_rate')->info('Share of unknown verdicts dispatched as events. Runtime setting.')->min(0.0)->max(1.0)->defaultValue(0.01)->end()
                ->end()
            ->end()
            ->arrayNode('retention')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('decisions_days')->min(1)->max(365)->defaultValue(30)->end()
                    ->integerNode('aggregates_days')->min(1)->max(3650)->defaultValue(400)->end()
                    ->integerNode('catalog_states_per_source')->min(1)->max(1000)->defaultValue(50)->end()
                    ->integerNode('allow_entries_days')->info('Days expired or revoked allow entries are kept. Runtime setting.')->min(1)->max(365)->defaultValue(90)->end()
                ->end()
            ->end()
            ->arrayNode('privacy')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('ip_hash_secret')->info('Env-only secret keying the IP-prefix hash (default: kernel.secret).')->cannotBeEmpty()->defaultValue('%kernel.secret%')->end()
                    ->booleanNode('store_ua_excerpt')->info('Keep 256 bytes of the User-Agent for bot classes.')->defaultTrue()->end()
                ->end()
            ->end()
            ->arrayNode('doctrine')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('entity_manager')->defaultNull()->end()
                    ->scalarNode('table_prefix')
                        ->defaultValue('nowo_')
                        ->validate()->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match('/^[a-z0-9_]{0,32}$/D', $prefix) !== 1)->thenInvalid('Invalid table prefix %s.')->end()
                    ->end()
                    ->enumNode('mapping')->values(['xml', 'attribute'])->defaultValue('xml')->end()
                ->end()
            ->end()
            ->arrayNode('write_unit')
                ->addDefaultsIfNotSet()
                ->children()
                    ->integerNode('max_attempts')->min(1)->max(10)->defaultValue(3)->end()
                ->end()
            ->end();
    }

    /**
     * `ui` and `security` (admin pages, REQ-UI-002 house access pattern).
     */
    private static function ui(NodeBuilder $children): void
    {
        $roles = static fn (string $name, string $info): ArrayNodeDefinition => (new ArrayNodeDefinition($name))
            ->info($info)
            ->scalarPrototype()->cannotBeEmpty()->end()
            ->defaultValue(['ROLE_ADMIN']);
        $children
            ->arrayNode('ui')
                ->info('Admin pages (UiKit / FormKit); import the routes with type nowo_ai_guard.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->scalarNode('path_prefix')
                        ->defaultValue('/admin/ai-guard')
                        ->validate()->ifTrue(static fn (mixed $prefix): bool => !is_string($prefix) || preg_match('#^(/[A-Za-z0-9._~-]+)+$#D', $prefix) !== 1)->thenInvalid('nowo_ai_guard.ui.path_prefix: a path such as /admin/ai-guard (no trailing slash), got %s.')->end()
                    ->end()
                    ->scalarNode('layout')->info('Twig layout of the pages (null: nowo_ui_kit.layouts.admin).')->defaultNull()->end()
                    ->integerNode('per_page')->min(5)->max(200)->defaultValue(25)->end()
                ->end()
            ->end()
            ->arrayNode('security')
                ->info('Who may use the admin pages (REQ-UI-002).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->append($roles('access_roles', 'Roles that may view the pages.'))
                    ->append($roles('manage_roles', 'Roles that may change allow entries, zone modes and runtime settings.'))
                    ->scalarNode('access_checker')->info('Service id of an AiGuardAccessCheckerInterface, or allow_all (demos only).')->defaultNull()->end()
                    ->booleanNode('allow_unauthenticated')->info('Demos only: pages without a signed-in user (actor "anonymous", no roles).')->defaultFalse()->end()
                ->end()
            ->end();
    }

    /**
     * Whether every value of a list is allowed.
     *
     * @param array<mixed> $values
     * @param list<string> $allowed
     */
    private static function within(array $values, array $allowed): bool
    {
        foreach ($values as $value) {
            if (!in_array($value, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The string values of enum cases.
     *
     * @param list<BackedEnum> $cases
     *
     * @return list<string>
     */
    private static function values(array $cases): array
    {
        return array_map(static fn (BackedEnum $case): string => (string) $case->value, $cases);
    }
}
