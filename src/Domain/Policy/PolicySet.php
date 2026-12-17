<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

use function explode;
use function preg_match;

/**
 * The instance policy: ordered zones, the `default` zone for unmatched requests (mode `off` unless configured),
 * exempt path patterns (never classified) and the allowlist.
 */
final readonly class PolicySet
{
    public Zone $defaultZone;

    /**
     * @param list<Zone> $zones ordered; the first matching zone wins
     * @param list<string> $exemptPatterns compiled patterns of exempt paths
     * @param array<string, string> $controllerZones `Class::method` or `Class` => zone id (from `#[AiGuardZone]`)
     * @param array<string, float> $evidenceWeights weight per evidence code (overrides the detector's weight)
     */
    public function __construct(
        public array $zones,
        ?Zone $defaultZone,
        public array $exemptPatterns,
        public Allowlist $allowlist,
        public array $controllerZones = [],
        public array $evidenceWeights = [],
    ) {
        $this->defaultZone = $defaultZone ?? new Zone(new ZoneId(ZoneId::DEFAULT), new ZoneMatcher(), Mode::Off);
    }

    /**
     * Whether a path is exempt.
     */
    public function isExempt(string $path): bool
    {
        foreach ($this->exemptPatterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The zone of a request: the controller attribute first, then the matchers in order, else `default`.
     */
    public function zoneFor(string $path, ?string $routeName, string $host, ?string $controller): Zone
    {
        $attributed = null;
        if ($controller !== null) {
            $attributed = $this->controllerZones[$controller] ?? $this->controllerZones[explode('::', $controller, 2)[0]] ?? null;
        }
        foreach ($this->zones as $zone) {
            if ($attributed !== null ? $zone->id->value === $attributed : $zone->matcher->matches($path, $routeName, $host)) {
                return $zone;
            }
        }

        return $this->defaultZone;
    }
}
