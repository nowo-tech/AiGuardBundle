<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;

use function abs;

/**
 * Refuses implausible ranges (contract section 14.5, feed poisoning): an empty list, a network broader than /8 (IPv4)
 * or /16 (IPv6), a list whose network count or covered address space changes by more than the allowed ratio against
 * the accepted one, or a first downloaded feed covering more than a /6 (IPv4) or a /32 (IPv6).
 */
final readonly class PlausibilityGate
{
    /** Broadest IPv4 prefix accepted. */
    public const MIN_PREFIX_V4 = 8;

    /** Broadest IPv6 prefix accepted. */
    public const MIN_PREFIX_V6 = 16;

    /** Largest IPv4 address space of a first downloaded feed (a /6 worth). */
    public const FIRST_FEED_MAX_V4 = 2.0 ** 26;

    /** Largest IPv6 address space of a first downloaded feed (a /32 worth). */
    public const FIRST_FEED_MAX_V6 = 2.0 ** 96;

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
     * @param bool $manual an operator import: no size cap on a first feed
     * @param bool $acceptChange an operator import confirming a vendor expansion: skip only the change-ratio checks
     *                           against the accepted set (the empty check and the /8 or /16 floor stay)
     *
     * @throws CatalogException `RANGES_EMPTY`, `RANGES_TOO_BROAD` or `RANGES_IMPLAUSIBLE`
     */
    public function check(IpRangeSet $next, ?IpRangeSet $previous, bool $manual = false, bool $acceptChange = false): void
    {
        if ($next->isEmpty()) {
            throw new CatalogException('RANGES_EMPTY', 'The ranges file lists no network.');
        }
        foreach ($next->networks() as $network) {
            if ($network->prefix < ($network->isIpv6() ? self::MIN_PREFIX_V6 : self::MIN_PREFIX_V4)) {
                throw new CatalogException('RANGES_TOO_BROAD', 'The ranges file lists a network broader than allowed.');
            }
        }
        if ($acceptChange) {
            return;
        }
        if ($previous instanceof IpRangeSet && !$previous->isEmpty()) {
            $change = abs($next->count() - $previous->count()) / $previous->count();
            if ($change > $this->maxChangeRatio) {
                throw new CatalogException('RANGES_IMPLAUSIBLE', 'The number of networks changed more than allowed.');
            }
        }
        // Address space, not only the count (audit ZMG-L4): a family may grow by the ratio over the accepted set; a
        // family without a baseline is capped unless an operator imports it.
        foreach ([false, true] as $ipv6) {
            $space    = $next->addressSpace($ipv6);
            $baseline = $previous instanceof IpRangeSet ? $previous->addressSpace($ipv6) : 0.0;
            if ($baseline > 0.0) {
                if ($space > $baseline * (1.0 + $this->maxChangeRatio)) {
                    throw new CatalogException('RANGES_IMPLAUSIBLE', 'The covered address space grew more than allowed.');
                }
            } elseif (!$manual && $space > ($ipv6 ? self::FIRST_FEED_MAX_V6 : self::FIRST_FEED_MAX_V4)) {
                throw new CatalogException('RANGES_IMPLAUSIBLE', 'A first feed covers more addresses than allowed; import it by hand to accept it.');
            }
        }
    }
}
