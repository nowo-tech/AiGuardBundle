<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Support;

use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;

/**
 * The settings writer without a runtime-setting writer (Q-AG2-10): every setting is read-only; the pages show the
 * console hint instead of a form.
 */
final readonly class ReadOnlySettingsWriter implements AiGuardSettingsWriterInterface
{
    /**
     * {@inheritDoc}
     */
    public function writable(string $key): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $key, string $value, ActorRef $actor): void
    {
        throw SettingException::readOnly($key);
    }
}
