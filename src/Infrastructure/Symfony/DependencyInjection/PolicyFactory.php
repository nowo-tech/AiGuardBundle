<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\Rule;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\Scoring;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;

use function array_map;
use function array_values;
use function strtoupper;

/**
 * Builds the policy from the processed configuration. Called once at container build (to fail the build on an invalid
 * pattern, CIDR or scoring) and as the service factory, so the compiled policy is shared, immutable data.
 *
 * @phpstan-type RuleConfig array{when: array{class: list<string>, purpose: list<string>, band: list<string>, operator: list<string>, operator_group: list<string>, entry: list<string>, method: list<string>, tenant: list<string>, verified: bool|null, authenticated: bool|null}, action: string, dry_run: bool}
 * @phpstan-type ZoneConfig array{match: array{paths: list<string>, route_globs: list<string>, hosts: list<string>}, mode: string, default_action: string, response: string, fail_closed: bool, allow_evidence_block: bool, tenant_overridable: list<string>, scoring: array{prior: float, medium_at: float, high_at: float}, rules: list<RuleConfig>, challenge?: array{enabled: bool, fallback: string, status: int}, evidence_action?: string|null}
 * @phpstan-type AllowlistConfig array{operators: list<string>, operator_groups: list<string>, purposes: list<string>, cidrs: list<string>, database?: bool, snapshot_path?: string, max_days?: int, prefix_key_secret?: string}
 */
final class PolicyFactory
{
    /**
     * The policy.
     *
     * @param array<string, ZoneConfig> $zones
     * @param list<string> $exemptPaths
     * @param AllowlistConfig $allowlist
     * @param array<string, string> $controllerZones
     * @param array<string, float> $evidenceWeights
     */
    public static function create(array $zones, array $exemptPaths, array $allowlist, array $controllerZones = [], array $evidenceWeights = []): PolicySet
    {
        $built   = [];
        $default = null;
        foreach ($zones as $id => $config) {
            $zone = self::zone((string) $id, $config);
            if ($zone->id->value === ZoneId::DEFAULT) {
                $default = $zone;
            } else {
                $built[] = $zone;
            }
        }

        return new PolicySet(
            $built,
            $default,
            array_map(ZoneMatcher::compile(...), $exemptPaths),
            new Allowlist(
                $allowlist['operators'],
                $allowlist['operator_groups'],
                array_map(Purpose::from(...), $allowlist['purposes']),
                IpRangeSet::fromStrings($allowlist['cidrs']),
            ),
            $controllerZones,
            $evidenceWeights,
        );
    }

    /**
     * One zone.
     *
     * @param ZoneConfig $config
     */
    private static function zone(string $id, array $config): Zone
    {
        $rules = [];
        foreach (array_values($config['rules']) as $index => $rule) {
            $rules[] = self::rule($index, $rule);
        }
        $match     = $config['match'];
        $challenge = ($config['challenge']['enabled'] ?? false) ? new ZoneChallenge(Action::from($config['challenge']['fallback'] ?? 'log'), $config['challenge']['status'] ?? 403) : null;
        $evidence  = $config['evidence_action'] ?? null;

        return new Zone(
            new ZoneId($id),
            new ZoneMatcher($match['paths'], $match['route_globs'], $match['hosts']),
            Mode::from($config['mode']),
            $rules,
            Action::from($config['default_action']),
            $config['response'],
            $config['fail_closed'],
            $config['allow_evidence_block'],
            array_map(Action::from(...), $config['tenant_overridable']),
            new Scoring($config['scoring']['prior'], $config['scoring']['medium_at'], $config['scoring']['high_at']),
            $challenge,
            $evidence !== null ? Action::from($evidence) : ($challenge instanceof ZoneChallenge ? Action::Challenge : Action::Log),
        );
    }

    /**
     * One rule.
     *
     * @param RuleConfig $config
     */
    public static function rule(int $index, array $config): Rule
    {
        $when = $config['when'];

        return new Rule($index, new RuleCondition(
            self::orNull(array_map(VerdictClass::from(...), $when['class'])),
            self::orNull(array_map(Purpose::from(...), $when['purpose'])),
            self::orNull($when['operator']),
            self::orNull($when['operator_group']),
            self::orNull($when['entry']),
            $when['verified'],
            self::orNull(array_map(Band::from(...), $when['band'])),
            $when['authenticated'],
            self::orNull(array_map(strtoupper(...), $when['method'])),
            self::orNull($when['tenant']),
        ), Action::from($config['action']), $config['dry_run']);
    }

    /**
     * Null for an empty list (criterion not set).
     *
     * @template T
     *
     * @param list<T> $values
     *
     * @return list<T>|null
     */
    private static function orNull(array $values): ?array
    {
        return $values === [] ? null : $values;
    }
}
