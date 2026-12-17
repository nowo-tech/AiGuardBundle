<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Stringable;

use function chr;
use function explode;
use function inet_ntop;
use function inet_pton;
use function ord;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * An IPv4 or IPv6 network in CIDR notation, normalised (host bits cleared). `start()` and `end()` are the packed
 * (binary, network order) first and last addresses, comparable with `strcmp` within one family.
 */
final readonly class Cidr implements Stringable
{
    /** The first twelve bytes of an IPv4-mapped IPv6 address. */
    private const MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** Packed first address. */
    private string $start;

    /** Packed last address. */
    private string $end;

    /**
     * @param string $network IP address
     * @param int $prefix prefix length (0–32 for IPv4, 0–128 for IPv6)
     */
    private function __construct(string $network, public int $prefix)
    {
        $start = '';
        $end   = '';
        $bytes = strlen($network);
        for ($i = 0; $i < $bytes; ++$i) {
            $bits = $prefix - ($i * 8);
            $mask = $bits >= 8 ? 0xFF : ($bits <= 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF);
            $byte = ord($network[$i]);
            $start .= chr($byte & $mask);
            $end .= chr(($byte & $mask) | (~$mask & 0xFF));
        }
        $this->start = $start;
        $this->end   = $end;
    }

    /**
     * Parses `192.0.2.0/24` or `2001:db8::/32`; an address without a prefix is a single host.
     *
     * @throws InvalidValueException when the text is not a CIDR
     */
    public static function parse(string $cidr): self
    {
        if (preg_match('/^[0-9A-Fa-f:.]{2,45}(\/[0-9]{1,3})?$/D', $cidr) !== 1) {
            throw InvalidValueException::of('CIDR');
        }
        $parts   = explode('/', $cidr, 2);
        $network = @inet_pton($parts[0]);
        if ($network === false) {
            throw InvalidValueException::of('CIDR');
        }
        $max    = strlen($network) * 8;
        $prefix = isset($parts[1]) ? (int) $parts[1] : $max;
        if ($prefix > $max) {
            throw InvalidValueException::of('CIDR');
        }

        return new self($network, $prefix);
    }

    /**
     * Whether the network is IPv6.
     */
    public function isIpv6(): bool
    {
        return strlen($this->start) === 16;
    }

    /**
     * Packed first address.
     */
    public function start(): string
    {
        return $this->start;
    }

    /**
     * Packed last address.
     */
    public function end(): string
    {
        return $this->end;
    }

    /**
     * Normalised text form.
     */
    public function __toString(): string
    {
        return inet_ntop($this->start) . '/' . $this->prefix;
    }

    /**
     * An IPv4-mapped IPv6 address (`::ffff:a.b.c.d`, as dual-stack listeners report IPv4 clients) as its IPv4 form;
     * any other value unchanged.
     */
    public static function unmap(string $ip): string
    {
        if (!str_contains($ip, ':')) {
            return $ip;
        }
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16 || !str_starts_with($packed, self::MAPPED_PREFIX)) {
            return $ip;
        }

        return (string) inet_ntop(substr($packed, 12));
    }

    /**
     * The IPv4 /24 or IPv6 /48 network of an address, as text (the unit counted and hashed instead of the address,
     * contract section 13.2); '' for anything that is not an IP address.
     */
    public static function prefixOf(string $ip): string
    {
        if ($ip === '' || (!str_contains($ip, '.') && !str_contains($ip, ':'))) {
            return '';
        }
        $packed = @inet_pton(self::unmap($ip));
        if ($packed === false) {
            return '';
        }

        return (string) new self($packed, strlen($packed) === 4 ? 24 : 48);
    }
}
