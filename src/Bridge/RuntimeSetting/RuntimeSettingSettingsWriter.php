<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\RuntimeSetting;

use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;
use Nowo\RuntimeSettingContract\Contract\Exception\InvalidRuntimeSettingValue;
use Nowo\RuntimeSettingContract\Contract\Exception\RuntimeSettingExceptionInterface;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingUpdater;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingWriteContext;

use function preg_match;
use function preg_replace;
use function substr;

/**
 * Writes runtime settings through the contract's updater (validation, the host's writer, version bump, its own audit,
 * `SettingChangedEvent` after commit). A setting is writable when its `runtime.<name>.source` is `db` or
 * `db_then_env` and it is not bound to a read-only provider; `env` settings stay read-only. The actor is passed as
 * `user:<id>` (or as is when it already has the contract's `prefix:name` form).
 */
final readonly class RuntimeSettingSettingsWriter implements AiGuardSettingsWriterInterface
{
    /**
     * @param array<string, RuntimeSettingDefinition> $definitions declared key => definition
     */
    public function __construct(private RuntimeSettingUpdater $updater, private array $definitions)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function writable(string $key): bool
    {
        $definition = $this->definitions[$key] ?? null;

        return $definition instanceof RuntimeSettingDefinition && !$definition->isReadOnly();
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $key, string $value, ActorRef $actor): void
    {
        $definition = $this->definitions[$key] ?? null;
        if (!$definition instanceof RuntimeSettingDefinition || $definition->isReadOnly()) {
            throw SettingException::readOnly($key);
        }
        try {
            // @igor-ignore - the contract's updater writes to its store; it keeps no request data
            $this->updater->set($definition->idString(), $value, self::actor($actor));
        } catch (InvalidRuntimeSettingValue) {
            throw SettingException::invalid($key);
        } catch (RuntimeSettingExceptionInterface) {
            throw SettingException::readOnly($key);
        }
    }

    /**
     * The contract's actor form of an admin.
     */
    public static function actor(ActorRef $actor): string
    {
        if (preg_match(RuntimeSettingWriteContext::ACTOR_PATTERN, $actor->id) === 1) {
            return $actor->id;
        }

        return 'user:' . substr((string) preg_replace('/[^A-Za-z0-9._@+-]/', '_', $actor->id), 0, 128);
    }
}
