<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Rdns;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;

use function hash_hmac;
use function inet_ntop;
use function inet_pton;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Address and host-name rules of the reverse-DNS check (0.2.1): one canonical text form per address (IPv4-mapped IPv6
 * unmapped), and the suffix match of a PTR name at a label boundary. DNS answers carry ASCII names (internationalised
 * names arrive as `xn--` A-labels), so a name is accepted only as lowercase letters, digits and hyphens per label
 * (no underscore, no empty label, at most 253 characters) before it is compared.
 */
final class RdnsAddress
{
    /** Label of the negative hashes (house style, audit ZNW-I3). */
    public const NEGATIVE_LABEL = 'nowo-ai-guard/rdns-negative/v1/';

    /** Letters, digits and hyphens per label, dot-separated. */
    private const HOST = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /**
     * The canonical text form of an address, or null when it is not one.
     */
    public static function canonical(string $ip): ?string
    {
        $packed = $ip === '' ? false : @inet_pton(Cidr::unmap($ip));
        $text   = $packed === false ? false : inet_ntop($packed);

        return $text === false ? null : $text;
    }

    /**
     * The network a candidate is counted in (audit ZNW-L4): the /24 of an IPv4 address, the /64 of an IPv6 one, as
     * text (`192.0.2.0/24`, `2001:db8:1:2::/64`). The address must be canonical ({@see self::canonical()}).
     */
    public static function network(string $address): string
    {
        $packed = (string) @inet_pton($address);
        $v4     = strlen($packed) === 4;
        $prefix = $v4 ? substr($packed, 0, 3) . "\0" : substr($packed, 0, 8) . str_repeat("\0", 8);

        return inet_ntop($prefix) . ($v4 ? '/24' : '/64');
    }

    /**
     * The keyed hash of a failed address of an entry (never the address itself in the negative table). The label keeps
     * it apart from every other use of `privacy.ip_hash_secret`.
     */
    public static function negativeHash(string $secret, string $entryId, string $address): string
    {
        return hash_hmac('sha256', self::NEGATIVE_LABEL . $entryId . '|' . $address, $secret);
    }

    /**
     * Whether a host name ends with one of the suffixes at a label boundary (case-insensitive), after the name passed
     * the syntax check.
     *
     * @param list<string> $suffixes
     */
    public static function inSuffixes(string $host, array $suffixes): bool
    {
        $host = strtolower($host);
        if (strlen($host) > 253 || preg_match(self::HOST, $host) !== 1) {
            return false;
        }
        foreach ($suffixes as $suffix) {
            // Catalog suffixes are normalised; one without at least two labels never matches (audit ZNW-I2).
            $suffix = strtolower(trim($suffix, '.'));
            if (!str_contains($suffix, '.')) {
                continue;
            }
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }
}
