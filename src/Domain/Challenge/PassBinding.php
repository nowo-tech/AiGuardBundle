<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Challenge;

use Nowo\AiGuardBundle\Domain\Model\RequestFacts;

use function mb_strcut;

/**
 * What a challenge pass is bound to (Q-AG2-5): the client address (the codec uses its /24 or /48 network) and the
 * User-Agent (the codec uses its hash; cut to 512 bytes like {@see RequestFacts}, so the verify endpoint and the
 * request path see the same value). A pass replayed from another network or another browser is invalid.
 */
final readonly class PassBinding
{
    public string $userAgent;

    /**
     * @param string $clientIp client address as resolved by the host's trusted-proxy setup ('' when unknown)
     * @param string $userAgent User-Agent of the request
     */
    public function __construct(public string $clientIp, string $userAgent)
    {
        $this->userAgent = mb_strcut($userAgent, 0, RequestFacts::MAX_USER_AGENT, 'UTF-8');
    }
}
