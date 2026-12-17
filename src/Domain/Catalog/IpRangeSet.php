<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use function count;
use function inet_pton;
use function intdiv;
use function ord;
use function str_split;
use function strcmp;
use function strlen;
use function usort;

/**
 * An immutable set of IP networks, compiled into sorted, merged intervals per family so that a lookup is a binary
 * search (O(log n), no allocation per lookup).
 */
final readonly class IpRangeSet
{
    /** @var list<array{0: string, 1: string}> */
    private array $v4;

    /** @var list<array{0: string, 1: string}> */
    private array $v6;

    /**
     * @param list<Cidr> $networks
     */
    public function __construct(private array $networks)
    {
        $v4 = [];
        $v6 = [];
        foreach ($networks as $network) {
            if ($network->isIpv6()) {
                $v6[] = [$network->start(), $network->end()];
            } else {
                $v4[] = [$network->start(), $network->end()];
            }
        }
        $this->v4 = self::merge($v4);
        $this->v6 = self::merge($v6);
    }

    /**
     * Parses a list of CIDR strings.
     *
     * @param list<string> $cidrs
     */
    public static function fromStrings(array $cidrs): self
    {
        $networks = [];
        foreach ($cidrs as $cidr) {
            $networks[] = Cidr::parse($cidr);
        }

        return new self($networks);
    }

    /**
     * Whether an address is inside the set ('' and malformed addresses are not).
     */
    public function contains(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        $packed = @inet_pton(Cidr::unmap($ip));
        if ($packed === false) {
            return false;
        }
        $ranges = strlen($packed) === 4 ? $this->v4 : $this->v6;
        $low    = 0;
        $high   = count($ranges) - 1;
        while ($low <= $high) {
            $middle        = intdiv($low + $high, 2);
            [$start, $end] = $ranges[$middle];
            if (strcmp($packed, $start) < 0) {
                $high = $middle - 1;
            } elseif (strcmp($packed, $end) > 0) {
                $low = $middle + 1;
            } else {
                return true;
            }
        }

        return false;
    }

    /**
     * Number of networks given (before merging).
     */
    public function count(): int
    {
        return count($this->networks);
    }

    /**
     * Number of addresses covered in one family, after merging (a float: IPv6 counts exceed integers).
     */
    public function addressSpace(bool $ipv6): float
    {
        $total = 0.0;
        foreach ($ipv6 ? $this->v6 : $this->v4 as [$start, $end]) {
            $total += self::width($start, $end);
        }

        return $total;
    }

    /**
     * Number of addresses from start to end (inclusive); computed byte by byte on the difference so equal leading
     * bytes cancel exactly.
     */
    private static function width(string $start, string $end): float
    {
        $width = 0.0;
        foreach (str_split($end) as $index => $byte) {
            $width = $width * 256.0 + (ord($byte) - ord($start[$index]));
        }

        return $width + 1.0;
    }

    /**
     * Whether the set is empty.
     */
    public function isEmpty(): bool
    {
        return $this->networks === [];
    }

    /**
     * The networks as given.
     *
     * @return list<Cidr>
     */
    public function networks(): array
    {
        return $this->networks;
    }

    /**
     * Sorts and merges overlapping or adjacent intervals.
     *
     * @param list<array{0: string, 1: string}> $ranges
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function merge(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $merged = [];
        $start  = null;
        $end    = '';
        foreach ($ranges as [$from, $to]) {
            if ($start !== null && strcmp($from, $end) <= 0) {
                $end = strcmp($to, $end) > 0 ? $to : $end;

                continue;
            }
            if ($start !== null) {
                $merged[] = [$start, $end];
            }
            [$start, $end] = [$from, $to];
        }
        if ($start !== null) {
            $merged[] = [$start, $end];
        }

        return $merged;
    }
}
