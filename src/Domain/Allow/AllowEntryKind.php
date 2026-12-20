<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

/**
 * What a database allow entry matches (0.2 S2): the /24 or /48 network of the client (stored as a stable-key HMAC,
 * never the address), a verified operator (catalog id) or a network (CIDR, same floor as the configured allowlist).
 */
enum AllowEntryKind: string
{
    /** The client's /24 (IPv4) or /48 (IPv6) network, as `HMAC(allowlist.prefix_key_secret, prefix)`. */
    case Prefix = 'prefix';

    /** A verified operator (catalog id); spoofed and unverified claims never match. */
    case Operator = 'operator';

    /** A network, at most /8 (IPv4) or /16 (IPv6) wide. */
    case Cidr = 'cidr';
}
