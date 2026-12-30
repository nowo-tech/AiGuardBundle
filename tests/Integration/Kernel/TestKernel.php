<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Kernel;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecisionHandler;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Routing\AiGuardRouteLoader;
use Nowo\AiGuardBundle\NowoAiGuardBundle;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ExtraFieldExtension;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\FixedChallengeProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\HeadlessDetector;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\HostTenants;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\KbController;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\PlainController;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ThrowingConfigProvider;
use Nowo\AiGuardBundle\Tests\Support\FakeResolver;
use Nowo\AiGuardBundle\Tests\Support\RecordingActionLog;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use Nowo\AltchaTypeBundle\NowoAltchaTypeBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\OutboundUrlGuardBundle\NowoOutboundUrlGuardBundle;
use Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use Nowo\UiKitBundle\NowoUiKitBundle;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function array_replace_recursive;
use function dirname;
use function md5;
use function serialize;
use function sys_get_temp_dir;

/**
 * Kernel of the integration tests: FrameworkBundle, DoctrineBundle (SQLite or `NOWO_TEST_DATABASE_URL`),
 * OutboundUrlGuard, the bundle, and on request TwigBundle (`twig`), an in-memory Messenger transport (`messenger`),
 * the multi-tenant host ports (`tenants`), a host detector (`detector`), database allow entries (`allowlist`), runtime
 * settings over an in-memory store (`runtime`), an action log recorder (`auditkit`), challenges (`challenge`: the
 * proof-of-work form bundle with a cheap `ai_guard` profile, zone `kb` and zone `other` opted in), appeals (`appeals`:
 * the proof-of-work form bundle and database allow entries), the admin pages (`ui`: Twig, UiKit, FormKit,
 * forms, CSRF and, unless `no_security`, SecurityBundle with HTTP basic users `admin` / `viewer`, password `pw`), a
 * host field in the public forms (`extra_form_field`), a host definition that also tags the decision handler
 * (`tagged_handler`), a second service of its class under another id (`second_handler`) and a second message bus (`two_buses`).
 * Clock: MockClock at 2026-12-17 10:00 UTC.
 *
 * Host kinds (REQ-ARCH-001): `standard` = attribute mapping on the default entity manager; `ddd` = XML mapping on a
 * second entity manager `guard` over its own connection.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /** HMAC key of the proof-of-work challenges (`challenge` feature). */
    public const ALTCHA_HMAC = 'test-altcha-hmac-signature-of-the-kernel';

    /** Signing secret of the challenge passes (`challenge` feature). */
    public const PASS_SECRET = 'test-pass-secret-of-at-least-32-bytes!!';

    /**
     * @param array<string, mixed> $bundleConfig `nowo_ai_guard` configuration merged over the test defaults
     * @param array<string, bool> $features
     * @param 'ddd'|'standard' $host
     */
    public function __construct(private readonly array $bundleConfig = [], private readonly array $features = [], private readonly string $host = 'standard')
    {
        parent::__construct('test', !($features['no_debug'] ?? false));
    }

    /**
     * Directory of the ranges file of a configuration.
     */
    public static function rangesPath(string $id): string
    {
        return sys_get_temp_dir() . '/nowo-ai-guard-kernel/' . $id . '/var/ranges.json';
    }

    /**
     * Directory of the shared ranges pool of the `shared_ranges` feature.
     */
    public static function sharedPoolDirectory(): string
    {
        return sys_get_temp_dir() . '/nowo-ai-guard-kernel/shared-pool';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if (!$this->feature('no_doctrine')) {
            yield new DoctrineBundle();
        }
        if (!$this->feature('no_outbound_bundle')) {
            yield new NowoOutboundUrlGuardBundle();
        }
        if (($this->feature('twig') || $this->forms()) && !$this->feature('no_twig')) {
            yield new TwigBundle();
        }
        if ($this->pow()) {
            yield new NowoAltchaTypeBundle();
        }
        if ($this->feature('ui')) {
            if (!$this->feature('no_security')) {
                yield new SecurityBundle();
            }
            if (!$this->feature('no_ui_kit')) {
                yield new NowoUiKitBundle();
            }
            yield new NowoFormKitBundle();
        }
        if ($this->feature('runtime')) {
            yield new NowoRuntimeSettingBundle();
        }
        yield new NowoAiGuardBundle();
    }

    public function getProjectDir(): string
    {
        return $this->feature('override_template') ? dirname(__DIR__, 2) . '/Fixtures/project' : dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-ai-guard-kernel/' . $this->id() . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-ai-guard-kernel/' . $this->id() . '/log';
    }

    /**
     * The allowlist snapshot file of this kernel.
     */
    public function allowlist(): string
    {
        return sys_get_temp_dir() . '/nowo-ai-guard-kernel/' . $this->id() . '/var/allowlist.json';
    }

    /**
     * The ranges file of this kernel.
     */
    public function ranges(): string
    {
        return self::rangesPath($this->id());
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('kb_show', '/kb/{page}')->controller([KbController::class, 'show']);
        $routes->add('api_raw', '/api/raw')->controller([KbController::class, 'raw']);
        $routes->add('app_home', '/app/home')->controller([PlainController::class, 'page']);
        $routes->add('health', '/health')->controller([PlainController::class, 'page']);
        $routes->add('other', '/other')->controller([PlainController::class, 'page']);
        $routes->add('profiler', '/_profiler/x')->controller([PlainController::class, 'page']);
        $routes->import('.', AiGuardRouteLoader::TYPE);
        if ($this->pow()) {
            $routes->import('@NowoAltchaTypeBundle/Controller/', 'attribute');
        }
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->register('test.mock_clock', MockClock::class)->setArguments(['2026-12-17 10:00:00', 'UTC'])->setPublic(true);
        $container->register('logger', RecordingLogger::class)->setPublic(true);
        $container->register(KbController::class, KbController::class)->addTag('controller.service_arguments')->setPublic(true);
        $container->register(PlainController::class, PlainController::class)->addTag('controller.service_arguments')->setPublic(true);
        $container->register(HostTenants::class, HostTenants::class);
        $container->register('test.throwing_config', ThrowingConfigProvider::class);
        $container->register('test.challenge_provider', FixedChallengeProvider::class);
        $container->setParameter('test.weak_secret', 'short');
        $container->register('test.resolver', FakeResolver::class)
            ->setArguments([['192.0.2.77' => ['crawl-7.crawl.finder.example'], '192.0.2.78' => ['spoof.example.test']], ['crawl-7.crawl.finder.example' => ['192.0.2.77']]])
            ->setPublic(true);
        if ($this->feature('runtime')) {
            $container->register('test.runtime_store', InMemoryRuntimeSettingStore::class)->setArguments([new Reference('test.mock_clock')])->setPublic(true);
        }
        if ($this->feature('auditkit')) {
            $container->register('Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface', RecordingActionLog::class)->setPublic(true);
        }
        if ($this->feature('detector')) {
            $container->register(HeadlessDetector::class, HeadlessDetector::class)->setAutoconfigured(true);
        }
        if ($this->feature('extra_form_field')) {
            $container->register(ExtraFieldExtension::class, ExtraFieldExtension::class)->setAutoconfigured(true);
        }
        if ($this->feature('tagged_handler')) {
            $container->register(RecordAiGuardDecisionHandler::class, RecordAiGuardDecisionHandler::class)->setAutowired(true)->setAutoconfigured(true)->addTag('messenger.message_handler', ['handles' => RecordAiGuardDecision::class]);
        }
        if ($this->feature('second_handler')) {
            $container->register('test.second_handler', RecordAiGuardDecisionHandler::class)->setAutowired(true)->setAutoconfigured(true);
        }
        if ($this->feature('shared_ranges')) {
            // 0.3: the shared "Redis" of several pods: one directory, a separate adapter instance per kernel.
            $container->register('test.shared_ranges_pool', FilesystemAdapter::class)->setArguments(['ranges', 0, self::sharedPoolDirectory()])->setPublic(true);
        }
        foreach (['fake_fetcher', 'broken_states'] as $feature) {
            if ($this->feature($feature)) {
                $container->setParameter('test.' . $feature, true);
            }
        }
        if ($this->forms() && !$this->feature('no_twig')) {
            // symfony/form is a dev requirement here and twig-bundle a runtime one of a dependency, so TwigBundle's
            // willBeAvailable() skips its form services; a host requires symfony/form itself and gets them.
            $twig = dirname((string) (new ReflectionClass(TwigBundle::class))->getFileName()) . '/Resources/config';
            (new PhpFileLoader($container, new FileLocator($twig)))->load('form.php');
        }
        $container->addCompilerPass(new TestOverridesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'ai-guard-test',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'translator'            => ['fallbacks' => ['en']],
            'router'                => ['utf8' => true],
            'form'                  => $this->forms(),
            'property_access'       => $this->forms(),
            'validation'            => $this->forms(),
            'assets'                => $this->forms() && !$this->feature('no_assets'),
            'csrf_protection'       => $this->feature('ui') && !$this->feature('no_csrf'),
            'session'               => $this->feature('ui') ? ['storage_factory_id' => 'session.storage.factory.mock_file'] : false,
            'messenger'             => $this->feature('messenger') ? ['transports' => ['async' => 'in-memory://'], 'routing' => [RecordAiGuardDecision::class => 'async']] + ($this->feature('two_buses') ? ['default_bus' => 'command.bus', 'buses' => ['command.bus' => [], 'event.bus' => []]] : []) : false,
        ]);
        $url = TestDatabase::url();
        $orm = ['entity_managers' => ['default' => ['connection' => 'default']]];
        if ($this->feature('named_default')) {
            $orm['default_entity_manager'] = 'default';
        }
        if (!$this->feature('no_doctrine')) {
            $container->extension('doctrine', $this->host === 'ddd'
                ? [
                    'dbal' => ['default_connection' => 'default', 'connections' => ['default' => ['url' => $url], 'guard' => ['url' => $url]]],
                    'orm'  => ['default_entity_manager' => 'default', 'entity_managers' => ['default' => ['connection' => 'default'], 'guard' => ['connection' => 'guard']]],
                ]
                : ['dbal' => ['url' => $url], 'orm' => $orm]);
        }
        if (($this->feature('twig') || $this->forms()) && !$this->feature('no_twig')) {
            $container->extension('twig', ['strict_variables' => true]);
        }
        if ($this->pow()) {
            $container->extension('nowo_altcha_type', [
                'hmac_signature'    => self::ALTCHA_HMAC,
                'replay_protection' => ['enabled' => !$this->feature('no_replay'), 'cache_pool' => 'cache.app'],
                'profiles'          => $this->feature('altcha_default_profile') ? [] : ['ai_guard' => ['cost' => 10, 'counter_min' => 3, 'counter_max' => 3, 'expires' => '+1 hour']],
            ]);
        }
        if ($this->feature('form_profile')) {
            $container->extension('nowo_form_kit', ['profiles' => ['ai_guard' => ['alias' => 'ai_guard', 'translation_domain' => 'NowoAiGuardBundle', 'auto_help' => false]]]);
        }
        if ($this->feature('ui') && !$this->feature('no_security')) {
            $container->extension('security', [
                'password_hashers' => [InMemoryUser::class => 'plaintext'],
                'providers'        => ['users' => ['memory' => ['users' => [
                    'admin'  => ['password' => 'pw', 'roles' => ['ROLE_SUPER']],
                    'viewer' => ['password' => 'pw', 'roles' => ['ROLE_USER']],
                ]]]],
                'role_hierarchy' => ['ROLE_SUPER' => ['ROLE_ADMIN']],
                'firewalls'      => ['main' => ['stateless' => true, 'http_basic' => null, 'provider' => 'users']],
            ]);
        }
        $defaults = [
            'mode'         => 'enforce',
            'exempt_paths' => ['^/health$'],
            'zones'        => [
                'kb' => ['match' => ['paths' => ['^/kb(/|$)']], 'mode' => 'enforce', 'rules' => [
                    ['when' => ['class' => 'spoofed_bot'], 'action' => 'block'],
                    ['when' => ['purpose' => ['training']], 'action' => 'block'],
                    ['when' => ['class' => 'suspected_automation', 'band' => 'high'], 'action' => 'block'],
                ]],
                'api' => ['match' => ['paths' => ['^/api/']], 'mode' => 'enforce', 'response' => 'json', 'rules' => [['when' => ['class' => 'spoofed_bot'], 'action' => 'block']]],
                'app' => ['match' => ['route_globs' => ['app_*']], 'mode' => 'observe', 'rules' => [['when' => ['purpose' => 'training'], 'action' => 'block', 'dry_run' => true]]],
            ],
            'catalog'   => ['snapshot_path' => $this->ranges(), 'outbound' => ['enabled' => true]],
            'privacy'   => ['ip_hash_secret' => 'test-secret'],
            'decisions' => ['transport' => $this->feature('messenger') ? 'messenger' : 'terminate'],
            'doctrine'  => $this->host === 'ddd' ? ['entity_manager' => 'guard', 'mapping' => 'xml'] : ['mapping' => 'attribute'],
        ];
        if ($this->feature('appeals')) {
            $defaults['appeals'] = ['enabled' => true];
        }
        if ($this->feature('allowlist') || $this->feature('appeals')) {
            $defaults['allowlist'] = ['database' => true, 'snapshot_path' => $this->allowlist(), 'prefix_key_secret' => 'test-prefix-key-secret-of-32-bytes-or-more'];
        }
        if ($this->feature('runtime')) {
            $container->extension('nowo_runtime_setting', ['source' => 'test.runtime_store', 'writer' => 'test.runtime_store', 'version_ttl' => 0, 'fingerprint_key' => 'test-fingerprint-key-of-the-runtime-settings']);
            $defaults['runtime'] = ['mode' => ['source' => 'db_then_env'], 'zone_modes' => ['source' => 'db_then_env'], 'sample_rate' => ['source' => 'db_then_env']];
        }
        if ($this->feature('challenge')) {
            // kb opts in: unknown clients are challenged (rule 3), evidence-only blocks become challenges; "other"
            // challenges by default and answers HTML; the pass secret is a test value
            $defaults['zones']['kb']['challenge'] = true;
            $defaults['zones']['kb']['rules'][]   = ['when' => ['class' => 'unknown'], 'action' => 'challenge'];
            $defaults['zones']['other']           = ['match' => ['paths' => ['^/other$']], 'mode' => 'enforce', 'response' => 'html', 'default_action' => 'challenge', 'challenge' => ['enabled' => true, 'fallback' => 'block', 'status' => 429]];
            $defaults['challenge']                = ['secret' => self::PASS_SECRET];
        }
        if ($this->feature('no_api_zone')) {
            unset($defaults['zones']['api']);
        }
        if ($this->feature('tenants')) {
            $defaults['tenant_resolver']        = HostTenants::class;
            $defaults['tenant_policy_provider'] = HostTenants::class;
        }
        $container->extension('nowo_ai_guard', array_replace_recursive($defaults, $this->bundleConfig));
    }

    private function feature(string $name): bool
    {
        return $this->features[$name] ?? false;
    }

    /**
     * Whether the proof-of-work form bundle is registered (challenges or appeals).
     */
    private function pow(): bool
    {
        return ($this->feature('challenge') || $this->feature('appeals')) && !$this->feature('no_altcha');
    }

    /**
     * Whether forms (and Twig) are on (pages, challenges or appeals).
     */
    private function forms(): bool
    {
        return $this->feature('ui') || $this->feature('challenge') || $this->feature('appeals');
    }

    private function id(): string
    {
        return md5(serialize([$this->bundleConfig, $this->features, $this->host, TestDatabase::url()]));
    }
}
