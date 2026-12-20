<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;

use function is_array;
use function is_string;
use function json_decode;

/**
 * Settings writer and provider of the unit tests: keeps the written text values and serves `mode` and `zone_modes`.
 */
final class MemorySettingsWriter implements AiGuardSettingsWriterInterface, AiGuardConfigProviderInterface
{
    /** @var array<string, string> */
    public array $values = [];

    public function writable(string $key): bool
    {
        return true;
    }

    public function write(string $key, string $value, ActorRef $actor): void
    {
        $this->values[$key] = $value;
    }

    public function settings(): AiGuardSettings
    {
        $map   = json_decode($this->values['zone_modes'] ?? '{}', true);
        $modes = [];
        foreach (is_array($map) ? $map : [] as $zone => $mode) {
            if (is_string($mode)) {
                $modes[(string) $zone] = Mode::from($mode);
            }
        }

        return new AiGuardSettings(Mode::from($this->values['mode'] ?? 'observe'), $modes);
    }
}
