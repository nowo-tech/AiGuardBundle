<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;

/**
 * DNS lookups of the reverse-DNS check (0.2.1, Q-AG2-8), used only by the sync and the verify command. Every call has
 * its own time limit; an unanswered or malformed query throws, a name without records gives an empty list.
 */
interface ReverseDnsResolverInterface
{
    /**
     * The host names of the PTR records of an address (lowercase, without the final dot).
     *
     * @throws RdnsException `RDNS_TIMEOUT` or `RDNS_FAILED`
     *
     * @return list<string>
     */
    public function ptr(string $ip): array;

    /**
     * The IPv4 and IPv6 addresses (A and AAAA records) of a host name, in canonical text form.
     *
     * @throws RdnsException `RDNS_TIMEOUT` or `RDNS_FAILED`
     *
     * @return list<string>
     */
    public function forward(string $host): array;
}
