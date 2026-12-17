<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function in_array;

/**
 * What the policy does with a verdict (contract section 9.1). 0.1.0 executes `allow`, `log` and `block`; the other
 * cases are part of the model so later versions slot in without a format change.
 */
enum Action: string
{
    case Allow     = 'allow';
    case Log       = 'log';
    case Challenge = 'challenge';
    case Block     = 'block';
    case Throttle  = 'throttle';
    case Flag      = 'flag';

    /** Actions a 0.1.0 configuration may use. */
    public const SUPPORTED = ['allow', 'log', 'block'];

    /**
     * Whether the action changes the response.
     */
    public function interrupts(): bool
    {
        return in_array($this, [self::Block, self::Challenge, self::Throttle], true);
    }
}
