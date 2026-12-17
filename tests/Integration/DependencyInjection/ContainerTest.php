<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\DependencyInjection;

use Nowo\AiGuardBundle\Bridge\Messenger\MessengerDecisionSink;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;
use Nowo\AiGuardBundle\Infrastructure\Dbal\DbalDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Http\GuardedRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\DisabledRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Support\StoreDecisionSink;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\HostTenants;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Throwable;

/**
 * The composition root: adapters by configuration, required packages, the `#[AiGuardZone]` pass, standard and DDD
 * hosts.
 */
final class ContainerTest extends KernelTestCase
{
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
