<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application;

use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshot;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Policy\Zone;

use function in_array;

/**
 * Turns a verdict into a decision (contract sections 4.4, 9, 10): the configured allowlist, then the database allow
 * entries in force (0.2 S2, rule reference `allowlist:entry:<id>`), then the tenant's rules, then the zone's
 * rules (first match), else the zone default; then the safety rules (evidence alone never blocks: a block becomes the
 * zone's `evidenceAction`, `log` or, in a zone that opted in, `challenge`); then the mode (`observe` and dry-run rules only
 * log what they would stop). Pure: no I/O.
 */
final readonly class PolicyEvaluator
{
    /**
     * The decision for one verdict in one zone.
     *
     * @param Mode $mode the zone's mode under the global ceiling
     * @param AllowSnapshot|null $entries the database allow entries (null: none)
     * @param string|null $prefixKey the stable-key HMAC of the client's /24 or /48 (null: no prefix entries)
     * @param int $now Unix time (expiry of the database entries)
     */
    public function evaluate(DecisionId $id, Zone $zone, Mode $mode, Verdict $verdict, RequestFacts $facts, Allowlist $allowlist, ?TenantPolicyOverride $override = null, ?AllowSnapshot $entries = null, ?string $prefixKey = null, int $now = 0): Decision
    {
        $spoofed = $verdict->class === VerdictClass::SpoofedBot;
        if ($override instanceof TenantPolicyOverride && $override->mode instanceof Mode && !$spoofed) {
            $mode = $mode->atMost($override->mode);
        }
        [$would, $reason, $ruleRef, $dryRun] = $this->select($zone, $verdict, $facts, $allowlist, $spoofed ? null : $override, $entries, $prefixKey, $now);

        if ($verdict->class->isEvidenceOnly()) {
            if ($would === Action::Block && !$zone->allowEvidenceBlock) {
                [$would, $reason] = [$zone->evidenceAction, ReasonCode::EvidenceDowngrade];
            }
            if ($facts->authenticated && $would->interrupts()) {
                [$would, $reason] = [Action::Log, ReasonCode::AuthenticatedDowngrade];
            }
        }
        $action = match (true) {
            $mode === Mode::Off                                          => Action::Allow,
            ($mode === Mode::Observe || $dryRun) && $would->interrupts() => Action::Log,
            default                                                      => $would,
        };

        return new Decision($id, $zone->id, $verdict, $mode, $action, $would, $reason, $ruleRef, $dryRun);
    }

    /**
     * The action the policy asks for, with its reason, reference and dry-run flag.
     *
     * @return array{0: Action, 1: ReasonCode, 2: string, 3: bool}
     */
    private function select(Zone $zone, Verdict $verdict, RequestFacts $facts, Allowlist $allowlist, ?TenantPolicyOverride $override, ?AllowSnapshot $entries, ?string $prefixKey, int $now): array
    {
        $allowed = $allowlist->match($verdict, $facts->clientIp);
        if ($allowed !== null) {
            return [Action::Allow, ReasonCode::Allowlisted, 'allowlist:' . $allowed, false];
        }
        $entry = $entries?->match($verdict, $facts->clientIp, $prefixKey, $zone->id->value, $facts->tenant?->value, $now);
        if ($entry instanceof AllowSnapshotEntry) {
            return [Action::Allow, ReasonCode::Allowlisted, 'allowlist:entry:' . $entry->id, false];
        }
        foreach ($override instanceof TenantPolicyOverride ? $override->rules : [] as $rule) {
            if (in_array($rule->action, $zone->tenantOverridable, true) && $rule->when->matches($verdict, $facts)) {
                return [$rule->action, ReasonCode::TenantRule, 'tenant_rule:' . $rule->index, $rule->dryRun];
            }
        }
        foreach ($zone->rules as $rule) {
            if ($rule->when->matches($verdict, $facts)) {
                return [$rule->action, ReasonCode::ZoneRule, 'rule:' . $rule->index, $rule->dryRun];
            }
        }

        return [$zone->defaultAction, ReasonCode::ZoneDefault, 'default', false];
    }
}
