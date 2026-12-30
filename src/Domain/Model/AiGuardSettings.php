<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function array_unique;
use function array_values;
use function is_finite;
use function json_encode;
use function ksort;
use function max;
use function min;
use function rtrim;
use function sprintf;

use const JSON_UNESCAPED_SLASHES;

/**
 * Runtime settings, clamped on construction (REQ-RUNTIME-004 rule 9). `DECLARED` lists them for hosts that build a
 * settings screen; everything else is configuration (env-only).
 */
final readonly class AiGuardSettings
{
    /** Declared runtime settings: key => [type, default, secret, env-only]. */
    public const DECLARED = [
        'mode'                         => ['enum:off|observe|enforce', 'observe', false, false],
        'zone_modes'                   => ['map<zone, enum:off|observe|enforce>', '{}', false, false],
        'decisions.sample_rate'        => ['float 0..1', 0.0, false, false],
        'decisions.event_sample_rate'  => ['float 0..1', 0.01, false, false],
        'retention.decisions_days'     => ['int 1..365', 30, false, false],
        'retention.aggregates_days'    => ['int 1..3650', 400, false, false],
        'retention.allow_entries_days' => ['int 1..365', 90, false, false],
        'challenge.pass_ttl'           => ['int 60..86400', 1800, false, false],
        'appeals.collect_contact'      => ['bool', false, false, false],
        'appeals.allow_days'           => ['int 1..365', 30, false, false],
        'retention.appeals_days'       => ['int 1..365', 90, false, false],
    ];

    /** Shortest challenge pass, in seconds. */
    public const MIN_PASS_TTL = 60;

    /** Longest challenge pass, in seconds. */
    public const MAX_PASS_TTL = 86400;

    public float $sampleRate;

    public float $eventSampleRate;

    public int $decisionsRetentionDays;

    public int $aggregatesRetentionDays;

    public int $allowEntriesRetentionDays;

    public int $challengePassTtl;

    public int $appealsAllowDays;

    public int $appealsRetentionDays;

    /** @var list<string> retention keys whose value is invalid or unknown: the purge deletes nothing for them */
    public array $refusedRetention;

    /**
     * @param Mode $mode global ceiling: no zone does more than this
     * @param array<string, Mode> $zoneModes per-zone mode overriding the configured one (still under the ceiling)
     * @param float $sampleRate share of `allow` decisions stored as rows (0…1)
     * @param int $challengePassTtl lifetime of a challenge pass in seconds (60…86400, 0.2 S3)
     * @param bool $appealsCollectContact whether the appeal form asks for an optional contact e-mail (0.2 S4)
     * @param int $appealsAllowDays expiry in days of an allow entry created by an approval (1…365; the allowlist's
     *                              `max_days` caps it too)
     * @param int $appealsRetentionDays days appeals are kept (1…365)
     * @param list<string> $refusedRetention retention keys (`retention.*`) whose value could not be used; a number of
     *                                       days out of its range adds its key here
     */
    public function __construct(
        public Mode $mode = Mode::Observe,
        public array $zoneModes = [],
        float $sampleRate = 0.0,
        float $eventSampleRate = 0.01,
        int $decisionsRetentionDays = 30,
        int $aggregatesRetentionDays = 400,
        int $allowEntriesRetentionDays = 90,
        int $challengePassTtl = 1800,
        public bool $appealsCollectContact = false,
        int $appealsAllowDays = 30,
        int $appealsRetentionDays = 90,
        array $refusedRetention = [],
    ) {
        $this->sampleRate                = self::rate($sampleRate);
        $this->eventSampleRate           = self::rate($eventSampleRate);
        $this->decisionsRetentionDays    = max(1, min(365, $decisionsRetentionDays));
        $this->aggregatesRetentionDays   = max(1, min(3650, $aggregatesRetentionDays));
        $this->allowEntriesRetentionDays = max(1, min(365, $allowEntriesRetentionDays));
        $this->challengePassTtl          = max(self::MIN_PASS_TTL, min(self::MAX_PASS_TTL, $challengePassTtl));
        $this->appealsAllowDays          = max(1, min(365, $appealsAllowDays));
        $this->appealsRetentionDays      = max(1, min(365, $appealsRetentionDays));
        foreach ([
            'retention.decisions_days'     => [$decisionsRetentionDays, $this->decisionsRetentionDays],
            'retention.aggregates_days'    => [$aggregatesRetentionDays, $this->aggregatesRetentionDays],
            'retention.allow_entries_days' => [$allowEntriesRetentionDays, $this->allowEntriesRetentionDays],
            'retention.appeals_days'       => [$appealsRetentionDays, $this->appealsRetentionDays],
        ] as $key => [$given, $clamped]) {
            if ($given !== $clamped) {
                $refusedRetention[] = $key;
            }
        }
        $this->refusedRetention = array_values(array_unique($refusedRetention));
    }

    /**
     * The effective value of every declared key, in its text form (`zone_modes` as a JSON object of the overrides).
     *
     * @return array<string, string>
     */
    public function values(): array
    {
        $zones = [];
        foreach ($this->zoneModes as $zone => $mode) {
            $zones[$zone] = $mode->value;
        }
        ksort($zones);

        return [
            'mode'                         => $this->mode->value,
            'zone_modes'                   => $zones === [] ? '{}' : (string) json_encode($zones, JSON_UNESCAPED_SLASHES),
            'decisions.sample_rate'        => self::number($this->sampleRate),
            'decisions.event_sample_rate'  => self::number($this->eventSampleRate),
            'retention.decisions_days'     => (string) $this->decisionsRetentionDays,
            'retention.aggregates_days'    => (string) $this->aggregatesRetentionDays,
            'retention.allow_entries_days' => (string) $this->allowEntriesRetentionDays,
            'challenge.pass_ttl'           => (string) $this->challengePassTtl,
            'appeals.collect_contact'      => $this->appealsCollectContact ? 'true' : 'false',
            'appeals.allow_days'           => (string) $this->appealsAllowDays,
            'retention.appeals_days'       => (string) $this->appealsRetentionDays,
        ];
    }

    /**
     * The mode of a zone: its override or the configured one, never above the global ceiling.
     */
    public function modeOf(string $zoneId, Mode $configured): Mode
    {
        return ($this->zoneModes[$zoneId] ?? $configured)->atMost($this->mode);
    }

    /**
     * A rate as text without trailing zeros (`0.01`, `0`, `1`).
     */
    private static function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    /**
     * Clamps a rate to 0…1 (NaN and infinities become 0).
     */
    private static function rate(float $rate): float
    {
        return is_finite($rate) ? max(0.0, min(1.0, $rate)) : 0.0;
    }
}
