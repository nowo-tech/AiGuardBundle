<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Rdns;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;

/**
 * Sends one DNS message to a resolver and returns the raw answer (0.2.1). Separate from the message logic so the
 * client is tested with a fake transport.
 */
interface DnsTransportInterface
{
    /**
     * The answer of a resolver: over UDP, or over TCP (2-byte length prefix) when `$tcp`.
     *
     * @param string $server resolver IP address
     * @param float $timeout seconds left for this query
     *
     * @throws RdnsException `RDNS_TIMEOUT` (no answer in time) or `RDNS_FAILED` (no connection)
     */
    public function exchange(string $server, string $message, bool $tcp, float $timeout): string;
}
