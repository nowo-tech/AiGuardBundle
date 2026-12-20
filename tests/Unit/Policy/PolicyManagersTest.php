<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Policy;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\Policy\PolicyAuditor;
use Nowo\AiGuardBundle\Application\Policy\SettingsManager;
use Nowo\AiGuardBundle\Bridge\AuditKit\AuditKitAuditSink;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Decision\DailyAggregate;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyChanged;
use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Port\AiGuardAuditSinkInterface;
use Nowo\AiGuardBundle\Domain\Port\AllowSnapshotWriterInterface;
use Nowo\AiGuardBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\AiGuardBundle\Infrastructure\Support\ReadOnlySettingsWriter;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ThrowingConfigProvider;
use Nowo\AiGuardBundle\Tests\Support\FixedAggregatesReader;
use Nowo\AiGuardBundle\Tests\Support\InMemoryAllowEntries;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\MemorySettingsWriter;
use Nowo\AiGuardBundle\Tests\Support\RecordingActionLog;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use Nowo\AiGuardBundle\Tests\Support\StaticCatalogData;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function str_repeat;

/**
 * The allowlist and settings managers (0.2 S2): validation, normalisation, duplicates, versioned revoke, audit
 * records with the actor and no value, the snapshot compile and the event after the write, failures that keep the
 * change; settings writes with the stale check, the read-only writer and the 7-day preview; the audit sinks.
 */
final class PolicyManagersTest extends TestCase
{
    private InMemoryAllowEntries $store;

    /** @var list<AuditEntry> */
    private array $audits = [];

    private int $compiles = 0;

    private RecordingDispatcher $events;

    private RecordingLogger $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->store  = new InMemoryAllowEntries();
        $this->events = new RecordingDispatcher();
        $this->logger = new RecordingLogger();
        $this->clock  = new MockClock(Make::NOW, 'UTC');
    }

    #[Test]
    public function entriesAreValidatedNormalisedAndAudited(): void
    {
        $manager = $this->allowlist();
        self::assertSame(30, $manager->maxDays());
        $cidr = $manager->create(AllowEntryKind::Cidr, ' 192.0.2.77/24 ', 'kb', new TenantRef('org-1'), "Partner\ncrawler", 7, new ActorRef('admin'));
        self::assertSame('192.0.2.0/24', $cidr->value);
        self::assertSame('Partner crawler', $cidr->reason);
        self::assertSame('org-1', $cidr->tenant);
        self::assertSame('2026-12-24 10:00:00', $cidr->expiresAt->format('Y-m-d H:i:s'));
        self::assertSame(1, $this->compiles);
        self::assertSame(AuditEntry::ALLOW_ENTRY_CREATE, $this->audits[0]->action);
        self::assertSame('admin', $this->audits[0]->actor);
        self::assertSame(['kind' => 'cidr', 'zone' => 'kb', 'source' => 'manual', 'expires_at' => '2026-12-24T10:00:00Z'], $this->audits[0]->after);
        self::assertCount(1, $this->events->of(AiPolicyChanged::class));

        $prefix = $manager->create(AllowEntryKind::Prefix, '192.0.2.44', null, null, 'Office', 1, new ActorRef('admin'));
        self::assertSame((new AllowPrefixKey(str_repeat('s', 32)))->keyOf('192.0.2.1'), $prefix->value);
        $operator = $manager->create(AllowEntryKind::Operator, 'acme', null, null, 'Vendor', 30, new ActorRef('admin'), AllowEntrySource::Appeal, 'appeal-1');
        self::assertSame('appeal-1', $operator->appealId);
        $v6 = $manager->create(AllowEntryKind::Cidr, '2001:db8::/32', null, null, 'v6', 1, new ActorRef('admin'));
        self::assertSame('2001:db8::/32', $v6->value);

        $this->assertRefused(static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '192.0.2.0/24', 'kb', new TenantRef('org-1'), 'again', 1, new ActorRef('admin')), 'duplicate', null);
        foreach ([
            ['reason', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '198.51.100.0/24', null, null, " \x01 ", 1, new ActorRef('a'))],
            ['reason', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '198.51.100.0/24', null, null, str_repeat('r', 256), 1, new ActorRef('a'))],
            ['expires', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '198.51.100.0/24', null, null, 'r', 0, new ActorRef('a'))],
            ['expires', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '198.51.100.0/24', null, null, 'r', 31, new ActorRef('a'))],
            ['zone', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '198.51.100.0/24', 'nope', null, 'r', 1, new ActorRef('a'))],
            ['value', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '10.0.0.0/7', null, null, 'r', 1, new ActorRef('a'))],
            ['value', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, '2001::/15', null, null, 'r', 1, new ActorRef('a'))],
            ['value', static fn (): AllowEntry => $manager->create(AllowEntryKind::Cidr, 'nonsense', null, null, 'r', 1, new ActorRef('a'))],
            ['value', static fn (): AllowEntry => $manager->create(AllowEntryKind::Prefix, 'nonsense', null, null, 'r', 1, new ActorRef('a'))],
            ['value', static fn (): AllowEntry => $manager->create(AllowEntryKind::Operator, 'unknown', null, null, 'r', 1, new ActorRef('a'))],
        ] as [$field, $call]) {
            $this->assertRefused($call, 'invalid', $field);
        }
    }

    #[Test]
    public function revokeIsVersionedAndAudited(): void
    {
        $manager = $this->allowlist();
        $entry   = $manager->create(AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 'r', 1, new ActorRef('admin'));
        $this->assertRefused(static fn (): AllowEntry => $manager->revoke($entry->id, 2, new ActorRef('admin')), 'stale', null);
        $revoked = $manager->revoke($entry->id, 1, new ActorRef('other'));
        self::assertSame('other', $revoked->revokedBy);
        self::assertSame(AuditEntry::ALLOW_ENTRY_REVOKE, $this->audits[1]->action);
        self::assertSame(['revoked' => true], $this->audits[1]->after);
        $this->assertRefused(static fn (): AllowEntry => $manager->revoke('missing', 1, new ActorRef('admin')), 'not_found', null);
    }

    #[Test]
    public function aFailingSnapshotEventOrSinkKeepsTheChange(): void
    {
        $snapshot = new class implements AllowSnapshotWriterInterface {
            public function compile(): int
            {
                throw new RuntimeException('disk full');
            }
        };
        $events = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new RuntimeException('listener');
            }
        };
        $sink = new class implements AiGuardAuditSinkInterface {
            public function record(AuditEntry $entry): void
            {
                throw new RuntimeException('sink');
            }
        };
        $manager = new AllowlistManager($this->store, $snapshot, new AllowPrefixKey(str_repeat('s', 32)), new StaticCatalogData(Make::entries()), new SequenceIds(), new PolicyAuditor($sink, $this->logger), $events, $this->clock, ['kb'], 30, $this->logger);
        $entry   = $manager->create(AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 'r', 1, new ActorRef('admin'));
        self::assertInstanceOf(AllowEntry::class, $this->store->find($entry->id));
        self::assertContains('error: AI guard audit sink failed; the change is kept.', $this->logger->lines);
        self::assertContains('error: AI guard allowlist snapshot not written; the scheduled compile will retry.', $this->logger->lines);
        self::assertContains('error: AI guard policy event listener failed; the change is kept.', $this->logger->lines);
        $settings = new SettingsManager(new StaticConfigProvider(new AiGuardSettings()), new MemorySettingsWriter(), new FixedAggregatesReader(), new PolicyAuditor($sink), $events, $this->clock, logger: $this->logger);
        $settings->changeSetting('mode', 'enforce', SettingsManager::fingerprint('observe'), new ActorRef('admin'));
        self::assertCount(2, array_keys(array_filter($this->logger->lines, static fn (string $line): bool => $line === 'error: AI guard policy event listener failed; the change is kept.')));
    }

    #[Test]
    public function settingsAreWrittenWithTheStaleCheck(): void
    {
        $writer   = new MemorySettingsWriter();
        $config   = $writer;
        $settings = new SettingsManager($config, $writer, new FixedAggregatesReader(), $this->auditor(), $this->events, $this->clock, new AiGuardSettings(), ['mode' => 'db_then_env']);
        self::assertSame('db_then_env', $settings->source('mode'));
        self::assertSame('env', $settings->source('zone_modes'));
        self::assertTrue($settings->writable('mode'));
        self::assertFalse($settings->writable('unknown'));
        $settings->changeZoneMode('kb', Mode::Enforce, SettingsManager::fingerprint('{}'), Mode::Observe, new ActorRef('admin'));
        self::assertSame('{"kb":"enforce"}', $writer->values['zone_modes']);
        self::assertSame(['zone' => 'kb', 'mode' => 'observe'], $this->audits[0]->before);
        $settings->changeZoneMode('api', Mode::Off, SettingsManager::fingerprint('{"kb":"enforce"}'), Mode::Enforce, new ActorRef('admin'));
        self::assertSame('{"api":"off","kb":"enforce"}', $writer->values['zone_modes']);
        $this->assertSettingRefused(static fn () => $settings->changeZoneMode('kb', Mode::Off, SettingsManager::fingerprint('{}'), Mode::Observe, new ActorRef('admin')), 'stale');
        $settings->changeSetting('mode', 'enforce', SettingsManager::fingerprint('observe'), new ActorRef('admin'));
        self::assertSame(['key' => 'mode', 'value' => 'enforce'], $this->audits[2]->after);
        $this->assertSettingRefused(static fn () => $settings->changeSetting('nope', 'x', 'y', new ActorRef('admin')), 'read_only');
        $readOnly = new SettingsManager($config, new ReadOnlySettingsWriter(), new FixedAggregatesReader(), $this->auditor(), $this->events, $this->clock);
        self::assertFalse($readOnly->writable('mode'));
        $this->assertSettingRefused(static fn () => $readOnly->changeSetting('mode', 'off', SettingsManager::fingerprint('enforce'), new ActorRef('admin')), 'read_only');
        $this->assertSettingRefused(static fn () => (new ReadOnlySettingsWriter())->write('mode', 'off', new ActorRef('admin')), 'read_only');
    }

    #[Test]
    public function aFailingProviderShowsTheConfiguredValues(): void
    {
        $fallback = new AiGuardSettings(Mode::Enforce);
        $settings = new SettingsManager(new ThrowingConfigProvider(), new ReadOnlySettingsWriter(), new FixedAggregatesReader(), $this->auditor(), $this->events, $this->clock, $fallback, [], $this->logger);
        self::assertSame($fallback, $settings->current());
        self::assertContains('error: AI guard settings unavailable; showing the configured values.', $this->logger->lines);
    }

    #[Test]
    public function thePreviewCountsWhatTheZoneWouldHaveDoneInSevenDays(): void
    {
        $reader = new FixedAggregatesReader([
            new DailyAggregate('kb', '', 'declared_bot', 'acme', 'training', 'log', 'block', 3),
            new DailyAggregate('kb', '', 'declared_bot', 'acme', 'training', 'log', 'block', 2),
            new DailyAggregate('kb', '', 'unknown', '', 'unknown', 'allow', 'allow', 10),
            new DailyAggregate('kb', '', 'suspected_automation', '', 'unknown', 'allow', 'challenge', 1),
            new DailyAggregate('api', '', 'declared_bot', 'acme', 'training', 'log', 'block', 9),
        ]);
        $settings = new SettingsManager(new StaticConfigProvider(new AiGuardSettings()), new ReadOnlySettingsWriter(), $reader, $this->auditor(), $this->events, $this->clock);
        self::assertSame(['hits' => 16, 'would' => ['block' => 5, 'challenge' => 1]], $settings->preview('kb'));
        self::assertSame(['2026-12-11', '2026-12-17'], $reader->days);
    }

    #[Test]
    public function theAuditSinksWriteTheEntry(): void
    {
        $entry = new AuditEntry(AuditEntry::ZONE_MODE_CHANGE, 'admin', 'kb', 'org-1', [], ['mode' => 'enforce']);
        (new PsrLogAuditSink($this->logger, 'info'))->record($entry);
        (new PsrLogAuditSink())->record($entry);
        self::assertSame(['info: AI guard policy audit: {action} by {actor}.'], $this->logger->lines);
        $log = new RecordingActionLog();
        (new AuditKitAuditSink($log))->record($entry);
        self::assertSame('ai_guard.zone_mode.change', $log->records[0]['action']);
        self::assertSame('org-1', $log->records[0]['scope']);
        self::assertSame('admin', $log->records[0]['context']['actor']);
    }

    private function allowlist(): AllowlistManager
    {
        $snapshot = new class($this) implements AllowSnapshotWriterInterface {
            public function __construct(private readonly PolicyManagersTest $test)
            {
            }

            public function compile(): int
            {
                return $this->test->compiled();
            }
        };

        return new AllowlistManager($this->store, $snapshot, new AllowPrefixKey(str_repeat('s', 32)), new StaticCatalogData(Make::entries()), new SequenceIds(), $this->auditor(), $this->events, $this->clock, ['kb', 'api'], 30, $this->logger);
    }

    /**
     * Counts a compile (snapshot double).
     */
    public function compiled(): int
    {
        return ++$this->compiles;
    }

    /**
     * Records an audit entry (sink double).
     */
    public function audited(AuditEntry $entry): void
    {
        $this->audits[] = $entry;
    }

    private function auditor(): PolicyAuditor
    {
        $sink = new class($this) implements AiGuardAuditSinkInterface {
            public function __construct(private readonly PolicyManagersTest $test)
            {
            }

            public function record(AuditEntry $entry): void
            {
                $this->test->audited($entry);
            }
        };

        return new PolicyAuditor($sink);
    }

    private function assertRefused(callable $call, string $reason, ?string $field): void
    {
        try {
            $call();
            self::fail('refused expected');
        } catch (AllowEntryException $exception) {
            self::assertSame([$reason, $field], [$exception->reason, $exception->field]);
        }
    }

    private function assertSettingRefused(callable $call, string $reason): void
    {
        try {
            $call();
            self::fail('refused expected');
        } catch (SettingException $exception) {
            self::assertSame($reason, $exception->reason);
        }
    }
}
