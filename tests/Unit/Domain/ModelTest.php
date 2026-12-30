<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Domain;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogSyncFailed;
use Nowo\AiGuardBundle\Domain\Event\AiCatalogUpdated;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyEnforced;
use Nowo\AiGuardBundle\Domain\Event\AiTrafficClassified;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Confidence;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\Signal;
use Nowo\AiGuardBundle\Domain\Model\SignalKind;
use Nowo\AiGuardBundle\Domain\Model\Stage;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function strlen;

use const INF;
use const NAN;

/**
 * Value objects, enums, events and exceptions of the domain.
 */
final class ModelTest extends TestCase
{
    #[Test]
    public function enums(): void
    {
        self::assertTrue(VerdictClass::VerifiedBot->isVerified());
        self::assertTrue(VerdictClass::VerifiedAgent->isVerified());
        self::assertFalse(VerdictClass::DeclaredBot->isVerified());
        self::assertTrue(VerdictClass::SuspectedAutomation->isEvidenceOnly());
        self::assertFalse(VerdictClass::SpoofedBot->isEvidenceOnly());
        self::assertSame(Band::High, Band::of(0.9, 0.5, 0.85));
        self::assertSame(Band::Medium, Band::of(0.5, 0.5, 0.85));
        self::assertSame(Band::Low, Band::of(0.49, 0.5, 0.85));
        self::assertSame(Mode::Observe, Mode::Enforce->atMost(Mode::Observe));
        self::assertSame(Mode::Off, Mode::Off->atMost(Mode::Enforce));
        self::assertSame(Mode::Off, Mode::Observe->atMost(Mode::Off));
        self::assertSame(Mode::Enforce, Mode::Enforce->atMost(Mode::Enforce));
        self::assertTrue(Action::Block->interrupts());
        self::assertTrue(Action::Challenge->interrupts());
        self::assertTrue(Action::Throttle->interrupts());
        self::assertFalse(Action::Log->interrupts());
        self::assertFalse(Action::Flag->interrupts());
        self::assertSame(ReasonCode::FailOpen, ReasonCode::from('fail_open'), 'the stored reason code maps back to its case');
    }

    #[Test]
    public function signals(): void
    {
        $signal = new Signal('host_probe', SignalKind::Evidence, 'NO_ACCEPT_LANGUAGE', null, 9.0);
        self::assertSame(3.0, $signal->weight);
        self::assertSame('NO_ACCEPT_LANGUAGE', $signal->groupKey());
        self::assertSame(-3.0, (new Signal('x', SignalKind::Evidence, 'A', null, -7.0))->weight);
        self::assertSame('headers', (new Signal('x:1.0', SignalKind::Claim, 'UA_TOKEN:acme.bot', 'acme.bot', 1.0, 'headers'))->groupKey());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badSignals(): iterable
    {
        yield 'detector' => ['Bad Detector', 'CODE'];
        yield 'code' => ['detector', 'lower'];
    }

    #[Test]
    #[DataProvider('badSignals')]
    public function badSignalsAreRefused(string $detector, string $code): void
    {
        $this->expectException(InvalidValueException::class);
        new Signal($detector, SignalKind::Evidence, $code);
    }

    #[Test]
    public function confidence(): void
    {
        self::assertSame(1.0, Confidence::certain()->score);
        self::assertSame(Band::High, Confidence::certain()->band);
        foreach ([-0.1, 1.1, NAN, INF] as $bad) {
            try {
                new Confidence($bad, Band::Low);
                self::fail('accepted ' . $bad);
            } catch (InvalidValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function identifiers(): void
    {
        self::assertSame('kb', (string) new ZoneId('kb'));
        $tenant = new TenantRef('org-1');
        self::assertTrue($tenant->equals(new TenantRef('org-1')));
        self::assertFalse($tenant->equals(new TenantRef('ORG-1')));
        $id = new DecisionId('0194F1C2-7A3B-7C4D-8E5F-0123456789AB');
        self::assertSame('0194f1c2-7a3b-7c4d-8e5f-0123456789ab', $id->value);
        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{10}$/D', $id->reference());
        self::assertSame($id->reference(), (new DecisionId($id->value))->reference());
        self::assertNotSame($id->reference(), (new DecisionId('0194f1c2-7a3b-7c4d-8e5f-0123456789ac'))->reference());
        foreach ([static fn (): ZoneId => new ZoneId('Bad'), static fn (): TenantRef => new TenantRef('with space'), static fn (): TenantRef => new TenantRef(''), static fn (): DecisionId => new DecisionId('nope')] as $bad) {
            try {
                $bad();
                self::fail('accepted');
            } catch (InvalidValueException $exception) {
                self::assertStringStartsWith('Invalid ', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function requestFacts(): void
    {
        $facts = Make::facts(str_repeat('é', 400), 'not-an-ip', '/x', null, null, false, null, 'post', ['accept' => 'text/html']);
        self::assertSame('POST', $facts->method);
        self::assertSame('', $facts->clientIp);
        self::assertSame(512, strlen($facts->userAgent));
        self::assertSame('www.example.com', $facts->host);
        self::assertSame('text/html', $facts->header('Accept'));
        self::assertSame('', $facts->header('From'));
        $tenant = $facts->withTenant(new TenantRef('t1'));
        self::assertSame('t1', $tenant->tenant?->value);
        self::assertSame($facts->path, $tenant->path);
        self::assertSame('corr-1', $tenant->correlationId);
    }

    #[Test]
    public function verdictsAndDecisions(): void
    {
        $verdict = new Verdict(VerdictClass::Unknown, null, null, null, Purpose::Unknown, new Confidence(0.0, Band::Low), array_fill(0, 20, 'X'), Stage::Edge, 'v', new DateTimeImmutable());
        self::assertCount(16, $verdict->evidence);
        self::assertFalse($verdict->isVerified());
        $id       = new DecisionId('0194f1c2-7a3b-7c4d-8e5f-0123456789ab');
        $allow    = new Decision($id, new ZoneId('kb'), $verdict, Mode::Observe, Action::Allow, Action::Allow, ReasonCode::ZoneDefault, 'default');
        $observed = new Decision($id, new ZoneId('kb'), $verdict, Mode::Observe, Action::Log, Action::Block, ReasonCode::ZoneRule, 'rule:0');
        $blocked  = new Decision($id, new ZoneId('kb'), $verdict, Mode::Enforce, Action::Block, Action::Block, ReasonCode::ZoneRule, 'rule:0');
        self::assertFalse($allow->isNotable());
        self::assertFalse($allow->blocks());
        self::assertTrue($observed->isNotable());
        self::assertFalse($observed->blocks());
        self::assertTrue($blocked->blocks());
        self::assertFalse($blocked->dryRun);
    }

    #[Test]
    public function settingsAreClamped(): void
    {
        $settings = new AiGuardSettings(Mode::Observe, ['kb' => Mode::Enforce, 'app' => Mode::Off], 5.0, NAN, 0, 99999);
        self::assertSame(1.0, $settings->sampleRate);
        self::assertSame(0.0, $settings->eventSampleRate);
        self::assertSame(1, $settings->decisionsRetentionDays);
        self::assertSame(3650, $settings->aggregatesRetentionDays);
        self::assertSame(['retention.decisions_days', 'retention.aggregates_days'], $settings->refusedRetention, 'out of range: the purge deletes nothing');
        self::assertSame([], (new AiGuardSettings())->refusedRetention);
        self::assertSame(Mode::Observe, $settings->modeOf('kb', Mode::Off));
        self::assertSame(Mode::Off, $settings->modeOf('app', Mode::Enforce));
        self::assertSame(Mode::Observe, $settings->modeOf('other', Mode::Enforce));
        self::assertSame(0.0, (new AiGuardSettings(sampleRate: -1.0))->sampleRate);
        self::assertSame(365, (new AiGuardSettings(decisionsRetentionDays: 9999))->decisionsRetentionDays);
        self::assertArrayHasKey('mode', AiGuardSettings::DECLARED);
    }

    #[Test]
    public function eventsCarryIdsAndCodes(): void
    {
        $id         = new DecisionId('0194f1c2-7a3b-7c4d-8e5f-0123456789ab');
        $classified = new AiTrafficClassified($id, new ZoneId('kb'), VerdictClass::VerifiedBot, 'acme.trainbot', 'acme', Purpose::Training, Band::High, Action::Allow, 'v');
        $enforced   = new AiPolicyEnforced($id, new ZoneId('kb'), Mode::Enforce, Action::Block, Action::Block, ReasonCode::ZoneRule, 'rule:0');
        $updated    = new AiCatalogUpdated('v', ['https://a'], []);
        $failed     = new AiCatalogSyncFailed('https://a', 'RANGES_EMPTY');
        self::assertSame('acme.trainbot', $classified->entryId);
        self::assertSame('rule:0', $enforced->ruleRef);
        self::assertSame(['https://a'], $updated->updatedSources);
        self::assertSame('RANGES_EMPTY', $failed->errorCode);
    }

    #[Test]
    public function catalogExceptionsKeepTheirCode(): void
    {
        $previous  = new RuntimeException('x');
        $exception = new CatalogException('RANGES_EMPTY', 'Empty.', $previous);
        self::assertSame('RANGES_EMPTY', $exception->errorCode());
        self::assertSame($previous, $exception->getPrevious());
        self::assertSame('Invalid thing.', InvalidValueException::of('thing')->getMessage());
    }

    #[Test]
    public function decisionRecordsRoundTrip(): void
    {
        $record = self::record();
        self::assertSame('2026-12-17', $record->day());
        $copy = DecisionRecord::fromArray($record->toArray());
        self::assertEquals($record, $copy);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badRecords(): iterable
    {
        $good = self::record()->toArray();
        yield 'missing string' => [['id' => null] + $good];
        yield 'nullable not string' => [['tenant' => 5] + $good];
        yield 'evidence not list' => [['evidence' => ['a' => 'b']] + $good];
        yield 'evidence item' => [['evidence' => [1]] + $good];
        yield 'store row' => [['store_row' => 'yes'] + $good];
        yield 'date' => [['created_at' => 'yesterday'] + $good];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[Test]
    #[DataProvider('badRecords')]
    public function badRecordsAreRefused(array $data): void
    {
        $this->expectException(InvalidValueException::class);
        DecisionRecord::fromArray($data);
    }

    /**
     * A record.
     */
    private static function record(): DecisionRecord
    {
        return new DecisionRecord('0194f1c2-7a3b-7c4d-8e5f-0123456789ab', new DateTimeImmutable('2026-12-17T23:30:00.123456+00:00'), 'kb', 't1', 'verified_bot', 'acme.trainbot', 'acme', 'training', 'high', 'log', 'block', 'zone_rule', 'rule:0', ['UA_TOKEN:acme.trainbot'], str_repeat('a', 32), '202612', str_repeat('b', 64), 'TrainBot/1.0', 'kb_page', 'corr-1', 'test+1', true);
    }
}
