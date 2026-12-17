<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function is_finite;
use function max;
use function min;

/**
 * Runtime settings, clamped on construction (REQ-RUNTIME-004 rule 9). `DECLARED` lists them for hosts that build a
 * settings screen; everything else is configuration (env-only).
 */
final readonly class AiGuardSettings
{
    /** Declared runtime settings: key => [type, default, secret, env-only]. */
    public const DECLARED = [
        'mode'                        => ['enum:off|observe|enforce', 'observe', false, false],
        'zone_modes'                  => ['map<zone, enum:off|observe|enforce>', '{}', false, false],
        'decisions.sample_rate'       => ['float 0..1', 0.0, false, false],
        'decisions.event_sample_rate' => ['float 0..1', 0.01, false, false],
        'retention.decisions_days'    => ['int 1..365', 30, false, false],
        'retention.aggregates_days'   => ['int 1..3650', 400, false, false],
    ];

    public float $sampleRate;

    public float $eventSampleRate;

    public int $decisionsRetentionDays;

    public int $aggregatesRetentionDays;

    /**
     * @param Mode $mode global ceiling: no zone does more than this
     * @param array<string, Mode> $zoneModes per-zone mode overriding the configured one (still under the ceiling)
     * @param float $sampleRate share of `allow` decisions stored as rows (0…1)
     */
    public function __construct(
        public Mode $mode = Mode::Observe,
        public array $zoneModes = [],
        float $sampleRate = 0.0,
        float $eventSampleRate = 0.01,
        int $decisionsRetentionDays = 30,
        int $aggregatesRetentionDays = 400,
    ) {
        $this->sampleRate              = self::rate($sampleRate);
        $this->eventSampleRate         = self::rate($eventSampleRate);
        $this->decisionsRetentionDays  = max(1, min(365, $decisionsRetentionDays));
        $this->aggregatesRetentionDays = max(1, min(3650, $aggregatesRetentionDays));
    }

    /**
     * The mode of a zone: its override or the configured one, never above the global ceiling.
     */
    public function modeOf(string $zoneId, Mode $configured): Mode
    {
        return ($this->zoneModes[$zoneId] ?? $configured)->atMost($this->mode);
    }

    /**
     * Clamps a rate to 0…1 (NaN and infinities become 0).
     */
    private static function rate(float $rate): float
    {
        return is_finite($rate) ? max(0.0, min(1.0, $rate)) : 0.0;
    }
}
