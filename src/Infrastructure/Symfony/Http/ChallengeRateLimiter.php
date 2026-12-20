<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function hash_hmac;
use function max;

/**
 * The rate limit of the challenge verify endpoint (design section 7.1, a CPU sink otherwise): attempts per minute and
 * client network (/24 or /48), counted in the host's cache pool under a keyed hash of the network (no address in the
 * cache). Stateless: the counters live in the pool.
 */
final readonly class ChallengeRateLimiter
{
    /** Domain separation of the counter key. */
    private const LABEL = 'nowo-ai-guard/challenge-rate/v1/';

    /**
     * @param string $secret keys the counter (the challenge signing secret)
     */
    public function __construct(private RateLimiterFactoryInterface $factory, private ClockInterface $clock, #[SensitiveParameter] private string $secret)
    {
    }

    /**
     * Counts one attempt; null when it is allowed, else the seconds to wait.
     */
    public function retryAfter(string $clientIp): ?int
    {
        $limit = $this->factory->create(hash_hmac('sha256', self::LABEL . Cidr::prefixOf($clientIp), $this->secret))->consume();
        if ($limit->isAccepted()) {
            return null;
        }

        return max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
