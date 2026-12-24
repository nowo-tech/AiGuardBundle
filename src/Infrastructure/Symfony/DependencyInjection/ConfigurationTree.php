<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use BackedEnum;
use InvalidArgumentException;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\RuntimeSettingContract\Bridge\Symfony\DependencyInjection\RuntimeSettingsConfiguration;
use Psr\Log\LogLevel;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;

use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function sprintf;

use const FILTER_VALIDATE_IP;

/**
 * The strict configuration tree of `nowo_ai_guard` (contract sections 10, 13, 15, 17; REQ-SF-006). Unknown keys fail
 * the build; actions planned for later versions (`throttle` / `flag` 0.4) are refused with a clear message. The
 * `challenge` action (0.2) needs the zone to opt in (`challenge.enabled`, Q-AG2-1) and a signing secret. Patterns are
 * compiled when the services are registered ({@see PolicyFactory}).
 */
final class ConfigurationTree
{
    /** Actions refused in this version, with the version that adds them. */
    public const LATER_ACTIONS = ['throttle' => '0.4', 'flag' => '0.4'];

    /** Default path of the challenge verify endpoint. */
    public const CHALLENGE_PATH = '/_ai-guard/challenge';

    /** Default path prefix of the public appeal form. */
    public const APPEAL_PATH = '/_ai-guard/appeal';

    /** `challenge.provider` value of the proof-of-work form bundle (AltchaTypeBundle). */
    public const ALTCHA = 'altcha';

    /** Key ids of the challenge signing keys. */
    private const KEY_ID = '/^[A-Za-z0-9_-]{1,32}$/D';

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
        'pass_ttl'           => ['challenge.pass_ttl', 'ai_guard.challenge.pass_ttl'],
        'collect_contact'    => ['appeals.collect_contact', 'ai_guard.appeals.collect_contact'],
        'allow_days'         => ['appeals.allow_days', 'ai_guard.appeals.allow_days'],
        'appeals_days'       => ['retention.appeals_days', 'ai_guard.retention.appeals_days'],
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
        self::challenge($children);
        self::appeals($children);
        self::rdns($children);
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
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['catalog'] ?? null) && ($config['catalog']['store'] ?? 'file') === 'cache' && !is_string($config['catalog']['cache_pool'] ?? null))
                ->thenInvalid('nowo_ai_guard.catalog.store: cache needs catalog.cache_pool, the service id of a shared PSR-6 cache pool.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['security'] ?? null) && ($config['security']['access_checker'] ?? null) === self::ALLOW_ALL && ($config['security']['allow_unauthenticated'] ?? false) !== true)
                ->thenInvalid('nowo_ai_guard.security.access_checker: allow_all lets anybody in and is for demos only; it needs security.allow_unauthenticated: true.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['allowlist'] ?? null) && ($config['allowlist']['database'] ?? false) === true && is_array($config['decisions'] ?? null) && ($config['decisions']['store'] ?? null) === 'none')
                ->thenInvalid('nowo_ai_guard.allowlist.database: database allow entries need decisions.store: dbal (the bundle\'s tables).')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && self::challengeZones($config) !== [] && (!is_array($config['challenge'] ?? null) || !is_string($config['challenge']['secret'] ?? null) || $config['challenge']['secret'] === ''))
                ->thenInvalid('nowo_ai_guard.challenge.secret: a zone enables challenge, so set challenge.secret (env-only, at least 32 random bytes) to sign the passes.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && is_array($config['rdns'] ?? null) && ($config['rdns']['enabled'] ?? false) === true && is_array($config['decisions'] ?? null) && ($config['decisions']['store'] ?? null) === 'none')
                ->thenInvalid('nowo_ai_guard.rdns.enabled: the reverse-DNS candidates live in the bundle\'s tables, so keep decisions.store: dbal.')
            ->end()
            ->validate()
                ->ifTrue(static fn (mixed $config): bool => is_array($config) && self::appealsEnabled($config) && (!is_array($config['allowlist'] ?? null) || ($config['allowlist']['database'] ?? false) !== true))
                ->thenInvalid('nowo_ai_guard.appeals.enabled: an approved appeal creates a database allow entry, so set allowlist.database: true (and keep decisions.store: dbal).')
            ->end();
    }

    /**
     * Whether the appeals are on.
     *
     * @param array<mixed> $config the processed configuration
     */
    public static function appealsEnabled(array $config): bool
    {
        return is_array($config['appeals'] ?? null) && ($config['appeals']['enabled'] ?? false) === true;
    }

    /**
     * The ids of the zones that opted in to challenges.
     *
     * @param array<mixed> $config the processed configuration
     *
     * @return list<string>
     */
    public static function challengeZones(array $config): array
    {
        $zones = [];
        foreach (is_array($config['zones'] ?? null) ? $config['zones'] : [] as $id => $zone) {
            if (is_array($zone) && is_array($zone['challenge'] ?? null) && ($zone['challenge']['enabled'] ?? false) === true) {
                $zones[] = (string) $id;
            }
        }

        return $zones;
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
                    ->validate()
                        ->ifTrue(static fn (mixed $zone): bool => is_array($zone) && self::usesChallenge($zone) && (!is_array($zone['challenge'] ?? null) || ($zone['challenge']['enabled'] ?? false) !== true))
                        ->thenInvalid('nowo_ai_guard.zones: the challenge action (in default_action, rules, tenant_overridable or evidence_action) needs challenge.enabled: true on the zone (opt-in per zone).')
                    ->end()
                    ->validate()
                        ->ifTrue(static fn (mixed $zone): bool => is_array($zone) && self::challengesVerified($zone))
                        ->thenInvalid('nowo_ai_guard.zones: verified bots and agents are never challenged; use allow, log or block in a rule that matches verified classes.')
                    ->end()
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
                            ->info('Actions a tenant override may choose (challenge only with challenge.enabled).')
                            ->enumPrototype()->values(Action::SUPPORTED)->end()
                            ->defaultValue(Action::BASIC)
                        ->end()
                        ->arrayNode('challenge')
                            ->info('0.2: the proof-of-work interstitial for the challenge action (opt-in per zone, Q-AG2-1).')
                            ->canBeEnabled()
                            ->children()
                                ->enumNode('fallback')->info('What a request that cannot show the interstitial gets (not a GET / HEAD preferring HTML).')->values(['log', 'block'])->defaultValue('log')->end()
                                ->enumNode('status')->info('Status of the interstitial: 403 (policy, Q-AG2-12) or 429.')->values(ZoneChallenge::STATUSES)->defaultValue(403)->end()
                            ->end()
                        ->end()
                        ->enumNode('evidence_action')
                            ->info('What an evidence-only verdict a rule would block becomes: log, or challenge (null: challenge when challenge.enabled, else log).')
                            ->values(['log', 'challenge'])
                            ->defaultNull()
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
                                                throw new InvalidArgumentException(sprintf('The action "%s" is available from AiGuardBundle %s; use allow, log, challenge or block.', $action, self::LATER_ACTIONS[$action]));
                                            })
                                        ->end()
                                        ->validate()
                                            ->ifNotInArray(Action::SUPPORTED)
                                            ->thenInvalid('Unknown action %s; use allow, log, challenge or block.')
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
                    ->enumNode('store')->info('0.3: where the accepted ranges live: file (snapshot_path, one file per node) or cache (one copy shared by every pod in the PSR-6 pool cache_pool, e.g. Redis).')->values(['file', 'cache'])->defaultValue('file')->end()
                    ->scalarNode('snapshot_path')->info('Accepted vendor ranges (one file per node; store: file).')->defaultValue('%kernel.project_dir%/var/ai_guard/ranges.json')->end()
                    ->scalarNode('cache_pool')->info('0.3, store: cache: service id of a shared PSR-6 cache pool (Redis without eviction, PDO; not Memcached, which evicts by LRU, nor a filesystem or APCu pool). Use a pool without a default lifetime.')->defaultNull()->end()
                    ->scalarNode('cache_key')->info('0.3, store: cache: key of the ranges item (the generation marker is <key>.generation).')->defaultValue(CacheRangesStore::DEFAULT_KEY)
                        ->validate()
                            ->ifTrue(static fn (mixed $key): bool => !is_string($key) || preg_match(CacheRangesStore::KEY_PATTERN, $key) !== 1)
                            ->thenInvalid('nowo_ai_guard.catalog.cache_key: 1 to 53 letters, digits, "_" or "." (the marker key <key>.generation stays within 64), got %s.')
                        ->end()
                    ->end()
                    ->scalarNode('cache_secret')->info('0.3, store: cache. Env-only. Key of the HMAC that signs the shared value (at least 16 bytes; default kernel.secret). Rotation: see cache_previous_secrets.')->cannotBeEmpty()->defaultValue('%kernel.secret%')->end()
                    ->arrayNode('cache_previous_secrets')->info('0.3, store: cache. Env-only. Older keys (at least 16 bytes each) still accepted on read while a rotation is rolled out (never used to sign).')->scalarPrototype()->end()->defaultValue([])->end()
                    ->integerNode('cache_max_bytes')->info('0.3, store: cache: largest shared value accepted (checked before decoding); a larger one is refused and each pod keeps its last good copy.')->min(65_536)->max(67_108_864)->defaultValue(CacheRangesStore::DEFAULT_MAX_BYTES)->end()
                    ->integerNode('max_age_days')->info('Ranges older than this cannot prove a spoof.')->min(1)->max(90)->defaultValue(14)->end()
                    ->integerNode('refresh_seconds')->info('How often a worker checks the ranges stamp (the file stat, or the shared generation marker with store: cache).')->min(1)->max(300)->defaultValue(5)->end()
                    ->arrayNode('formats')
                        ->info('0.2.1: range formats fetched and read (prefixes_json always is; add sail_toml or cidr_text to read those sources).')
                        ->enumPrototype()->values(RangeSource::READABLE)->end()
                        ->defaultValue([RangeSource::PREFIXES_JSON])
                    ->end()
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
                    ->integerNode('appeals_days')->info('Days appeals are kept (open ones are closed as expired after it). Runtime setting.')->min(1)->max(365)->defaultValue(90)->end()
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
                    ->booleanNode('simulator')->info('0.2.1: the simulator page (what a User-Agent, address and path would get; needs security.manage_roles, stores nothing).')->defaultFalse()->end()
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
     * `challenge` (0.2 S3): provider, signing keys, pass lifetime, verify endpoint and its rate limit.
     */
    private static function challenge(NodeBuilder $children): void
    {
        $children
            ->arrayNode('challenge')
                ->info('0.2: the challenge action. Zones opt in with zones.<id>.challenge.enabled.')
                ->addDefaultsIfNotSet()
                ->children()
                    ->scalarNode('provider')->info('altcha (the proof-of-work form bundle, AltchaTypeBundle) or the service id of a ChallengeProviderInterface.')->cannotBeEmpty()->defaultValue(self::ALTCHA)->end()
                    ->scalarNode('altcha_profile')->info('Profile of the proof-of-work form bundle (declared by this bundle when the host has none).')->cannotBeEmpty()->defaultValue('ai_guard')->end()
                    ->integerNode('pass_ttl')->info('Lifetime of a pass in seconds. Runtime setting.')->min(60)->max(86400)->defaultValue(1800)->end()
                    ->scalarNode('secret')->info('Env-only. Signs the passes (at least 32 bytes); required when a zone enables challenge.')->defaultNull()->end()
                    ->scalarNode('key_id')
                        ->info('Id of the current signing key (written in every pass).')
                        ->defaultValue('k1')
                        ->validate()->ifTrue(static fn (mixed $id): bool => !is_string($id) || preg_match(self::KEY_ID, $id) !== 1)->thenInvalid('nowo_ai_guard.challenge.key_id: letters, digits, "_" or "-" (max 32), got %s.')->end()
                    ->end()
                    ->arrayNode('previous')
                        ->info('Env-only. Key id => secret of previous keys: their passes stay valid (never issued) during a rotation.')
                        ->useAttributeAsKey('key_id')
                        ->normalizeKeys(false)
                        ->scalarPrototype()->cannotBeEmpty()->end()
                        ->defaultValue([])
                        ->validate()
                            ->ifTrue(static function (array $keys): bool {
                                foreach (array_keys($keys) as $id) {
                                    if (preg_match(self::KEY_ID, (string) $id) !== 1) {
                                        return true;
                                    }
                                }

                                return false;
                            })
                            ->thenInvalid('nowo_ai_guard.challenge.previous: key ids are letters, digits, "_" or "-" (max 32).')
                        ->end()
                    ->end()
                    ->scalarNode('path')
                        ->info('Path of the verify endpoint (POST; exempt from classification).')
                        ->defaultValue(self::CHALLENGE_PATH)
                        ->validate()->ifTrue(static fn (mixed $path): bool => !is_string($path) || preg_match('#^(/[A-Za-z0-9._~-]+)+$#D', $path) !== 1)->thenInvalid('nowo_ai_guard.challenge.path: a path such as /_ai-guard/challenge, got %s.')->end()
                    ->end()
                    ->arrayNode('rate_limit')
                        ->info('Verify attempts per minute, per client network (/24 or /48) and for the whole site, counted in a cache pool.')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode('per_minute')->info('Per client network (/24 or /48).')->min(1)->max(1000)->defaultValue(30)->end()
                            ->integerNode('global_per_minute')->info('For the whole site (counted first: a ceiling against network rotation).')->min(1)->max(1_000_000)->defaultValue(600)->end()
                            ->scalarNode('cache_pool')->info('PSR-6 pool of the counters: shared by every node in production, and one that drops expired items (Redis, APCu), not a filesystem pool.')->cannotBeEmpty()->defaultValue('cache.app')->end()
                        ->end()
                    ->end()
                ->end()
                ->validate()
                    ->ifTrue(static fn (mixed $challenge): bool => is_array($challenge) && is_array($challenge['previous'] ?? null) && is_string($challenge['key_id'] ?? null) && array_key_exists($challenge['key_id'], $challenge['previous']))
                    ->thenInvalid('nowo_ai_guard.challenge.previous: the current key_id cannot also be a previous key.')
                ->end()
            ->end();
    }

    /**
     * `appeals` (0.2 S4): the public appeal form of the 403 and challenge pages and its abuse limits.
     */
    private static function appeals(NodeBuilder $children): void
    {
        $children
            ->arrayNode('appeals')
                ->info('0.2: appeals. The 403 and challenge pages link to a form; admins review the appeals (needs allowlist.database).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->scalarNode('path')
                        ->info('Path prefix of the public form ({path}/{reference}; exempt from classification).')
                        ->defaultValue(self::APPEAL_PATH)
                        ->validate()->ifTrue(static fn (mixed $path): bool => !is_string($path) || preg_match('#^(/[A-Za-z0-9._~-]+)+$#D', $path) !== 1)->thenInvalid('nowo_ai_guard.appeals.path: a path such as /_ai-guard/appeal, got %s.')->end()
                    ->end()
                    ->booleanNode('collect_contact')->info('Ask for an optional contact e-mail (Q-AG2-6: off, the reference is enough). Runtime setting.')->defaultFalse()->end()
                    ->integerNode('allow_days')->info('Expiry in days of the allow entry an approval creates (also capped by allowlist.max_days). Runtime setting.')->min(1)->max(365)->defaultValue(30)->end()
                    ->integerNode('message_max')->info('Longest message, in characters.')->min(100)->max(1000)->defaultValue(1000)->end()
                    ->integerNode('max_open')->info('New appeals are refused (with a static message) while this many are open.')->min(1)->max(1_000_000)->defaultValue(1000)->end()
                    ->arrayNode('rate_limit')
                        ->info('Submissions per hour, counted in a cache pool under keyed hashes (no address).')
                        ->addDefaultsIfNotSet()
                        ->children()
                            ->integerNode('per_prefix')->info('Per client network (/24 or /48).')->min(1)->max(1000)->defaultValue(3)->end()
                            ->integerNode('per_reference')->info('Per decision reference.')->min(1)->max(1000)->defaultValue(3)->end()
                            ->integerNode('global')->info('For the whole site.')->min(1)->max(100_000)->defaultValue(100)->end()
                            ->integerNode('status_per_prefix')->info('Status page views per client network.')->min(1)->max(10_000)->defaultValue(60)->end()
                            ->scalarNode('cache_pool')->info('PSR-6 pool of the counters: shared by every node in production, and one that drops expired items (Redis, APCu), not a filesystem pool.')->cannotBeEmpty()->defaultValue('cache.app')->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * `rdns` (0.2.1): reverse-DNS verification of catalog entries with DNS suffixes and no range feed, in the sync and
     * the verify command only.
     */
    private static function rdns(NodeBuilder $children): void
    {
        $children
            ->arrayNode('rdns')
                ->info('0.2.1: verify claims of entries with DNS suffixes and no range feed by FCrDNS, in the sync and nowo:ai-guard:rdns:verify only (never on the request path).')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')->defaultFalse()->end()
                    ->integerNode('max_candidates')->info('Most candidate addresses kept (the oldest are dropped).')->min(1)->max(100_000)->defaultValue(5000)->end()
                    ->integerNode('max_candidates_per_network')->info('Most candidates of one entry from one IPv4 /24 or IPv6 /64 (one network cannot evict the others).')->min(1)->max(100)->defaultValue(4)->end()
                    ->integerNode('candidate_ttl')->info('Seconds a raw candidate address is kept (at most 24 h).')->min(60)->max(86_400)->defaultValue(86_400)->end()
                    ->integerNode('positive_ttl')->info('Seconds a verified address counts.')->min(3600)->max(2_592_000)->defaultValue(604_800)->end()
                    ->integerNode('negative_ttl')->info('Seconds a failed address (kept as a keyed hash) is not looked up again.')->min(60)->max(86_400)->defaultValue(3600)->end()
                    ->floatNode('lookup_timeout')->info('Seconds one DNS lookup may take.')->min(0.1)->max(5.0)->defaultValue(1.0)->end()
                    ->integerNode('max_lookups')->info('DNS queries per run (a PTR is one, a forward check two: A and AAAA; at least one full check).')->min(3)->max(10_000)->defaultValue(500)->end()
                    ->integerNode('run_budget')->info('Seconds one run may take.')->min(1)->max(600)->defaultValue(60)->end()
                    ->integerNode('max_verified_per_entry')->info('Most verified addresses per entry (the newest are kept).')->min(1)->max(10_000)->defaultValue(1000)->end()
                    ->scalarNode('resolver')->info('Service id of a ReverseDnsResolverInterface (default: the built-in UDP / TCP client).')->defaultNull()->end()
                    ->arrayNode('nameservers')
                        ->info('Env-only. IP addresses of the resolvers asked (at most 3; empty: the nameserver lines of /etc/resolv.conf).')
                        ->scalarPrototype()
                            ->validate()->ifTrue(static fn (mixed $ip): bool => !is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false)->thenInvalid('nowo_ai_guard.rdns.nameservers: an IP address, got %s.')->end()
                        ->end()
                        ->defaultValue([])
                        ->validate()->ifTrue(static fn (array $servers): bool => count($servers) > 3)->thenInvalid('nowo_ai_guard.rdns.nameservers: at most 3 resolvers.')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Whether a zone configuration uses the challenge action anywhere.
     *
     * @param array<mixed> $zone
     */
    private static function usesChallenge(array $zone): bool
    {
        $challenge = Action::Challenge->value;
        if (($zone['default_action'] ?? null) === $challenge || ($zone['evidence_action'] ?? null) === $challenge || in_array($challenge, is_array($zone['tenant_overridable'] ?? null) ? $zone['tenant_overridable'] : [], true)) {
            return true;
        }
        foreach (is_array($zone['rules'] ?? null) ? $zone['rules'] : [] as $rule) {
            if (is_array($rule) && ($rule['action'] ?? null) === $challenge) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a challenge rule of a zone matches only verified classes (`verified: true`, or a class list of verified
     * classes).
     *
     * @param array<mixed> $zone
     */
    private static function challengesVerified(array $zone): bool
    {
        $verified = [VerdictClass::VerifiedBot->value, VerdictClass::VerifiedAgent->value];
        foreach (is_array($zone['rules'] ?? null) ? $zone['rules'] : [] as $rule) {
            if (!is_array($rule) || ($rule['action'] ?? null) !== Action::Challenge->value || !is_array($rule['when'] ?? null)) {
                continue;
            }
            $classes = is_array($rule['when']['class'] ?? null) ? $rule['when']['class'] : [];
            if (($rule['when']['verified'] ?? null) === true || ($classes !== [] && self::within($classes, $verified))) {
                return true;
            }
        }

        return false;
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
