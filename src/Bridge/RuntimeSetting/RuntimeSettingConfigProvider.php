<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\RuntimeSetting;

use JsonException;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\RuntimeSettingContract\Contract\Exception\RuntimeSettingExceptionInterface;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingDefinition;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingResolver;

use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * The settings served by nowo-tech/runtime-setting-contract (database or env per setting, REQ-RUNTIME-004), used when
 * a setting's `runtime.<name>.source` is `db` or `db_then_env` and the host set no `config_provider`. The resolver
 * memoises per request and checks the source's version token at most every `version_ttl` seconds (worker safe, no
 * query per request); a resolver failure throws, and the request path then uses the configured values.
 */
final readonly class RuntimeSettingConfigProvider implements AiGuardConfigProviderInterface
{
    /**
     * @param array<string, RuntimeSettingDefinition> $definitions declared key => definition
     * @param AiGuardSettings $configured the configured values (a key without a definition keeps its own)
     */
    public function __construct(private RuntimeSettingResolver $resolver, private array $definitions, private AiGuardSettings $configured)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): AiGuardSettings
    {
        $c       = $this->configured;
        $refused = [];

        return new AiGuardSettings(
            Mode::tryFrom($this->string('mode') ?? '') ?? $c->mode,
            $this->zoneModes() ?? $c->zoneModes,
            $this->float('decisions.sample_rate') ?? $c->sampleRate,
            $this->float('decisions.event_sample_rate') ?? $c->eventSampleRate,
            $this->retention('retention.decisions_days', $c->decisionsRetentionDays, $refused),
            $this->retention('retention.aggregates_days', $c->aggregatesRetentionDays, $refused),
            $this->retention('retention.allow_entries_days', $c->allowEntriesRetentionDays, $refused),
            $this->int('challenge.pass_ttl') ?? $c->challengePassTtl,
            $this->bool('appeals.collect_contact') ?? $c->appealsCollectContact,
            $this->int('appeals.allow_days') ?? $c->appealsAllowDays,
            $this->retention('retention.appeals_days', $c->appealsRetentionDays, $refused),
            $refused,
        );
    }

    /**
     * A retention in days. A value that is invalid or cannot be read is reported in `$refused`: the configured one is
     * shown, and the purge deletes nothing for that key.
     *
     * @param list<string> $refused
     *
     * @param-out list<string> $refused
     */
    private function retention(string $key, int $configured, array &$refused): int
    {
        try {
            return $this->int($key) ?? $configured;
        } catch (RuntimeSettingExceptionInterface) {
            $refused[] = $key;

            return $configured;
        }
    }

    /**
     * The zone mode map, or null.
     *
     * @return array<string, Mode>|null
     */
    private function zoneModes(): ?array
    {
        $json = $this->string('zone_modes');
        try {
            $map = $json === null ? null : json_decode($json, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($map)) {
            return null;
        }
        $modes = [];
        foreach ($map as $zone => $mode) {
            $parsed = is_string($mode) ? Mode::tryFrom($mode) : null;
            if ($parsed instanceof Mode) {
                $modes[(string) $zone] = $parsed;
            }
        }

        return $modes;
    }

    /**
     * A string setting, or null.
     */
    private function string(string $key): ?string
    {
        $value = $this->value($key);

        return is_string($value) ? $value : null;
    }

    /**
     * A float setting, or null.
     */
    private function float(string $key): ?float
    {
        $value = $this->value($key);

        return is_float($value) || is_int($value) ? (float) $value : null;
    }

    /**
     * An integer setting, or null.
     */
    private function int(string $key): ?int
    {
        $value = $this->value($key);

        return is_int($value) ? $value : null;
    }

    /**
     * A boolean setting, or null.
     */
    private function bool(string $key): ?bool
    {
        $value = $this->value($key);

        return is_bool($value) ? $value : null;
    }

    /**
     * The resolved value of a declared key (null without a definition or a value).
     */
    private function value(string $key): string|int|float|bool|null
    {
        $definition = $this->definitions[$key] ?? null;

        return $definition instanceof RuntimeSettingDefinition ? $this->resolver->get($definition) : null;
    }
}
