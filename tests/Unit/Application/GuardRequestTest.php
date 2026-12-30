<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Application;

use Nowo\AiGuardBundle\Application\DecisionRecordFactory;
use Nowo\AiGuardBundle\Application\GuardOutcome;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Application\PolicyEvaluator;
use Nowo\AiGuardBundle\Application\Purger;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Application\Sampler;
use Nowo\AiGuardBundle\Domain\Catalog\CatalogSnapshot;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyEnforced;
use Nowo\AiGuardBundle\Domain\Event\AiTrafficClassified;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\Rule;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\CatalogSnapshotProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;
use Nowo\AiGuardBundle\Infrastructure\Support\InstanceTenantPolicy;
use Nowo\AiGuardBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ThrowingConfigProvider;
use Nowo\AiGuardBundle\Tests\Support\InMemoryAllowEntries;
use Nowo\AiGuardBundle\Tests\Support\InMemoryStateStore;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDecisionStore;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AiGuardBundle\Tests\Support\SequenceIds;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\AbstractLogger;
use Random\Engine;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Stringable;
use Symfony\Component\Clock\MockClock;

use function hash_hmac;
use function is_string;
use function strlen;

/**
 * The request-path use case: modes, zones, tenants, events, fail-open / fail-closed, record minimisation, purge.
 */
final class GuardRequestTest extends TestCase
{
    private RecordingDispatcher $events;

    /** @var list<string> */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->events = new RecordingDispatcher();
        $this->logs   = [];
    }

    #[Test]
    public function anEnforcedSpoofIsBlockedWithEvents(): void
    {
        $outcome = $this->guard()->guard(Make::facts('TrainBot', '8.8.8.8', '/kb/a'));
        self::assertInstanceOf(GuardOutcome::class, $outcome);
        self::assertTrue($outcome->decision->blocks());
        self::assertSame('kb', $outcome->zone->id->value);
        self::assertTrue($outcome->record?->storeRow);
        self::assertSame('spoofed_bot', $outcome->record->verdictClass);
        self::assertCount(1, $this->events->of(AiTrafficClassified::class));
        self::assertCount(1, $this->events->of(AiPolicyEnforced::class));
    }

    #[Test]
    public function nothingIsClassifiedWhenOffOrExempt(): void
    {
        self::assertNull($this->guard(new AiGuardSettings(Mode::Off))->guard(Make::facts('TrainBot', '8.8.8.8')));
        self::assertNull($this->guard()->guard(Make::facts('TrainBot', '8.8.8.8', '/health')));
        self::assertNull($this->guard()->guard(Make::facts('TrainBot', '8.8.8.8', '/elsewhere')), 'default zone is off');
        self::assertNull($this->guard(new AiGuardSettings(Mode::Enforce, ['kb' => Mode::Off]))->guard(Make::facts('TrainBot', '8.8.8.8')));
        self::assertSame([], $this->events->events);
    }

    #[Test]
    public function unknownTrafficIsSampledForEvents(): void
    {
        $outcome = $this->guard(new AiGuardSettings(Mode::Enforce, [], 0.0, 1.0))->guard(Make::facts());
        self::assertSame(VerdictClass::Unknown, $outcome?->decision->verdict->class);
        self::assertFalse($outcome->record?->storeRow);
        self::assertCount(1, $this->events->of(AiTrafficClassified::class));
        self::assertCount(0, $this->events->of(AiPolicyEnforced::class));
        $this->guard(new AiGuardSettings(Mode::Enforce, [], 1.0, 0.0))->guard(Make::facts());
        self::assertCount(1, $this->events->of(AiTrafficClassified::class));
    }

    #[Test]
    public function simulationDispatchesNothing(): void
    {
        $outcome = $this->guard()->guard(Make::facts('TrainBot', '8.8.8.8'), true);
        self::assertSame(Action::Block, $outcome?->decision->action);
        self::assertSame([], $this->events->events);
    }

    #[Test]
    public function tenantsGetTheirOverride(): void
    {
        $resolver = new class implements TenantResolverInterface {
            public function resolve(RequestFacts $facts): ?TenantRef
            {
                return $facts->host === 'www.example.com' ? new TenantRef('org-7') : null;
            }
        };
        $policies = new class implements TenantPolicyProviderInterface {
            public function forTenant(TenantRef $tenant, ZoneId $zone): TenantPolicyOverride
            {
                return new TenantPolicyOverride(null, [new Rule(0, new RuleCondition(tenants: [$tenant->value]), Action::Allow)]);
            }
        };
        $outcome = $this->guard(tenants: $resolver, policies: $policies)->guard(Make::facts('TrainBot', '192.0.2.10'));
        self::assertSame(Action::Allow, $outcome?->decision->action);
        self::assertSame(ReasonCode::TenantRule, $outcome->decision->reason);
        self::assertSame('org-7', $outcome->record?->tenant);
    }

    #[Test]
    public function aFailingClassificationFailsOpenOrClosed(): void
    {
        $broken = new class implements CatalogSnapshotProviderInterface {
            public function current(): CatalogSnapshot
            {
                throw new RuntimeException('boom');
            }
        };
        $open = $this->guard(snapshots: $broken)->guard(Make::facts('TrainBot', '8.8.8.8'));
        self::assertSame(Action::Allow, $open?->decision->action);
        self::assertSame(ReasonCode::FailOpen, $open->decision->reason);
        self::assertSame(['ERROR'], $open->decision->verdict->evidence);
        self::assertSame(['error'], $this->logs);
        $closed = $this->guard(snapshots: $broken)->guard(Make::facts('TrainBot', '8.8.8.8', '/closed'));
        self::assertSame(Action::Block, $closed?->decision->action);
        self::assertSame(ReasonCode::FailClosed, $closed->decision->reason);
        $observed = $this->guard(new AiGuardSettings(Mode::Observe), snapshots: $broken)->guard(Make::facts('TrainBot', '8.8.8.8', '/closed'));
        self::assertSame(Action::Log, $observed?->decision->action);
        self::assertSame(Action::Block, $observed->decision->wouldAction);
    }

    #[Test]
    public function hostFailuresNeverChangeTheDecision(): void
    {
        $throwing = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new RuntimeException('listener');
            }
        };
        $blocked = $this->guard(events: $throwing)->guard(Make::facts('TrainBot', '8.8.8.8', '/kb/a'));
        self::assertSame(Action::Block, $blocked?->decision->action, 'a throwing listener does not turn block into allow');
        self::assertNotNull($blocked->record);
        $engine = new class implements Engine {
            public function generate(): string
            {
                throw new RuntimeException('entropy');
            }
        };
        $records  = new DecisionRecordFactory('secret', new Sampler(new Randomizer($engine)));
        $noRecord = $this->guard(new AiGuardSettings(Mode::Enforce, [], 0.5), records: $records)->guard(Make::facts('Mozilla/5.0 human', '8.8.8.8', '/kb/a'));
        self::assertSame(Action::Allow, $noRecord?->decision->action);
        self::assertNull($noRecord->record);
        $config = new class implements AiGuardConfigProviderInterface {
            public function settings(): AiGuardSettings
            {
                throw new RuntimeException('settings store down');
            }
        };
        $fallback = $this->guard(config: $config)->guard(Make::facts('TrainBot', '8.8.8.8', '/kb/a'));
        self::assertSame(Action::Block, $fallback?->decision->action, 'the configured values stay in force');
        self::assertSame(['error', 'error', 'error'], $this->logs);
    }

    #[Test]
    public function recordsAreMinimised(): void
    {
        $factory = new DecisionRecordFactory('secret', new Sampler(new Randomizer(new Mt19937(1))));
        $outcome = $this->guard()->guard(Make::facts('TrainBot/1.0', '192.0.2.10'));
        self::assertNotNull($outcome);
        $record = $factory->build($outcome->decision, Make::facts('TrainBot/1.0', '192.0.2.10'), 0.0);
        $same   = $factory->build($outcome->decision, Make::facts('TrainBot/1.0', '192.0.2.99'), 0.0);
        self::assertSame('202612', $record->keyEpoch);
        self::assertSame($record->ipPrefixHash, $same->ipPrefixHash, 'same /24, same hash');
        self::assertSame(32, strlen($record->ipPrefixHash));
        self::assertNotSame($record->ipPrefixHash, (new DecisionRecordFactory('other', new Sampler()))->build($outcome->decision, Make::facts('TrainBot/1.0', '192.0.2.10'), 0.0)->ipPrefixHash);
        self::assertSame('TrainBot/1.0', $record->uaExcerpt);
        self::assertSame(hash_hmac('sha256', 'ua:TrainBot/1.0', hash_hmac('sha256', 'nowo-ai-guard/ip-prefix/v1/202612', 'secret', true)), $record->uaHash);
        self::assertNotSame($record->uaHash, (new DecisionRecordFactory('other', new Sampler()))->build($outcome->decision, Make::facts('TrainBot/1.0'), 0.0)->uaHash, 'keyed');
        self::assertNull((new DecisionRecordFactory('secret', new Sampler(), false))->build($outcome->decision, Make::facts('TrainBot/1.0'), 0.0)->uaExcerpt);
        $unknown = $this->guard()->guard(Make::facts('Mozilla/5.0 human'));
        self::assertNotNull($unknown);
        self::assertNull($factory->build($unknown->decision, Make::facts('Mozilla/5.0 human'), 0.0)->uaExcerpt);
        self::assertTrue($factory->build($unknown->decision, Make::facts('Mozilla/5.0 human'), 1.0)->storeRow);
        $this->expectException(InvalidValueException::class);
        new DecisionRecordFactory('', new Sampler());
    }

    #[Test]
    public function samplerRates(): void
    {
        $sampler = new Sampler(new Randomizer(new Mt19937(7)));
        self::assertFalse($sampler->hit(0.0));
        self::assertTrue($sampler->hit(1.0));
        $hits = 0;
        for ($i = 0; $i < 2000; ++$i) {
            $hits += $sampler->hit(0.25) ? 1 : 0;
        }
        self::assertGreaterThan(400, $hits);
        self::assertLessThan(600, $hits);
    }

    #[Test]
    public function purgeUsesTheRetentionSettings(): void
    {
        $store  = new RecordingDecisionStore();
        $states = new InMemoryStateStore();
        $counts = (new Purger($store, $states, new StaticConfigProvider(new AiGuardSettings(decisionsRetentionDays: 30, aggregatesRetentionDays: 400)), new MockClock(Make::NOW), 7))->purge();
        self::assertSame(['decisions' => 3, 'aggregates' => 2, 'catalog_states' => 0, 'allow_entries' => 0, 'appeals_expired' => 0, 'appeals' => 0, 'rdns_candidates' => 0, 'rdns_negatives' => 0, 'skipped' => []], $counts);
        self::assertSame(['decisions<2026-11-17', 'aggregates<2025-11-12'], $store->purges);
        self::assertSame(7, $states->trimmedTo);
    }

    #[Test]
    public function aFailingSettingsProviderDeletesNothingByRetention(): void
    {
        $store   = new RecordingDecisionStore();
        $logger  = new RecordingLogger();
        $states  = new InMemoryStateStore();
        $entries = new InMemoryAllowEntries();
        $counts  = (new Purger($store, $states, new ThrowingConfigProvider(), new MockClock(Make::NOW), 7, $entries, new AiGuardSettings(decisionsRetentionDays: 10, aggregatesRetentionDays: 20), $logger))->purge();
        self::assertSame(0, $counts['allow_entries']);
        self::assertSame([], $store->purges, 'a longer stored retention may exist');
        self::assertSame(['retention.decisions_days', 'retention.aggregates_days', 'retention.allow_entries_days', 'retention.appeals_days'], $counts['skipped']);
        self::assertSame(7, $states->trimmedTo, 'what no retention setting decides still runs');
        self::assertContains('error: AI guard settings unavailable; the retention is unknown.', $logger->lines);
        self::assertContains('error: AI guard retention not usable; nothing is deleted for these settings until they are fixed.', $logger->lines);
    }

    /**
     * The use case with the test policy: zone `kb` (enforce: spoofed → block, else allow), zone `closed` (enforce,
     * fail-closed), exempt `/health`, default zone off.
     */
    private function guard(?AiGuardSettings $settings = null, ?CatalogSnapshotProviderInterface $snapshots = null, ?TenantResolverInterface $tenants = null, ?TenantPolicyProviderInterface $policies = null, ?AiGuardConfigProviderInterface $config = null, ?EventDispatcherInterface $events = null, ?DecisionRecordFactory $records = null): GuardRequest
    {
        $kb     = new Zone(new ZoneId('kb'), new ZoneMatcher(['^/kb']), Mode::Enforce, [new Rule(0, new RuleCondition(classes: [VerdictClass::SpoofedBot]), Action::Block)]);
        $closed = new Zone(new ZoneId('closed'), new ZoneMatcher(['^/closed']), Mode::Enforce, [], Action::Allow, 'auto', true);
        $policy = new PolicySet([$kb, $closed], null, [ZoneMatcher::compile('^/health')], new Allowlist([], []));
        $none   = new InstanceTenantPolicy();
        $logs   = &$this->logs;
        $logger = new class($logs) extends AbstractLogger {
            /**
             * @param list<string> $logs
             */
            public function __construct(private array &$logs)
            {
            }

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = is_string($level) ? $level : 'log';
            }
        };
        $snapshot = $snapshots ?? new class implements CatalogSnapshotProviderInterface {
            public function current(): CatalogSnapshot
            {
                return Make::snapshot();
            }
        };
        $clock = new MockClock(Make::NOW);

        return new GuardRequest(
            $policy,
            $config ?? new StaticConfigProvider($settings ?? new AiGuardSettings(Mode::Enforce)),
            $snapshot,
            new RequestClassifier([], $clock),
            new PolicyEvaluator(),
            $tenants ?? $none,
            $policies ?? $none,
            new SequenceIds(),
            $records ?? new DecisionRecordFactory('secret', new Sampler()),
            new Sampler(),
            $events ?? $this->events,
            $clock,
            $logger,
            new AiGuardSettings(Mode::Enforce, [], 0.0, 1.0),
        );
    }
}
