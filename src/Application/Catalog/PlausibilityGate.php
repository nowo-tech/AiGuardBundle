<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;

use function abs;

/**
 * Refuses implausible ranges (contract section 14.5, feed poisoning): an empty list, a network broader than /8 (IPv4)
 * or /16 (IPv6), or a list that shrinks or grows by more than the allowed ratio against the accepted one.
 */
final readonly class PlausibilityGate
{
    /** Broadest IPv4 prefix accepted. */
    public const MIN_PREFIX_V4 = 8;

    /** Broadest IPv6 prefix accepted. */
    public const MIN_PREFIX_V6 = 16;

    /**
     * @param float $maxChangeRatio largest accepted relative change of the number of networks (0.5 = ±50 %)
     */
    public function __construct(private float $maxChangeRatio = 0.5)
    {
    }

    /**
     * Passes or throws.
     *
     * @param IpRangeSet|null $previous the accepted ranges, if any
     *
     * @throws CatalogException `RANGES_EMPTY`, `RANGES_TOO_BROAD` or `RANGES_IMPLAUSIBLE`
     */
    public function check(IpRangeSet $next, ?IpRangeSet $previous): void
    {
        if ($next->isEmpty()) {
            throw new CatalogException('RANGES_EMPTY', 'The ranges file lists no network.');
        }
        foreach ($next->networks() as $network) {
            if ($network->prefix < ($network->isIpv6() ? self::MIN_PREFIX_V6 : self::MIN_PREFIX_V4)) {
                throw new CatalogException('RANGES_TOO_BROAD', 'The ranges file lists a network broader than allowed.');
            }
        }
        if ($previous instanceof IpRangeSet && !$previous->isEmpty()) {
            $change = abs($next->count() - $previous->count()) / $previous->count();
            if ($change > $this->maxChangeRatio) {
                throw new CatalogException('RANGES_IMPLAUSIBLE', 'The number of networks changed more than allowed.');
            }
        }
    }
}
