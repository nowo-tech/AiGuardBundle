<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Rdns;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;

use function inet_ntop;
use function inet_pton;
use function preg_match;
use function str_ends_with;
use function strlen;
use function strtolower;

/**
 * Address and host-name rules of the reverse-DNS check (0.2.1): one canonical text form per address (IPv4-mapped IPv6
 * unmapped), and the suffix match of a PTR name at a label boundary. DNS answers carry ASCII names (internationalised
 * names arrive as `xn--` A-labels), so a name is accepted only as lowercase letters, digits and hyphens per label
 * (no underscore, no empty label, at most 253 characters) before it is compared.
 */
final class RdnsAddress
{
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
            $suffix = strtolower($suffix);
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }
}
