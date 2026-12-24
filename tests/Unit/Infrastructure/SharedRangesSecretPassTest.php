<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler\SharedRangesSecretPass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

use function str_repeat;

/**
 * 0.3, audit ZPP-10 / ZPP-11: a short signing secret of the shared ranges fails the build when it is known at compile
 * time; one from the environment is left to the runtime check.
 */
final class SharedRangesSecretPassTest extends TestCase
{
    #[Test]
    public function withoutTheSharedStoreNothingIsChecked(): void
    {
        $container = new ContainerBuilder();
        (new SharedRangesSecretPass())->process($container);
        self::assertFalse($container->hasDefinition(CacheRangesStore::class));
    }

    #[Test]
    public function longSecretsAndSecretsFromTheEnvironmentPass(): void
    {
        $container = $this->container('%kernel.secret%', ['%env(AI_GUARD_OLD_SECRET)%', str_repeat('p', 16)]);
        $container->setParameter('kernel.secret', str_repeat('k', 16));
        (new SharedRangesSecretPass())->process($container);

        $container = $this->container('%env(APP_SECRET)%');
        (new SharedRangesSecretPass())->process($container);
        self::assertTrue($container->hasDefinition(CacheRangesStore::class));
    }

    #[Test]
    public function aShortKernelSecretFailsTheBuild(): void
    {
        $container = $this->container('%kernel.secret%');
        $container->setParameter('kernel.secret', 'ai-guard-test');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_ai_guard.catalog.cache_secret: use at least 16 bytes');

        (new SharedRangesSecretPass())->process($container);
    }

    #[Test]
    public function aShortPreviousSecretFailsTheBuild(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_ai_guard.catalog.cache_previous_secrets[1]');

        (new SharedRangesSecretPass())->process($this->container(str_repeat('k', 32), [str_repeat('p', 16), 'short']));
    }

    /**
     * A container with the shared store as the extension defines it.
     *
     * @param list<string> $previous
     */
    private function container(string $secret, array $previous = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setDefinition(CacheRangesStore::class, (new Definition(CacheRangesStore::class, [new Reference('cache.ai_guard'), $secret]))->setArgument('$previousSecrets', $previous));

        return $container;
    }
}
