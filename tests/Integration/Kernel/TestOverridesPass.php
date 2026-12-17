<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Kernel;

use Nowo\AiGuardBundle\Domain\Port\CatalogStateStoreInterface;
use Nowo\AiGuardBundle\Domain\Port\RangesFetcherInterface;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\BrokenStateStore;
use Nowo\AiGuardBundle\Tests\Support\FakeFetcher;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function in_array;
use function str_starts_with;

/**
 * Test overrides applied after every extension: the MockClock as `clock`, and the bundle's services (and a few
 * framework ones) public.
 */
final class TestOverridesPass implements CompilerPassInterface
{
    /** Framework services the tests read. */
    private const PUBLIC = ['event_dispatcher', 'doctrine.dbal.default_connection', 'doctrine.dbal.guard_connection', 'messenger.transport.async', 'http_kernel'];

    public function process(ContainerBuilder $container): void
    {
        $container->setAlias('clock', 'test.mock_clock')->setPublic(true);
        if ($container->hasParameter('test.fake_fetcher')) {
            $container->register('test.fetcher', FakeFetcher::class)->setArguments([['https://openai.com/gptbot.json' => FakeFetcher::body(['192.0.2.0/24'])]])->setPublic(true);
            $container->setAlias(RangesFetcherInterface::class, 'test.fetcher');
        }
        if ($container->hasParameter('test.broken_states')) {
            $container->register('test.states', BrokenStateStore::class);
            $container->setAlias(CatalogStateStoreInterface::class, 'test.states');
        }
        foreach ($container->getDefinitions() as $id => $definition) {
            if ($this->exposed($id)) {
                $definition->setPublic(true);
            }
        }
        foreach ($container->getAliases() as $id => $alias) {
            if ($this->exposed($id)) {
                $alias->setPublic(true);
            }
        }
    }

    private function exposed(string $id): bool
    {
        return str_starts_with($id, 'nowo_ai_guard.') || str_starts_with($id, 'Nowo\\AiGuardBundle\\') || in_array($id, self::PUBLIC, true);
    }
}
