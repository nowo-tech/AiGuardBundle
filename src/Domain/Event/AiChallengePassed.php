<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A visitor solved a challenge and got a pass for a zone (0.2 S3), valid until `expiresAt` (Unix time). No address,
 * no User-Agent, no token.
 */
final readonly class AiChallengePassed
{
    /**
     * Creates the ai challenge passed.
     */
    public function __construct(public ZoneId $zone, public int $expiresAt)
    {
    }
}
