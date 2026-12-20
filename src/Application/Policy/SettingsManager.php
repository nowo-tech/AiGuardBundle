<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Policy;

use DateInterval;
use DateTimeZone;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyChanged;
use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\AiGuardSettingsWriterInterface;
use Nowo\AiGuardBundle\Domain\Port\DecisionReaderInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_key_exists;
use function hash;
use function hash_equals;
use function json_encode;
use function ksort;

use const JSON_UNESCAPED_SLASHES;

/**
 * Reads and changes the runtime settings (0.2 S2): the zone mode switch and the settings page. Writes go through the
 * settings writer (read-only without one, Q-AG2-10); every form carries the fingerprint of the value it showed, so a
 * change made meanwhile is refused instead of being overwritten. Each change is audited with the actor and announced
 * with `AiPolicyChanged`. Also the 7-day "would" preview of a zone. Stateless.
 */
final readonly class SettingsManager
{
    /**
     * @param array<string, string> $sources where each declared key is served from (`env`, `db`, `db_then_env`, `host`)
     */
    public function __construct(
        private AiGuardConfigProviderInterface $config,
        private AiGuardSettingsWriterInterface $writer,
        private DecisionReaderInterface $decisions,
        private PolicyAuditor $auditor,
        private EventDispatcherInterface $events,
        private ClockInterface $clock,
        private AiGuardSettings $fallback = new AiGuardSettings(),
        private array $sources = [],
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The settings in force (the configured values when the provider fails).
     */
    public function current(): AiGuardSettings
    {
        try {
            return $this->config->settings();
        } catch (Throwable $exception) {
            $this->logger->error('AI guard settings unavailable; showing the configured values.', ['exception' => $exception::class]);

            return $this->fallback;
        }
    }

    /**
     * Where a key is served from.
     */
    public function source(string $key): string
    {
        return $this->sources[$key] ?? 'env';
    }

    /**
     * Whether a key can be changed here.
     */
    public function writable(string $key): bool
    {
        return array_key_exists($key, AiGuardSettings::DECLARED) && $this->writer->writable($key);
    }

    /**
     * The fingerprint of a value as shown (the stale check of the forms).
     */
    public static function fingerprint(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * Switches one zone's mode (the `zone_modes` override map).
     *
     * @param string $expected the fingerprint of `zone_modes` the form showed
     *
     * @throws SettingException read-only, stale or refused
     */
    public function changeZoneMode(string $zone, Mode $mode, string $expected, Mode $configured, ActorRef $actor): void
    {
        $settings = $this->current();
        $values   = $settings->values();
        $this->assertWritable('zone_modes', $values['zone_modes'], $expected);
        $map = [];
        foreach ($settings->zoneModes as $id => $current) {
            $map[$id] = $current->value;
        }
        $before     = $settings->zoneModes[$zone] ?? $configured;
        $map[$zone] = $mode->value;
        ksort($map);
        $this->writer->write('zone_modes', (string) json_encode($map, JSON_UNESCAPED_SLASHES), $actor);
        $this->changed(new AuditEntry(AuditEntry::ZONE_MODE_CHANGE, $actor->id, $zone, null, ['zone' => $zone, 'mode' => $before->value], ['zone' => $zone, 'mode' => $mode->value]), $zone, ['mode' => $mode->value]);
    }

    /**
     * Changes one declared setting (its text form).
     *
     * @throws SettingException read-only, stale or refused
     */
    public function changeSetting(string $key, string $value, string $expected, ActorRef $actor): void
    {
        $values = $this->current()->values();
        if (!array_key_exists($key, $values)) {
            throw SettingException::readOnly($key);
        }
        $this->assertWritable($key, $values[$key], $expected);
        $this->writer->write($key, $value, $actor);
        $after = $this->current()->values()[$key];
        $this->changed(new AuditEntry(AuditEntry::SETTING_CHANGE, $actor->id, $key, null, ['key' => $key, 'value' => $values[$key]], ['key' => $key, 'value' => $after]), $key, ['value' => $after]);
    }

    /**
     * The 7-day "would" preview of a zone (today included): total hits and, per would-action, the hits whose
     * would-action was not the action taken (what enforcing would have changed).
     *
     * @return array{hits: int, would: array<string, int>}
     */
    public function preview(string $zone): array
    {
        $now   = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $hits  = 0;
        $would = [];
        foreach ($this->decisions->aggregates($now->sub(new DateInterval('P6D'))->format('Y-m-d'), $now->format('Y-m-d')) as $aggregate) {
            if ($aggregate->zone !== $zone) {
                continue;
            }
            $hits += $aggregate->hits;
            if ($aggregate->wouldAction !== $aggregate->action) {
                $would[$aggregate->wouldAction] = ($would[$aggregate->wouldAction] ?? 0) + $aggregate->hits;
            }
        }
        ksort($would);

        return ['hits' => $hits, 'would' => $would];
    }

    /**
     * Refuses a read-only key or a value that changed since it was shown.
     *
     * @throws SettingException
     */
    private function assertWritable(string $key, string $current, string $expected): void
    {
        if (!$this->writable($key)) {
            throw SettingException::readOnly($key);
        }
        if (!hash_equals(self::fingerprint($current), $expected)) {
            throw SettingException::stale($key);
        }
    }

    /**
     * Audit and event after the write.
     *
     * @param array<string, scalar|null> $codes
     */
    private function changed(AuditEntry $audit, string $recordId, array $codes): void
    {
        $this->auditor->record($audit);
        try {
            $this->events->dispatch(new AiPolicyChanged($audit->action, $recordId, $codes));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard policy event listener failed; the change is kept.', ['exception' => $exception::class]);
        }
    }
}
