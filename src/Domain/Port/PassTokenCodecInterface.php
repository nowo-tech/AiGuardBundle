<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Challenge\PassToken;
use Nowo\AiGuardBundle\Domain\Exception\ChallengeException;

/**
 * Encodes and checks the stateless challenge pass (0.2 S3; isolated so Q-AG2-5 can change the binding). The default
 * codec signs `v1 | key id | zones | expiry | prefix hash | User-Agent hash` with HMAC-SHA256 under an env-only secret,
 * checks the MAC in constant time and accepts the previous keys during a rotation. No storage.
 */
interface PassTokenCodecInterface
{
    /**
     * The cookie value of a pass, signed with the current key and bound to the request.
     *
     * @throws ChallengeException when the pass cannot be bound (no client address) or the key is weak
     */
    public function encode(PassToken $token, PassBinding $binding): string;

    /**
     * The pass of a cookie value, or null when it is malformed, signed with an unknown key, tampered with, bound to
     * another network or User-Agent, or expired at `$now` (Unix time).
     */
    public function decode(string $value, PassBinding $binding, int $now): ?PassToken;
}
