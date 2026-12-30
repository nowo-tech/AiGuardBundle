<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Policy;

use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingSource;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingType;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingWriteContext;
use Nowo\RuntimeSettingContract\Contract\RuntimeValueFingerprinter;
use Nowo\RuntimeSettingContract\Contract\Validator\Unbounded;
use Nowo\RuntimeSettingContract\InMemory\InMemoryRuntimeSettingStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_fill_keys;
use function array_keys;

/**
 * `runtime.<setting>.source: db`: with nothing stored the configured value applies, and a stored retention that is
 * invalid deletes nothing (REQ-RUNTIME-004 rules 2 and 9).
 */
final class RuntimeSourceDbTest extends KernelTestCase
{
    #[Test]
    #[DataProvider('sources')]
    public function withNothingStoredEveryConfiguredValueApplies(string $source): void
    {
        $this->boot([
            'mode'      => 'enforce',
            'decisions' => ['sample_rate' => 0.5, 'event_sample_rate' => 0.25],
            'retention' => ['decisions_days' => 365, 'aggregates_days' => 1000, 'allow_entries_days' => 200, 'appeals_days' => 300],
            'challenge' => ['pass_ttl' => 300],
            'appeals'   => ['collect_contact' => true, 'allow_days' => 5],
            'runtime'   => self::all($source),
        ], ['runtime' => true]);
        $provider = $this->service(AiGuardConfigProviderInterface::class, AiGuardConfigProviderInterface::class);
        self::assertInstanceOf(RuntimeSettingConfigProvider::class, $provider);
        $settings = $provider->settings();
        self::assertSame([
            'mode'                         => 'enforce',
            'zone_modes'                   => '{}',
            'decisions.sample_rate'        => '0.5',
            'decisions.event_sample_rate'  => '0.25',
            'retention.decisions_days'     => '365',
            'retention.aggregates_days'    => '1000',
            'retention.allow_entries_days' => '200',
            'challenge.pass_ttl'           => '300',
            'appeals.collect_contact'      => 'true',
            'appeals.allow_days'           => '5',
            'retention.appeals_days'       => '300',
        ], $settings->values());
        self::assertSame([], $settings->refusedRetention);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'db' => ['db'];
        yield 'db_then_env' => ['db_then_env'];
    }

    #[Test]
    public function thePurgeKeepsARowUntilTheConfiguredRetentionEnds(): void
    {
        $this->boot(['retention' => ['decisions_days' => 365], 'runtime' => self::all('db')], ['runtime' => true]);
        $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9');
        self::assertSame(1, $this->rows('ai_guard_decision'));
        foreach (['+31 days' => 1, '+330 days' => 1, '+5 days' => 0] as $later => $rows) {
            $this->clock()->modify($later);
            self::assertSame(0, $this->command('nowo:ai-guard:purge')[0]);
            self::assertSame($rows, $this->rows('ai_guard_decision'), $later);
        }
    }

    #[Test]
    #[DataProvider('unusable')]
    public function anInvalidStoredRetentionDeletesNothing(string $stored): void
    {
        $this->boot(['retention' => ['decisions_days' => 10, 'aggregates_days' => 10], 'runtime' => self::all('db')], ['runtime' => true]);
        $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9');
        $this->store('ai_guard.retention.decisions_days', $stored);
        $this->clock()->modify('+400 days');
        [$code, $display] = $this->command('nowo:ai-guard:purge');
        self::assertSame(1, $code, $display);
        self::assertStringContainsString('[RETENTION_UNUSABLE]', $display);
        self::assertStringContainsString('retention.decisions_days', $display);
        self::assertStringNotContainsString('retention.aggregates_days', $display);
        self::assertSame(1, $this->rows('ai_guard_decision'), 'not even with the configured retention');
        self::assertSame(0, $this->rows('ai_guard_daily_stat'), 'the other retentions still run');
        $settings = $this->service(AiGuardConfigProviderInterface::class, AiGuardConfigProviderInterface::class)->settings();
        self::assertSame(['retention.decisions_days'], $settings->refusedRetention);
        self::assertSame(10, $settings->decisionsRetentionDays, 'the pages show the configured value');
        $this->store('ai_guard.retention.decisions_days', '20');
        // a request is a boundary of the settings memo, as in production
        $this->request('/health');
        self::assertSame(0, $this->command('nowo:ai-guard:purge')[0]);
        self::assertSame(0, $this->rows('ai_guard_decision'), 'a valid value purges again');
    }

    #[Test]
    public function aFailingSettingsProviderDeletesNothingAndFailsTheCommand(): void
    {
        $this->boot(['config_provider' => 'test.throwing_config', 'retention' => ['decisions_days' => 10, 'aggregates_days' => 10]], ['runtime' => true]);
        $this->request('/kb/a', 'GPTBot/1.3', '203.0.113.9');
        self::assertSame(1, $this->rows('ai_guard_decision'));
        $this->clock()->modify('+400 days');
        [$code, $display] = $this->command('nowo:ai-guard:purge');
        self::assertSame(1, $code, $display);
        self::assertStringContainsString('[RETENTION_UNUSABLE]', $display);
        self::assertSame(1, $this->rows('ai_guard_decision'));
        self::assertSame(1, $this->rows('ai_guard_daily_stat'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusable(): iterable
    {
        yield 'text' => ['ninety'];
        yield 'zero' => ['0'];
        yield 'over the maximum' => ['9999'];
        yield 'empty' => [''];
    }

    /**
     * @return array<string, array{source: string}>
     */
    private static function all(string $source): array
    {
        return array_fill_keys(array_keys(ConfigurationTree::RUNTIME), ['source' => $source]);
    }

    /**
     * A row written behind the bundle's validator.
     */
    private function store(string $id, string $value): void
    {
        $this->service('test.runtime_store', InMemoryRuntimeSettingStore::class)->set(
            new RuntimeSettingDefinition($id, RuntimeSettingType::String, RuntimeSettingSource::Db, validator: new Unbounded()),
            $value,
            new RuntimeSettingWriteContext('cli:test', new RuntimeValueFingerprinter('a-fingerprint-key-for-the-tests')),
        );
    }
}
