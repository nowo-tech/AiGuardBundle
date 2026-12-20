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
 * The rate limits of the challenge verify endpoint (design section 7.1, a CPU sink otherwise): attempts per minute for
 * the whole site, then per client network (/24 or /48), counted in the host's cache pool under a keyed hash of the
 * network (no address in the cache). The site ceiling counts first (ZNS-L2): an attacker rotating networks cannot get
 * past it, and while it refuses no new per-network counter is written, so the pool grows by at most the ceiling per
 * minute. Stateless: the counters live in the pool.
 */
final readonly class ChallengeRateLimiter
{
    /** Domain separation of the counter key. */
    private const LABEL = 'nowo-ai-guard/challenge-rate/v1/';

    /**
     * @param RateLimiterFactoryInterface $factory per client network
     * @param string $secret keys the counter (the challenge signing secret)
     * @param RateLimiterFactoryInterface $global for the whole site
     */
    public function __construct(private RateLimiterFactoryInterface $factory, private ClockInterface $clock, #[SensitiveParameter] private string $secret, private RateLimiterFactoryInterface $global)
    {
    }

    /**
     * Counts one attempt; null when it is allowed, else the seconds to wait.
     */
    public function retryAfter(string $clientIp): ?int
    {
        return $this->consume($this->global, self::LABEL . 'site') ?? $this->consume($this->factory, hash_hmac('sha256', self::LABEL . Cidr::prefixOf($clientIp), $this->secret));
    }

    /**
     * Consumes one token of a counter; null when accepted, else the seconds to wait.
     */
    private function consume(RateLimiterFactoryInterface $factory, string $key): ?int
    {
        $limit = $factory->create($key)->consume();
        if ($limit->isAccepted()) {
            return null;
        }

        return max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
