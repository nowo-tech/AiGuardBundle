<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Psr\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use function max;

/**
 * The rate limits of the appeal form (design section 7.2): submissions per hour per client network (/24 or /48), per
 * decision reference and for the whole site, and status page views per network. Counted in the host's cache pool
 * under keyed hashes ({@see AppealKeys::counterKey()}): no address and no reference in the cache. Stateless: the
 * counters live in the pool.
 */
final readonly class AppealRateLimiter
{
    /**
     * Creates the limiter.
     */
    public function __construct(
        private RateLimiterFactoryInterface $perPrefix,
        private RateLimiterFactoryInterface $perReference,
        private RateLimiterFactoryInterface $global,
        private RateLimiterFactoryInterface $status,
        private AppealKeys $keys,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Counts one submission; null when it is allowed, else the seconds to wait. The first limit reached stops the
     * count (a refused network does not use up the reference or the site quota).
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function submit(string $clientIp, string $reference): ?int
    {
        foreach ([
            [$this->perPrefix, 'prefix', Cidr::prefixOf($clientIp)],
            [$this->perReference, 'reference', $reference],
            [$this->global, 'global', 'site'],
        ] as [$factory, $scope, $value]) {
            $retry = $this->consume($factory, $scope, $value);
            if ($retry !== null) {
                return $retry;
            }
        }

        return null;
    }

    /**
     * Counts one status page view; null when it is allowed, else the seconds to wait.
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function status(string $clientIp): ?int
    {
        return $this->consume($this->status, 'status', Cidr::prefixOf($clientIp));
    }

    /**
     * Consumes one token of a counter.
     *
     * @throws AllowEntryException
     */
    private function consume(RateLimiterFactoryInterface $factory, string $scope, string $value): ?int
    {
        $limit = $factory->create($this->keys->counterKey($scope, $value))->consume();
        if ($limit->isAccepted()) {
            return null;
        }

        return max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
