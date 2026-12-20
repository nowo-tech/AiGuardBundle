<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Policy;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Application\PolicyEvaluator;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntry;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryFilter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntrySource;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryStatus;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshot;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Audit\AuditEntry;
use Nowo\AiGuardBundle\Domain\Exception\SettingException;
use Nowo\AiGuardBundle\Domain\Exception\SnapshotException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Tests\Support\Make;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function str_repeat;
use function strlen;

/**
 * Database allow entries (0.2 S2): entry state and key, filter, snapshot matching (prefix, network, operator; never a
 * spoofed claim; zone, tenant and expiry scope), the prefix key, audit entries, exceptions and the evaluator.
 */
final class AllowDomainTest extends TestCase
{
    #[Test]
    public function anEntryIsActiveUntilItExpiresOrIsRevoked(): void
    {
        $now   = new DateTimeImmutable('2026-12-17 10:00:00');
        $entry = self::entry(AllowEntryKind::Cidr, '192.0.2.0/24', 'kb', 'org-1');
        self::assertSame(AllowEntryStatus::Active, $entry->status($now));
        self::assertSame(AllowEntryStatus::Expired, $entry->status(new DateTimeImmutable('2026-12-27 10:00:00')));
        $revoked = new AllowEntry('e1', AllowEntryKind::Cidr, '192.0.2.0/24', 'kb', 'org-1', 'r', AllowEntrySource::Manual, null, 'admin', $now, $entry->expiresAt, $now, 'admin', 2);
        self::assertSame(AllowEntryStatus::Revoked, $revoked->status($now));
        self::assertSame($entry->activeKey(), AllowEntry::keyOf(AllowEntryKind::Cidr, '192.0.2.0/24', 'kb', 'org-1'));
        self::assertNotSame(AllowEntry::keyOf(AllowEntryKind::Cidr, '192.0.2.0/24', null, null), AllowEntry::keyOf(AllowEntryKind::Cidr, '192.0.2.0/24', '', ''));
        self::assertFalse((new AllowEntryFilter())->isFiltered());
        self::assertTrue((new AllowEntryFilter(tenant: new TenantRef('org-1')))->isFiltered());
        self::assertTrue((new AllowEntryFilter(AllowEntryStatus::Active))->isFiltered());
    }

    #[Test]
    public function theSnapshotMatchesPrefixesNetworksAndVerifiedOperators(): void
    {
        $exp      = 2_000_000_000;
        $snapshot = new AllowSnapshot([
            new AllowSnapshotEntry('p', AllowEntryKind::Prefix, 'key-1', null, null, $exp),
            new AllowSnapshotEntry('n', AllowEntryKind::Cidr, '198.51.100.0/24', 'kb', null, $exp),
            new AllowSnapshotEntry('bad', AllowEntryKind::Cidr, 'not-a-network', null, null, $exp),
            new AllowSnapshotEntry('o', AllowEntryKind::Operator, 'acme', null, 'org-1', $exp),
        ], 'v1');
        self::assertTrue($snapshot->hasPrefixes());
        self::assertFalse((new AllowSnapshot())->hasPrefixes());
        $verified = Make::verdict(VerdictClass::VerifiedBot);
        $declared = Make::verdict(VerdictClass::DeclaredBot);
        $spoofed  = Make::verdict(VerdictClass::SpoofedBot);
        $now      = 1_800_000_000;
        self::assertSame('p', $snapshot->match($declared, '203.0.113.1', 'key-1', 'app', null, $now)?->id);
        self::assertNull($snapshot->match($declared, '203.0.113.1', 'key-2', 'app', null, $now));
        self::assertSame('n', $snapshot->match($declared, '198.51.100.9', null, 'kb', null, $now)?->id);
        self::assertNull($snapshot->match($declared, '198.51.100.9', null, 'api', null, $now), 'zone scope');
        self::assertNull($snapshot->match($spoofed, '198.51.100.9', 'key-1', 'kb', null, $now), 'never a spoofed claim');
        self::assertSame('o', $snapshot->match($verified, '203.0.113.1', null, 'app', 'org-1', $now)?->id);
        self::assertNull($snapshot->match($verified, '203.0.113.1', null, 'app', 'org-2', $now), 'tenant scope');
        self::assertNull($snapshot->match($declared, '203.0.113.1', null, 'app', 'org-1', $now), 'operators only when verified');
        self::assertNull($snapshot->match(Make::verdict(VerdictClass::Unknown, null), '203.0.113.1', null, 'app', 'org-1', $now));
        self::assertNull($snapshot->match($verified, '198.51.100.9', 'key-1', 'kb', 'org-1', $exp), 'expiry is exclusive');
        $entry = AllowSnapshotEntry::of(self::entry(AllowEntryKind::Operator, 'acme', null, null));
        self::assertSame('acme', $entry->value);
    }

    #[Test]
    public function thePrefixKeyIsAKeyedHashOfTheNetwork(): void
    {
        $key = new AllowPrefixKey(str_repeat('k', 32));
        self::assertTrue(AllowPrefixKey::isStrong(str_repeat('k', 32)));
        self::assertFalse(AllowPrefixKey::isStrong('short'));
        self::assertSame($key->keyOf('192.0.2.1'), $key->keyOf('192.0.2.254'));
        self::assertNotSame($key->keyOf('192.0.2.1'), $key->keyOf('192.0.3.1'));
        self::assertSame($key->keyOf('2001:db8:1::1'), $key->keyOf('2001:db8:1:ffff::1'));
        self::assertNotSame($key->keyOf('192.0.2.1'), (new AllowPrefixKey(str_repeat('j', 32)))->keyOf('192.0.2.1'));
        self::assertNull($key->keyOf('not-an-address'));
        self::assertSame(64, strlen((string) $key->keyOf('192.0.2.1')));
        $this->expectExceptionObject(AllowEntryException::weakSecret());
        (new AllowPrefixKey('short'))->keyOf('192.0.2.1');
    }

    #[Test]
    public function exceptionsCarryTheirReason(): void
    {
        self::assertSame('duplicate', AllowEntryException::duplicate()->reason);
        self::assertSame('not_found', AllowEntryException::notFound()->reason);
        self::assertSame('stale', AllowEntryException::stale()->reason);
        self::assertSame('value', AllowEntryException::invalid('value')->field);
        self::assertSame('read_only', SettingException::readOnly('mode')->reason);
        self::assertSame('invalid', SettingException::invalid('mode')->reason);
        self::assertSame('stale', SettingException::stale('mode')->reason);
        self::assertSame('mode', SettingException::stale('mode')->key);
        self::assertSame(SnapshotException::UNREADABLE, (new SnapshotException(SnapshotException::UNREADABLE))->errorCode());
        self::assertStringContainsString('written', (new SnapshotException(SnapshotException::UNWRITABLE))->getMessage());
        $audit = new AuditEntry(AuditEntry::SETTING_CHANGE, 'admin', 'mode', 'org-1', ['value' => 'observe'], ['value' => 'enforce']);
        self::assertSame(['action' => 'setting.change', 'actor' => 'admin', 'record_id' => 'mode', 'tenant' => 'org-1', 'before' => ['value' => 'observe'], 'after' => ['value' => 'enforce']], $audit->toArray());
    }

    #[Test]
    public function settingsTextFormsCoverEveryDeclaredKey(): void
    {
        $values = (new AiGuardSettings(Mode::Enforce, ['kb' => Mode::Observe, 'api' => Mode::Off], 0.5, 1.0, 30, 400, 400))->values();
        self::assertSame(['mode', 'zone_modes', 'decisions.sample_rate', 'decisions.event_sample_rate', 'retention.decisions_days', 'retention.aggregates_days', 'retention.allow_entries_days', 'challenge.pass_ttl', 'appeals.collect_contact', 'appeals.allow_days', 'retention.appeals_days'], array_keys($values));
        self::assertSame(['false', '30', '90'], [$values['appeals.collect_contact'], $values['appeals.allow_days'], $values['retention.appeals_days']]);
        self::assertSame('1800', $values['challenge.pass_ttl']);
        self::assertSame('60', (new AiGuardSettings(challengePassTtl: 1))->values()['challenge.pass_ttl'], 'clamped');
        self::assertSame(86400, (new AiGuardSettings(challengePassTtl: 999999))->challengePassTtl);
        self::assertSame('{"api":"off","kb":"observe"}', $values['zone_modes']);
        self::assertSame('0.5', $values['decisions.sample_rate']);
        self::assertSame('1', $values['decisions.event_sample_rate']);
        self::assertSame('365', $values['retention.allow_entries_days'], 'clamped');
        self::assertSame('{}', (new AiGuardSettings())->values()['zone_modes']);
        self::assertSame('0.01', (new AiGuardSettings())->values()['decisions.event_sample_rate']);
    }

    #[Test]
    public function theEvaluatorAllowsADatabaseEntryAfterTheConfiguredAllowlist(): void
    {
        $zone     = new Zone(new ZoneId('kb'), new ZoneMatcher(['^/kb']), Mode::Enforce, [], Action::Block);
        $snapshot = new AllowSnapshot([new AllowSnapshotEntry('e1', AllowEntryKind::Cidr, '192.0.2.0/24', null, null, 2_000_000_000)], 'v');
        $decision = (new PolicyEvaluator())->evaluate(new DecisionId('019b0000-0000-7000-8000-000000000001'), $zone, Mode::Enforce, Make::verdict(VerdictClass::DeclaredBot), Make::facts(ip: '192.0.2.10'), new Allowlist(), null, $snapshot, null, 1_800_000_000);
        self::assertSame(Action::Allow, $decision->action);
        self::assertSame('allowlist:entry:e1', $decision->ruleRef);
        $blocked = (new PolicyEvaluator())->evaluate(new DecisionId('019b0000-0000-7000-8000-000000000001'), $zone, Mode::Enforce, Make::verdict(VerdictClass::DeclaredBot), Make::facts(ip: '203.0.113.10'), new Allowlist(), null, $snapshot, null, 1_800_000_000);
        self::assertSame(Action::Block, $blocked->action);
    }

    private static function entry(AllowEntryKind $kind, string $value, ?string $zone, ?string $tenant): AllowEntry
    {
        $now = new DateTimeImmutable('2026-12-17 10:00:00');

        return new AllowEntry('e1', $kind, $value, $zone, $tenant, 'reason', AllowEntrySource::Manual, null, 'admin', $now, $now->modify('+10 days'));
    }
}
