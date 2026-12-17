<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\RequestClassifier;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Signal;
use Nowo\AiGuardBundle\Domain\Model\SignalKind;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Domain\Port\DetectorInterface;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Identity resolution and evidence scoring (contract section 4.2 / 4.3).
 */
final class ClassifierTest extends TestCase
{
    #[Test]
    public function aTokenInsideTheRangesIsVerified(): void
    {
        $verdict = $this->classifier()->classify(Make::facts('Mozilla/5.0; TrainBot/1.0', '192.0.2.10'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::VerifiedBot, $verdict->class);
        self::assertSame('acme.trainbot', $verdict->entryId);
        self::assertSame('acme', $verdict->operatorId);
        self::assertSame('ai', $verdict->operatorGroup);
        self::assertSame(['UA_TOKEN:acme.trainbot', 'IP_RANGE:acme.trainbot'], $verdict->evidence);
        self::assertSame('test+1', $verdict->catalogVersion);
    }

    #[Test]
    public function aTokenOutsideFreshRangesIsSpoofed(): void
    {
        $verdict = $this->classifier()->classify(Make::facts('TrainBot', '8.8.8.8'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::SpoofedBot, $verdict->class);
        self::assertContains('IP_OUTSIDE_PUBLISHED:acme.trainbot', $verdict->evidence);
    }

    #[Test]
    public function anExtraTokenWithoutRangesCannotHideASpoof(): void
    {
        foreach (['Acme-User/1.0 TrainBot/1.0', 'TrainBot/1.0 Acme-User/1.0'] as $agent) {
            $verdict = $this->classifier()->classify(Make::facts($agent, '8.8.8.8'), Make::snapshot(), new Scoring());
            self::assertSame(VerdictClass::SpoofedBot, $verdict->class, $agent);
            self::assertSame('acme.trainbot', $verdict->entryId, $agent);
        }
        $mapped = $this->classifier()->classify(Make::facts('TrainBot', '::ffff:192.0.2.10'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::VerifiedBot, $mapped->class, 'IPv4-mapped address');
    }

    #[Test]
    public function staleRangesCannotProveASpoof(): void
    {
        $snapshot = Make::snapshot(Make::ranges(new DateTimeImmutable('2026-11-01')));
        $verdict  = $this->classifier()->classify(Make::facts('TrainBot', '8.8.8.8'), $snapshot, new Scoring());
        self::assertSame(VerdictClass::DeclaredBot, $verdict->class);
        self::assertContains('RANGES_STALE:acme.trainbot', $verdict->evidence);
        $inside = $this->classifier()->classify(Make::facts('TrainBot', '192.0.2.9'), $snapshot, new Scoring());
        self::assertSame(VerdictClass::VerifiedBot, $inside->class);
    }

    #[Test]
    public function unverifiableClaimsAreDeclared(): void
    {
        $classifier = $this->classifier();
        self::assertSame(VerdictClass::DeclaredBot, $classifier->classify(Make::facts('Acme-User/1.0', '8.8.8.8'), Make::snapshot(), new Scoring())->class);
        self::assertSame(VerdictClass::DeclaredBot, $classifier->classify(Make::facts('Scraper-X', '8.8.8.8'), Make::snapshot(), new Scoring())->class);
        self::assertSame(VerdictClass::DeclaredBot, $classifier->classify(Make::facts('TrainBot', '8.8.8.8'), Make::snapshot([]), new Scoring())->class);
        $noIp = $classifier->classify(Make::facts('TrainBot', ''), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::DeclaredBot, $noIp->class);
        self::assertContains('IP_UNKNOWN', $noIp->evidence);
    }

    #[Test]
    public function aSecondEntryOfTheSameOperatorCanVerify(): void
    {
        $verdict = $this->classifier()->classify(Make::facts('Acme-User TrainBot', '192.0.2.10'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::VerifiedBot, $verdict->class);
        self::assertSame('acme.trainbot', $verdict->entryId);
    }

    #[Test]
    public function tokensOfTwoOperatorsAreEvidence(): void
    {
        $verdict = $this->classifier()->classify(Make::facts('TrainBot SearchBot', '192.0.2.10'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::SuspectedAutomation, $verdict->class);
        self::assertSame(['UA_CONFLICT'], $verdict->evidence);
        self::assertNull($verdict->entryId);
    }

    #[Test]
    public function agentRangesAttributeWithoutAToken(): void
    {
        $verdict = $this->classifier()->classify(Make::facts('Mozilla/5.0', '203.0.113.7'), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::AttributedAgent, $verdict->class);
        self::assertSame(Band::Medium, $verdict->confidence->band);
    }

    #[Test]
    public function evidenceIsScoredPerGroup(): void
    {
        $detector = new class implements DetectorInterface {
            public function detect(RequestFacts $facts): array
            {
                return [
                    new Signal('host', SignalKind::Evidence, 'NO_ACCEPT_LANGUAGE', null, 2.0, 'headers'),
                    new Signal('host', SignalKind::Evidence, 'NO_SEC_FETCH', null, 2.5, 'headers'),
                    new Signal('host', SignalKind::Evidence, 'HEADLESS', null, 1.5),
                    new Signal('host', SignalKind::Claim, 'IGNORED', null, 3.0),
                ];
            }
        };
        $verdict = $this->classifier([$detector])->classify(Make::facts(), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::SuspectedAutomation, $verdict->class);
        self::assertSame(Band::Medium, $verdict->confidence->band);
        self::assertSame(['NO_SEC_FETCH', 'NO_ACCEPT_LANGUAGE', 'HEADLESS'], $verdict->evidence);
        $quiet = $this->classifier([$detector], ['NO_SEC_FETCH' => -3.0, 'HEADLESS' => 0.0, 'NO_ACCEPT_LANGUAGE' => 9.0])->classify(Make::facts(), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::SuspectedAutomation, $quiet->class);
        $none = $this->classifier()->classify(Make::facts(), Make::snapshot(), new Scoring());
        self::assertSame(VerdictClass::Unknown, $none->class);
        self::assertSame(Band::Low, $none->confidence->band);
        self::assertEqualsWithDelta(0.05, $none->confidence->score, 0.0001);
    }

    /**
     * A classifier at {@see Make::NOW}.
     *
     * @param list<DetectorInterface> $detectors
     * @param array<string, float> $weights
     */
    private function classifier(array $detectors = [], array $weights = []): RequestClassifier
    {
        return new RequestClassifier($detectors, new MockClock(Make::NOW), 1_209_600, $weights);
    }
}
