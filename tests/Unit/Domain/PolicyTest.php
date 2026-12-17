<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Domain;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Zones, matchers, rule conditions, allowlist and the policy set.
 */
final class PolicyTest extends TestCase
{
    #[Test]
    public function allowlistRefusesVeryBroadNetworks(): void
    {
        new Allowlist(cidrs: IpRangeSet::fromStrings(['10.0.0.0/8', '2001:db8::/16']));
        foreach (['10.0.0.0/7', '2000::/15'] as $cidr) {
            try {
                new Allowlist(cidrs: IpRangeSet::fromStrings([$cidr]));
                self::fail($cidr);
            } catch (InvalidValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function matchersSelectByPathRouteOrHost(): void
    {
        $matcher = new ZoneMatcher(['^/kb(/|$)', '^/share/#x'], ['dashboard_*'], ['*.docs.example.com']);
        self::assertTrue($matcher->matches('/kb', null, 'x'));
        self::assertTrue($matcher->matches('/share/#x', null, 'x'));
        self::assertFalse($matcher->matches('/kbx', null, 'x'));
        self::assertTrue($matcher->matches('/app', 'dashboard_home', 'x'));
        self::assertFalse($matcher->matches('/app', 'admin_dashboard_home', 'x'));
        self::assertTrue($matcher->matches('/app', null, 'EU.Docs.Example.com'));
        self::assertFalse($matcher->matches('/app', null, 'docs.example.com'));
        self::assertFalse((new ZoneMatcher())->matches('/', 'r', 'h'));
        $this->expectException(InvalidValueException::class);
        ZoneMatcher::compile('(');
    }

    #[Test]
    public function scoringIsChecked(): void
    {
        self::assertSame(0.05, (new Scoring())->prior);
        foreach ([[0.0, 0.5, 0.9], [1.0, 0.5, 0.9], [0.1, 0.0, 0.9], [0.1, 0.5, 1.1], [0.1, 0.9, 0.5]] as [$prior, $medium, $high]) {
            try {
                new Scoring($prior, $medium, $high);
                self::fail('accepted');
            } catch (InvalidValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function conditionsNeedEveryCriterion(): void
    {
        $verdict = Make::verdict(VerdictClass::VerifiedBot);
        $facts   = Make::facts(tenant: 't1');
        self::assertTrue((new RuleCondition())->matches($verdict, $facts));
        self::assertTrue((new RuleCondition([VerdictClass::VerifiedBot], [Purpose::Training], ['acme'], ['ai'], ['acme.trainbot'], true, [Band::High], false, ['GET'], ['t1']))->matches($verdict, $facts));
        $misses = [
            new RuleCondition(classes: [VerdictClass::SpoofedBot]),
            new RuleCondition(purposes: [Purpose::Search]),
            new RuleCondition(operators: ['other']),
            new RuleCondition(operatorGroups: ['search_engine']),
            new RuleCondition(entries: ['acme.user']),
            new RuleCondition(verified: false),
            new RuleCondition(bands: [Band::Low]),
            new RuleCondition(authenticated: true),
            new RuleCondition(methods: ['POST']),
            new RuleCondition(tenants: ['t2']),
        ];
        foreach ($misses as $index => $condition) {
            self::assertFalse($condition->matches($verdict, $facts), 'criterion ' . $index);
        }
        self::assertFalse((new RuleCondition(tenants: ['t1']))->matches($verdict, Make::facts()));
    }

    #[Test]
    public function allowlistNeverCoversSpoofedBots(): void
    {
        $list = new Allowlist(['other'], ['search_engine'], [Purpose::Archive], IpRangeSet::fromStrings(['10.0.0.0/8']));
        self::assertNull($list->match(Make::verdict(VerdictClass::SpoofedBot), '10.1.1.1'));
        self::assertSame('cidr', $list->match(Make::verdict(VerdictClass::Unknown, null), '10.1.1.1'));
        self::assertNull($list->match(Make::verdict(VerdictClass::DeclaredBot, 'finder.searchbot', 'finder', 'search_engine', Purpose::Search), '1.1.1.1'));
        self::assertSame('operator_group', $list->match(Make::verdict(VerdictClass::VerifiedBot, 'finder.searchbot', 'finder', 'search_engine', Purpose::Search), '1.1.1.1'));
        self::assertSame('operator', $list->match(Make::verdict(VerdictClass::VerifiedBot, 'other.bot', 'other'), '1.1.1.1'));
        self::assertSame('purpose', $list->match(Make::verdict(VerdictClass::VerifiedBot, 'acme.trainbot', 'acme', 'ai', Purpose::Archive), '1.1.1.1'));
        self::assertNull($list->match(Make::verdict(VerdictClass::VerifiedBot), '1.1.1.1'));
        self::assertNull((new Allowlist())->match(Make::verdict(VerdictClass::Unknown, null), '1.1.1.1'));
    }

    #[Test]
    public function policySetPicksTheZone(): void
    {
        $kb     = new Zone(new ZoneId('kb'), new ZoneMatcher(['^/kb']));
        $app    = new Zone(new ZoneId('app'), new ZoneMatcher([], ['app_*']), Mode::Enforce);
        $policy = new PolicySet([$kb, $app], null, [ZoneMatcher::compile('^/assets/')], new Allowlist(), ['App\Controller\Docs' => 'kb', 'App\Controller\Api::list' => 'app', 'App\Controller\Gone' => 'missing']);
        self::assertTrue($policy->isExempt('/assets/app.css'));
        self::assertFalse($policy->isExempt('/kb'));
        self::assertSame('kb', $policy->zoneFor('/kb/a', null, 'h', null)->id->value);
        self::assertSame('app', $policy->zoneFor('/x', 'app_home', 'h', 'App\Controller\Other::x')->id->value);
        self::assertSame('kb', $policy->zoneFor('/x', null, 'h', 'App\Controller\Docs::show')->id->value);
        self::assertSame('app', $policy->zoneFor('/kb', null, 'h', 'App\Controller\Api::list')->id->value);
        self::assertSame('default', $policy->zoneFor('/kb', null, 'h', 'App\Controller\Gone')->id->value);
        self::assertSame(Mode::Off, $policy->zoneFor('/other', null, 'h', null)->mode);
        $custom = new Zone(new ZoneId('default'), new ZoneMatcher(), Mode::Observe);
        self::assertSame($custom, (new PolicySet([], $custom, [], new Allowlist()))->zoneFor('/', null, 'h', null));
    }

    #[Test]
    public function zonesAndOverrides(): void
    {
        $zone = new Zone(new ZoneId('kb'), new ZoneMatcher(), Mode::Observe, [], Action::Log, 'json', true, true, [Action::Allow]);
        $copy = $zone->withMode(Mode::Enforce);
        self::assertSame(Mode::Enforce, $copy->mode);
        self::assertSame('json', $copy->response);
        self::assertSame([Action::Allow], $copy->tenantOverridable);
        self::assertTrue($copy->failClosed);
        $override = new TenantPolicyOverride(Mode::Off);
        self::assertSame([], $override->rules);
    }
}
