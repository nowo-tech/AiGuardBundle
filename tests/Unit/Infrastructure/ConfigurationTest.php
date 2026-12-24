<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\PolicyFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Throwable;

use function str_repeat;

/**
 * The strict configuration tree and the policy factory.
 *
 * @phpstan-import-type Config from ServiceDefinitions
 */
final class ConfigurationTest extends TestCase
{
    #[Test]
    public function defaults(): void
    {
        $config = $this->process([]);
        self::assertTrue($config['enabled']);
        self::assertSame('observe', $config['mode']);
        self::assertSame([], $config['zones']);
        self::assertSame(['search_engine'], $config['allowlist']['operator_groups']);
        self::assertSame(14, $config['catalog']['max_age_days']);
        self::assertSame(['file', null, 'nowo_ai_guard.ranges'], [$config['catalog']['store'], $config['catalog']['cache_pool'], $config['catalog']['cache_key']]);
        self::assertSame(['%kernel.secret%', [], 2_097_152], [$config['catalog']['cache_secret'], $config['catalog']['cache_previous_secrets'], $config['catalog']['cache_max_bytes']]);
        self::assertSame('dbal', $config['decisions']['store']);
        self::assertSame(30, $config['retention']['decisions_days']);
        self::assertSame('%kernel.secret%', $config['privacy']['ip_hash_secret']);
        self::assertSame('nowo_', $config['doctrine']['table_prefix']);
        self::assertSame(3, $config['write_unit']['max_attempts']);
    }

    #[Test]
    public function zonesAndRulesAreNormalised(): void
    {
        $config = $this->process(['zones' => ['kb' => ['match' => ['paths' => ['^/kb']], 'rules' => [
            ['when' => ['class' => 'spoofed_bot'], 'action' => 'block'],
            ['when' => ['purpose' => ['training', 'archive'], 'verified' => true, 'band' => 'high', 'method' => 'get', 'operator' => 'acme', 'operator_group' => 'ai', 'entry' => 'acme.bot', 'tenant' => 't1'], 'action' => 'log', 'dry_run' => true],
        ]]]]);
        $zone = $config['zones']['kb'];
        self::assertSame('observe', $zone['mode']);
        self::assertSame(['spoofed_bot'], $zone['rules'][0]['when']['class']);
        self::assertNull($zone['rules'][0]['when']['verified']);
        $policy = PolicyFactory::create($config['zones'], ['^/assets/'], $config['allowlist'], ['App\X' => 'kb'], ['A' => 1.0]);
        $built  = $policy->zones[0];
        self::assertSame('kb', $built->id->value);
        self::assertSame(Mode::Observe, $built->mode);
        self::assertSame([VerdictClass::SpoofedBot], $built->rules[0]->when->classes);
        self::assertNull($built->rules[0]->when->purposes);
        $second = $built->rules[1];
        self::assertSame(1, $second->index);
        self::assertSame(Action::Log, $second->action);
        self::assertTrue($second->dryRun);
        self::assertSame([Purpose::Training, Purpose::Archive], $second->when->purposes);
        self::assertSame([Band::High], $second->when->bands);
        self::assertSame(['GET'], $second->when->methods);
        self::assertSame(['t1'], $second->when->tenants);
        self::assertTrue($second->when->verified);
        self::assertNull($second->when->authenticated);
        self::assertTrue($policy->isExempt('/assets/x'));
        self::assertSame(['A' => 1.0], $policy->evidenceWeights);
        self::assertSame('default', $policy->defaultZone->id->value);
        $withDefault = PolicyFactory::create($this->process(['zones' => ['default' => ['mode' => 'enforce']]])['zones'], [], $config['allowlist']);
        self::assertSame([], $withDefault->zones);
        self::assertSame(Mode::Enforce, $withDefault->defaultZone->mode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown key' => [['nope' => 1], 'Unrecognized option'];
        yield 'bad zone id' => [['zones' => ['Kb' => []]], 'zone ids'];
        yield 'later action' => [['zones' => ['kb' => ['rules' => [['when' => [], 'action' => 'throttle']]]]], 'available from AiGuardBundle 0.4'];
        yield 'challenge rule without opt-in' => [['zones' => ['kb' => ['rules' => [['when' => [], 'action' => 'challenge']]]]], 'needs challenge.enabled: true'];
        yield 'challenge overridable without opt-in' => [['zones' => ['kb' => ['tenant_overridable' => ['allow', 'challenge']]]], 'needs challenge.enabled: true'];
        yield 'challenge evidence without opt-in' => [['zones' => ['kb' => ['evidence_action' => 'challenge']]], 'needs challenge.enabled: true'];
        yield 'challenge without secret' => [['zones' => ['kb' => ['challenge' => true]]], 'challenge.secret'];
        yield 'challenge of verified class' => [['zones' => ['kb' => ['challenge' => true, 'rules' => [['when' => ['class' => ['verified_bot', 'verified_agent']], 'action' => 'challenge']]]], 'challenge' => ['secret' => 'x']], 'never challenged'];
        yield 'challenge of verified flag' => [['zones' => ['kb' => ['challenge' => true, 'rules' => [['when' => ['verified' => true], 'action' => 'challenge']]]], 'challenge' => ['secret' => 'x']], 'never challenged'];
        yield 'challenge status' => [['zones' => ['kb' => ['challenge' => ['status' => 404]]]], 'status'];
        yield 'challenge fallback' => [['zones' => ['kb' => ['challenge' => ['fallback' => 'allow']]]], 'fallback'];
        yield 'challenge key id' => [['challenge' => ['key_id' => 'a b']], 'key_id'];
        yield 'challenge previous id' => [['challenge' => ['previous' => ['a b' => 'x']]], 'previous'];
        yield 'challenge previous current' => [['challenge' => ['key_id' => 'k2', 'previous' => ['k2' => 'x']]], 'cannot also be a previous key'];
        yield 'challenge path' => [['challenge' => ['path' => 'challenge']], 'challenge.path'];
        yield 'challenge ttl' => [['challenge' => ['pass_ttl' => 10]], 'pass_ttl'];
        yield 'unknown action' => [['zones' => ['kb' => ['rules' => [['when' => [], 'action' => 'tarpit']]]]], 'Unknown action'];
        yield 'unknown class' => [['zones' => ['kb' => ['rules' => [['when' => ['class' => 'robot'], 'action' => 'log']]]]], 'Unknown value'];
        yield 'unknown purpose' => [['zones' => ['kb' => ['rules' => [['when' => ['purpose' => 'robots'], 'action' => 'log']]]]], 'Unknown value'];
        yield 'missing when' => [['zones' => ['kb' => ['rules' => [['action' => 'log']]]]], 'when'];
        yield 'bad prefix' => [['doctrine' => ['table_prefix' => 'Bad-']], 'Invalid table prefix'];
        yield 'empty secret' => [['privacy' => ['ip_hash_secret' => '']], 'cannot contain an empty value'];
        yield 'bad mode' => [['mode' => 'on'], 'mode'];
        yield 'authenticated condition' => [['zones' => ['kb' => ['rules' => [['when' => ['authenticated' => false], 'action' => 'block']]]]], 'identity stage'];
        yield 'evidence block' => [['zones' => ['kb' => ['allow_evidence_block' => true]]], 'identity stage'];
        yield 'cache store without pool' => [['catalog' => ['store' => 'cache']], 'catalog.store: cache needs catalog.cache_pool'];
        yield 'cache key' => [['catalog' => ['store' => 'cache', 'cache_pool' => 'cache.app', 'cache_key' => 'a:b']], 'catalog.cache_key'];
        yield 'cache key over 53' => [['catalog' => ['store' => 'cache', 'cache_pool' => 'cache.app', 'cache_key' => str_repeat('k', 54)]], 'catalog.cache_key'];
        yield 'cache max bytes' => [['catalog' => ['cache_max_bytes' => 1024]], 'cache_max_bytes'];
        yield 'unknown ranges store' => [['catalog' => ['store' => 'dbal']], 'catalog.store'];
        yield 'challenge default action without opt-in' => [['zones' => ['kb' => ['default_action' => 'challenge']]], 'needs challenge.enabled: true'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('invalid')]
    public function invalidConfigurationFailsTheBuild(array $config, string $message): void
    {
        try {
            $this->process($config);
            self::fail('accepted');
        } catch (Throwable $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    #[Test]
    public function invalidPatternsFailTheBuild(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_ai_guard: Invalid zone path pattern.');
        ServiceDefinitions::register(new ContainerBuilder(), $this->process(['zones' => ['kb' => ['match' => ['paths' => ['(']]]]]));
    }

    #[Test]
    public function catalogHostsDefaultToTheSources(): void
    {
        $hosts = ServiceDefinitions::catalogHosts(null);
        self::assertContains('openai.com', $hosts);
        self::assertContains('developers.google.com', $hosts);
        $this->expectException(InvalidArgumentException::class);
        ServiceDefinitions::catalogHosts('/nope.json');
    }

    /**
     * Processes a configuration.
     *
     * @param array<string, mixed> $config
     *
     * @return Config
     */
    private function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_ai_guard');
        ConfigurationTree::define($tree->getRootNode());
        /** @var Config $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }
}
