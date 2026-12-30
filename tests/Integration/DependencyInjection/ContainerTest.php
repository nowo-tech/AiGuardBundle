<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\DependencyInjection;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\AiGuardBundle\Bridge\Messenger\MessengerDecisionSink;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingSettingsWriter;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\CompiledAllowSnapshotProvider;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Http\GuardedRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\DisabledRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\AiGuardBundle\Infrastructure\Support\ReadOnlySettingsWriter;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Infrastructure\Support\StoreDecisionSink;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\HostTenants;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ThrowingConfigProvider;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Throwable;
use Twig\Environment;

/**
 * The composition root: adapters by configuration, required packages, the `#[AiGuardZone]` pass, standard and DDD
 * hosts.
 */
final class ContainerTest extends KernelTestCase
{
    #[Test]
    public function runtimeSettingsAreWiredByWhatTheHostRegistered(): void
    {
        $this->boot();
        self::assertInstanceOf(StaticConfigProvider::class, $this->container()->get(AiGuardConfigProviderInterface::class));
        self::assertInstanceOf(ReadOnlySettingsWriter::class, $this->container()->get(AiGuardSettingsWriterInterface::class));
        self::assertInstanceOf(PsrLogAuditSink::class, $this->container()->get(AiGuardAuditSinkInterface::class));
        self::assertFalse($this->container()->has(AllowlistManager::class));
        $this->boot([], ['runtime' => true, 'auditkit' => true]);
        self::assertInstanceOf(RuntimeSettingConfigProvider::class, $this->container()->get(AiGuardConfigProviderInterface::class));
        self::assertInstanceOf(RuntimeSettingSettingsWriter::class, $this->container()->get(AiGuardSettingsWriterInterface::class));
        self::assertInstanceOf(AuditKitAuditSink::class, $this->container()->get(AiGuardAuditSinkInterface::class));
        $this->boot(['config_provider' => 'test.throwing_config', 'audit' => ['sink' => PsrLogAuditSink::class]], ['runtime' => true, 'auditkit' => true]);
        self::assertInstanceOf(ThrowingConfigProvider::class, $this->container()->get(AiGuardConfigProviderInterface::class));
        self::assertInstanceOf(PsrLogAuditSink::class, $this->container()->get(AiGuardAuditSinkInterface::class));
        $this->boot(['runtime' => ['mode' => ['source' => 'env'], 'zone_modes' => ['source' => 'env'], 'sample_rate' => ['source' => 'env']]], ['runtime' => true]);
        self::assertInstanceOf(StaticConfigProvider::class, $this->container()->get(AiGuardConfigProviderInterface::class));
    }

    #[Test]
    public function withSourceDbAndNothingStoredTheConfiguredModeApplies(): void
    {
        foreach (['enforce' => 403, 'off' => 200] as $configured => $status) {
            $this->boot(['mode' => $configured, 'runtime' => ['mode' => ['source' => 'db']]], ['runtime' => true]);
            $settings = $this->service(AiGuardConfigProviderInterface::class, AiGuardConfigProviderInterface::class);
            self::assertInstanceOf(RuntimeSettingConfigProvider::class, $settings);
            self::assertSame($configured, $settings->settings()->mode->value);
            self::assertSame($status, $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9')->getStatusCode());
        }
        // a stored value wins over the configured one
        $this->boot(['mode' => 'enforce', 'runtime' => ['mode' => ['source' => 'db']]], ['runtime' => true]);
        $this->service(AiGuardSettingsWriterInterface::class, AiGuardSettingsWriterInterface::class)->write('mode', 'observe', new ActorRef('admin'));
        self::assertSame(200, $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9')->getStatusCode());
    }

    #[Test]
    public function aDatabaseSourceNeedsTheResolverAndAStrongPrefixSecret(): void
    {
        try {
            $this->boot(['runtime' => ['mode' => ['source' => 'db']]], [], 'standard', false);
            self::fail('missing resolver expected');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('runtime-setting resolver is missing', $exception->getMessage());
        }
        try {
            $this->boot(['allowlist' => ['database' => true, 'prefix_key_secret' => 'short']], [], 'standard', false);
            self::fail('weak secret expected');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('prefix_key_secret', $exception->getMessage());
        }
        try {
            $this->boot(['allowlist' => ['database' => true], 'decisions' => ['store' => 'none']], [], 'standard', false);
            self::fail('store none expected');
        } catch (InvalidConfigurationException $exception) {
            self::assertStringContainsString('decisions.store: dbal', $exception->getMessage());
        }
        $this->boot([], ['allowlist' => true]);
        self::assertInstanceOf(CompiledAllowSnapshotProvider::class, $this->container()->get(AllowSnapshotProviderInterface::class));
    }

    #[Test]
    public function defaultsWireTheDbalStoreAndTheGuardedFetcher(): void
    {
        $this->boot();
        self::assertInstanceOf(DbalDecisionStore::class, $this->container()->get(DecisionStoreInterface::class));
        self::assertInstanceOf(StoreDecisionSink::class, $this->container()->get(DecisionSinkInterface::class));
        self::assertInstanceOf(GuardedRangesFetcher::class, $this->container()->get(RangesFetcherInterface::class));
    }

    #[Test]
    public function storeNoneNeedsNoDatabase(): void
    {
        $this->boot(['decisions' => ['store' => 'none'], 'catalog' => ['outbound' => ['enabled' => false]]], [], 'standard', false);
        self::assertInstanceOf(NullDecisionStore::class, $this->container()->get(DecisionStoreInterface::class));
        self::assertInstanceOf(NullDecisionSink::class, $this->container()->get(DecisionSinkInterface::class));
        self::assertInstanceOf(DisabledRangesFetcher::class, $this->container()->get(RangesFetcherInterface::class));
        self::assertFalse($this->container()->has('nowo_ai_guard.connection'));
        self::assertFalse($this->container()->has('Nowo\\AiGuardBundle\\Domain\\Port\\RdnsCandidateStoreInterface'));
        self::assertSame(200, $this->request('/kb/a', 'Mozilla/5.0', '203.0.113.9')->getStatusCode());
    }

    #[Test]
    public function hostPortsReplaceTheDefaults(): void
    {
        $this->boot([], ['tenants' => true, 'messenger' => true]);
        self::assertInstanceOf(HostTenants::class, $this->container()->get(TenantResolverInterface::class));
        self::assertInstanceOf(MessengerDecisionSink::class, $this->container()->get(DecisionSinkInterface::class));
    }

    #[Test]
    public function theDddHostUsesItsOwnEntityManager(): void
    {
        $this->boot([], [], 'ddd');
        self::assertSame(200, $this->request('/kb/a', 'Mozilla/5.0', '203.0.113.9')->getStatusCode());
        self::assertSame(1, $this->rows('ai_guard_daily_stat'));
        self::assertNotSame($this->container()->get('doctrine.dbal.default_connection'), $this->connection());
    }

    #[Test]
    public function outboundNeedsTheGuardBundle(): void
    {
        try {
            $this->boot([], ['no_outbound_bundle' => true], 'standard', false);
            self::fail('booted');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('NowoOutboundUrlGuardBundle', $exception->getMessage());
        }
        $this->kernel = null;
        $this->boot(['catalog' => ['outbound' => ['enabled' => false, 'hosts' => ['x.example']]]], ['no_outbound_bundle' => true], 'standard', false);
        self::assertInstanceOf(DisabledRangesFetcher::class, $this->container()->get(RangesFetcherInterface::class));
    }

    #[Test]
    public function explicitFeedHostsReplaceTheCatalogHosts(): void
    {
        $this->boot(['catalog' => ['outbound' => ['hosts' => ['ranges.example.com']]]], [], 'standard', false);
        self::assertInstanceOf(GuardedRangesFetcher::class, $this->container()->get(GuardedRangesFetcher::class));
    }

    #[Test]
    public function hostsWithoutDoctrineRunWithoutStorage(): void
    {
        $this->boot(['decisions' => ['store' => 'none'], 'catalog' => ['outbound' => ['enabled' => false]]], ['no_doctrine' => true], 'standard', false);
        self::assertSame(200, $this->request('/kb/a', 'Mozilla/5.0', '203.0.113.9')->getStatusCode());
    }

    #[Test]
    public function theNamedDefaultEntityManagerIsUsed(): void
    {
        $this->boot([], ['named_default' => true]);
        self::assertSame($this->container()->get('doctrine.dbal.default_connection'), $this->connection());
    }

    #[Test]
    public function hostsOverrideTheBlockedPage(): void
    {
        $this->boot([], ['twig' => true, 'override_template' => true]);
        self::assertStringStartsWith('<p>Host page ', (string) $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9')->getContent());
        // docs/TEMPLATES.md: the name an override extends, never the host's own file
        $loader = $this->service('twig', Environment::class)->getLoader();
        self::assertStringEndsWith('/src/Resources/views/blocked.html.twig', $loader->getSourceContext('@!NowoAiGuard/blocked.html.twig')->getPath());
    }

    #[Test]
    public function zoneAttributesMustNameDeclaredZones(): void
    {
        try {
            $this->boot([], ['no_api_zone' => true], 'standard', false);
            self::fail('booted');
        } catch (Throwable $exception) {
            self::assertStringContainsString('#[AiGuardZone("api")]', $exception->getMessage());
        }
        $this->kernel = null;
    }
}
