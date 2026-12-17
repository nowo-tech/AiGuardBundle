<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Fixtures\Host;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Rule;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\TenantPolicyOverride;
use Nowo\AiGuardBundle\Domain\Port\TenantPolicyProviderInterface;
use Nowo\AiGuardBundle\Domain\Port\TenantResolverInterface;

use function explode;

/**
 * A multi-tenant host: the tenant is the first label of the host (`open.example.com` → `open`). Tenant `open`
 * allows every AI crawler on public zones; tenant `quiet` drops to observe; others use the instance policy.
 */
final readonly class HostTenants implements TenantResolverInterface, TenantPolicyProviderInterface
{
    public function resolve(RequestFacts $facts): ?TenantRef
    {
        $label = explode('.', $facts->host)[0];

        return $label === 'localhost' || $label === 'www' ? null : new TenantRef($label);
    }

    public function forTenant(TenantRef $tenant, ZoneId $zone): ?TenantPolicyOverride
    {
        return match ($tenant->value) {
            'open'  => new TenantPolicyOverride(null, [new Rule(0, new RuleCondition(), Action::Allow)]),
            'quiet' => new TenantPolicyOverride(Mode::Observe),
            default => null,
        };
    }
}
