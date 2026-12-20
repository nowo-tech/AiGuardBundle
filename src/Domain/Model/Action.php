<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function in_array;

/**
 * What the policy does with a verdict (contract section 9.1). 0.1.0 executes `allow`, `log` and `block`; 0.2 adds
 * `challenge` (proof-of-work interstitial, only in zones with `challenge.enabled`). `throttle` and `flag` are part of
 * the model so later versions slot in without a format change.
 */
enum Action: string
{
    case Allow     = 'allow';
    case Log       = 'log';
    case Challenge = 'challenge';
    case Block     = 'block';
    case Throttle  = 'throttle';
    case Flag      = 'flag';

    /** Actions a configuration may use (`challenge` from 0.2, only in zones with `challenge.enabled`). */
    public const SUPPORTED = ['allow', 'log', 'challenge', 'block'];

    /** Actions a 0.1 configuration could use (the default of `tenant_overridable`, unchanged on upgrade). */
    public const BASIC = ['allow', 'log', 'block'];

    /**
     * Whether the action changes the response.
     */
    public function interrupts(): bool
    {
        return in_array($this, [self::Block, self::Challenge, self::Throttle], true);
    }
}
