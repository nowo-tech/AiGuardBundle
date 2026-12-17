<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Application;

use Nowo\AiGuardBundle\Application\PolicyEvaluator;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\Rule;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Allowlist, tenant rules, zone rules, safety rules and modes (contract sections 4.4, 9, 10).
 */
final class EvaluatorTest extends TestCase
{
    #[Test]
    public function enforceRunsTheFirstMatchingRule(): void
    {
        $decision = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::SpoofedBot));
        self::assertSame(Action::Block, $decision->action);
        self::assertSame(ReasonCode::ZoneRule, $decision->reason);
        self::assertSame('rule:0', $decision->ruleRef);
        $training = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::VerifiedBot));
        self::assertSame(Action::Block, $training->action);
        self::assertSame('rule:1', $training->ruleRef);
        $default = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::Unknown, null, purpose: Purpose::Unknown, band: Band::Low));
        self::assertSame(Action::Allow, $default->action);
        self::assertSame(ReasonCode::ZoneDefault, $default->reason);
        self::assertSame('default', $default->ruleRef);
    }

    #[Test]
    public function observeOnlyLogsWhatItWouldDo(): void
    {
        $decision = $this->evaluate(Mode::Observe, Make::verdict(VerdictClass::SpoofedBot));
        self::assertSame(Action::Log, $decision->action);
        self::assertSame(Action::Block, $decision->wouldAction);
        self::assertSame(Mode::Observe, $decision->mode);
        $allow = $this->evaluate(Mode::Observe, Make::verdict(VerdictClass::Unknown, null, purpose: Purpose::Unknown, band: Band::Low));
        self::assertSame(Action::Allow, $allow->action);
        $off = $this->evaluate(Mode::Off, Make::verdict(VerdictClass::SpoofedBot));
        self::assertSame(Action::Allow, $off->action);
        self::assertSame(Action::Block, $off->wouldAction);
    }

    #[Test]
    public function dryRunRulesOnlyLog(): void
    {
        $decision = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::DeclaredBot, 'acme.user', purpose: Purpose::UserFetch));
        self::assertSame(Action::Log, $decision->action);
        self::assertSame(Action::Block, $decision->wouldAction);
        self::assertTrue($decision->dryRun);
        self::assertSame('rule:2', $decision->ruleRef);
    }

    #[Test]
    public function theAllowlistComesFirstButNeverForSpoofs(): void
    {
        $list = new Allowlist([], [], [], IpRangeSet::fromStrings(['192.0.2.0/24']));
        $ok   = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::VerifiedBot), $list);
        self::assertSame(Action::Allow, $ok->action);
        self::assertSame(ReasonCode::Allowlisted, $ok->reason);
        self::assertSame('allowlist:cidr', $ok->ruleRef);
        self::assertSame(Action::Block, $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::SpoofedBot), $list)->action);
    }

    #[Test]
    public function evidenceAloneNeverBlocks(): void
    {
        $suspect  = Make::verdict(VerdictClass::SuspectedAutomation, null, band: Band::High);
        $decision = $this->evaluate(Mode::Enforce, $suspect);
        self::assertSame(Action::Log, $decision->action);
        self::assertSame(Action::Log, $decision->wouldAction);
        self::assertSame(ReasonCode::EvidenceDowngrade, $decision->reason);
        $risky = $this->evaluate(Mode::Enforce, $suspect, zone: $this->zone(allowEvidenceBlock: true));
        self::assertSame(Action::Block, $risky->action);
        $signedIn = $this->evaluate(Mode::Enforce, $suspect, facts: Make::facts(authenticated: true), zone: $this->zone(allowEvidenceBlock: true));
        self::assertSame(Action::Log, $signedIn->action);
        self::assertSame(ReasonCode::AuthenticatedDowngrade, $signedIn->reason);
    }

    #[Test]
    public function tenantsChooseWithinTheZoneBounds(): void
    {
        $override = new TenantPolicyOverride(null, [
            new Rule(0, new RuleCondition(classes: [VerdictClass::VerifiedBot]), Action::Block),
            new Rule(1, new RuleCondition(purposes: [Purpose::Training]), Action::Allow),
            new Rule(2, new RuleCondition(classes: [VerdictClass::DeclaredBot]), Action::Log, true),
        ]);
        $zone     = $this->zone(tenantOverridable: [Action::Allow, Action::Log]);
        $verified = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::VerifiedBot), zone: $zone, override: $override);
        self::assertSame(Action::Allow, $verified->action, 'block is not overridable, the next tenant rule allows');
        self::assertSame(ReasonCode::TenantRule, $verified->reason);
        self::assertSame('tenant_rule:1', $verified->ruleRef);
        $spoofed = $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::SpoofedBot), zone: $zone, override: $override);
        self::assertSame(Action::Block, $spoofed->action, 'tenants never touch spoofed bots');
        $lower = new TenantPolicyOverride(Mode::Observe);
        self::assertSame(Action::Log, $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::VerifiedBot), override: $lower)->action);
        self::assertSame(Action::Block, $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::SpoofedBot), override: new TenantPolicyOverride(Mode::Off))->action);
        self::assertSame(Mode::Observe, $this->evaluate(Mode::Observe, Make::verdict(VerdictClass::VerifiedBot), override: new TenantPolicyOverride(Mode::Enforce))->mode);
        $noMatch = new TenantPolicyOverride(null, [new Rule(0, new RuleCondition(classes: [VerdictClass::Unknown]), Action::Allow)]);
        self::assertSame('rule:1', $this->evaluate(Mode::Enforce, Make::verdict(VerdictClass::VerifiedBot), override: $noMatch)->ruleRef);
    }

    /**
     * The evaluation in the test zone.
     */
    private function evaluate(Mode $mode, Verdict $verdict, ?Allowlist $allowlist = null, ?RequestFacts $facts = null, ?Zone $zone = null, ?TenantPolicyOverride $override = null): Decision
    {
        return (new PolicyEvaluator())->evaluate(new DecisionId('0194f1c2-7a3b-7c4d-8e5f-0123456789ab'), $zone ?? $this->zone(), $mode, $verdict, $facts ?? Make::facts(), $allowlist ?? new Allowlist([], []), $override);
    }

    /**
     * The test zone: spoofed → block, training → block, user fetch → block (dry run), suspected → block.
     *
     * @param list<Action> $tenantOverridable
     */
    private function zone(bool $allowEvidenceBlock = false, array $tenantOverridable = [Action::Allow, Action::Log, Action::Block]): Zone
    {
        return new Zone(new ZoneId('kb'), new ZoneMatcher(['^/kb']), Mode::Enforce, [
            new Rule(0, new RuleCondition(classes: [VerdictClass::SpoofedBot]), Action::Block),
            new Rule(1, new RuleCondition(purposes: [Purpose::Training]), Action::Block),
            new Rule(2, new RuleCondition(purposes: [Purpose::UserFetch]), Action::Block, true),
            new Rule(3, new RuleCondition(classes: [VerdictClass::SuspectedAutomation]), Action::Block),
        ], Action::Allow, 'auto', false, $allowEvidenceBlock, $tenantOverridable);
    }
}
