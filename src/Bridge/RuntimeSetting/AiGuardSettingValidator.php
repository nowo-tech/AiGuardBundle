<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\RuntimeSetting;

use JsonException;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\RuntimeSettingContract\Contract\Exception\InvalidRuntimeSettingValue;
use Nowo\RuntimeSettingContract\Contract\RuntimeSettingValidatorInterface;

use function array_is_list;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Bounds of the AI guard runtime settings, on every value whatever its source (stored, configured, new): a mode
 * (`off` / `observe` / `enforce`), the `zone_modes` map (a JSON object of configured zone ids to modes, at most one
 * entry per zone, stored sorted), a rate (0..1), a boolean, or a day or second count in a range. Refuses, never clamps; the reason never
 * quotes the value. Pure.
 */
final readonly class AiGuardSettingValidator implements RuntimeSettingValidatorInterface
{
    /** A mode. */
    public const MODE = 'mode';

    /** The zone mode map. */
    public const ZONE_MODES = 'zone_modes';

    /** A rate 0..1. */
    public const RATE = 'rate';

    /** A day count in `min..max`. */
    public const DAYS = 'days';

    /** A number of seconds in `min..max` (`challenge.pass_ttl`). */
    public const SECONDS = 'seconds';

    /** A boolean (`appeals.collect_contact`). */
    public const BOOL = 'bool';

    /**
     * @param self::BOOL|self::DAYS|self::MODE|self::RATE|self::SECONDS|self::ZONE_MODES $kind
     * @param list<string> $zones configured zone ids (`zone_modes`)
     */
    public function __construct(private string $kind, private array $zones = [], private int $min = 1, private int $max = 365)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function validate(string|int|float|bool $value): string|int|float|bool
    {
        return match ($this->kind) {
            self::MODE       => is_string($value) && Mode::tryFrom($value) instanceof Mode ? $value : throw InvalidRuntimeSettingValue::because('not a mode (off, observe or enforce)'),
            self::ZONE_MODES => $this->zoneModes($value),
            self::RATE       => (is_float($value) || is_int($value)) && $value >= 0 && $value <= 1 ? (float) $value : throw InvalidRuntimeSettingValue::because('must be between 0 and 1'),
            self::BOOL       => is_bool($value) ? $value : throw InvalidRuntimeSettingValue::because('not a boolean'),
            default          => is_int($value) && $value >= $this->min && $value <= $this->max ? $value : throw InvalidRuntimeSettingValue::because('out of range'),
        };
    }

    /**
     * The canonical `zone_modes` JSON.
     *
     * @throws InvalidRuntimeSettingValue
     */
    private function zoneModes(string|int|float|bool $value): string
    {
        try {
            $map = is_string($value) ? json_decode($value, true, 2, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $map = null;
        }
        if (!is_array($map) || ($map !== [] && array_is_list($map))) {
            throw InvalidRuntimeSettingValue::because('not a JSON object of zone modes');
        }
        foreach ($map as $zone => $mode) {
            if (!in_array((string) $zone, $this->zones, true) || !is_string($mode) || !Mode::tryFrom($mode) instanceof Mode) {
                throw InvalidRuntimeSettingValue::because('unknown zone or mode');
            }
        }
        ksort($map);

        return $map === [] ? '{}' : json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
