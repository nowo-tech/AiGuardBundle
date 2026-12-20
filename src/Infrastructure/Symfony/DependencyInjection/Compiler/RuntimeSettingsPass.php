<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingConfigProvider;
use Nowo\AiGuardBundle\Bridge\RuntimeSetting\RuntimeSettingSettingsWriter;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;
use Nowo\AiGuardBundle\Infrastructure\Support\ReadOnlySettingsWriter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Wires the runtime settings (nowo-tech/runtime-setting-contract): when a `runtime.<name>.source` reads the database
 * the contract's resolver must exist (else the build fails) and, unless the host set `config_provider`, serves the
 * settings; the settings writer is the contract's updater when it exists, else every setting is read-only
 * (Q-AG2-10).
 */
final class RuntimeSettingsPass implements CompilerPassInterface
{
    /** Parameter: whether any setting reads the database. */
    public const PARAMETER = 'nowo_ai_guard.runtime_settings';

    /** Parameter: whether the host set `config_provider`. */
    public const HOST_PROVIDER = 'nowo_ai_guard.host_config_provider';

    /** The contract's resolver. */
    public const RESOLVER = 'Nowo\\RuntimeSettingContract\\Contract\\RuntimeSettingResolver';

    /** The contract's updater. */
    public const UPDATER = 'Nowo\\RuntimeSettingContract\\Contract\\RuntimeSettingUpdater';

    /**
     * Applies the wiring.
     *
     * @throws InvalidArgumentException when a setting reads the database without the resolver
     */
    public function process(ContainerBuilder $container): void
    {
        $runtime = $container->hasParameter(self::PARAMETER) && $container->getParameter(self::PARAMETER) === true;
        $host    = $container->hasParameter(self::HOST_PROVIDER) && $container->getParameter(self::HOST_PROVIDER) === true;
        if ($runtime && !$container->has(self::RESOLVER)) {
            throw new InvalidArgumentException('nowo_ai_guard.runtime: a setting reads the database (runtime.*.source db or db_then_env) but the runtime-setting resolver is missing. Register Nowo\RuntimeSettingContract\Bridge\Symfony\NowoRuntimeSettingBundle and bind its source, or keep every runtime.*.source at env.');
        }
        if ($runtime && !$host) {
            $container->setAlias(AiGuardConfigProviderInterface::class, RuntimeSettingConfigProvider::class);
        } else {
            $container->removeDefinition(RuntimeSettingConfigProvider::class);
        }
        if ($container->has(self::UPDATER)) {
            $container->setAlias(AiGuardSettingsWriterInterface::class, RuntimeSettingSettingsWriter::class);

            return;
        }
        $container->removeDefinition(RuntimeSettingSettingsWriter::class);
        $container->setAlias(AiGuardSettingsWriterInterface::class, ReadOnlySettingsWriter::class);
    }
}
