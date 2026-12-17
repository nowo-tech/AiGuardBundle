<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Mode;

/**
 * A tenant's choice for one zone (contract section 10.5): a lower mode and/or rules evaluated before the zone's own.
 * Bounded by the zone: the mode can only be lowered, actions outside the zone's `tenantOverridable` are ignored, and
 * nothing a tenant chooses applies to a spoofed bot.
 */
final readonly class TenantPolicyOverride
{
    /**
     * @param list<Rule> $rules first match wins, before the zone's rules
     */
    public function __construct(public ?Mode $mode = null, public array $rules = [])
    {
    }
}
