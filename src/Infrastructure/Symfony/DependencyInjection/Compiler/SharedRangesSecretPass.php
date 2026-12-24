<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\AiGuardBundle\Infrastructure\Catalog\CacheRangesStore;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function strlen;

/**
 * 0.3 (audit ZPP-10, ZPP-11): with `catalog.store: cache`, fails the build when the signing secret
 * (`catalog.cache_secret`, default `kernel.secret`) or a previous secret resolves to fewer than 16 bytes. A value from
 * the environment is only known at runtime: then the store is unusable instead (every read fails with
 * `STORE_SECRET_INVALID`, the catalog is served without ranges, `catalog:status` reports it), never a 500.
 */
final class SharedRangesSecretPass implements CompilerPassInterface
{
    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(CacheRangesStore::class)) {
            return;
        }
        $definition = $container->getDefinition(CacheRangesStore::class);
        $previous   = $definition->getArgument('$previousSecrets');
        $secrets    = ['catalog.cache_secret' => $definition->getArgument(1)];
        foreach (is_array($previous) ? $previous : [] as $index => $value) {
            $secrets['catalog.cache_previous_secrets[' . $index . ']'] = $value;
        }
        foreach ($secrets as $path => $value) {
            $resolved = $container->resolveEnvPlaceholders($container->getParameterBag()->resolveValue($value), '%%env(%s)%%');
            if (is_string($resolved) && !str_contains($resolved, '%env(') && strlen($resolved) < CacheRangesStore::MIN_SECRET_BYTES) {
                throw new InvalidArgumentException(sprintf('nowo_ai_guard.%s: use at least %d bytes (default kernel.secret; with catalog.store: cache it signs the shared ranges).', $path, CacheRangesStore::MIN_SECRET_BYTES));
            }
        }
    }
}
