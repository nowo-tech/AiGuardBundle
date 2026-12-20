<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Rdns;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;

use function fclose;
use function fread;
use function fwrite;
use function is_resource;
use function max;
use function microtime;
use function ord;
use function pack;
use function sprintf;
use function str_contains;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;

/**
 * The default transport (0.2.1): one socket per query (`udp://` or `tcp://` to port 53 of the resolver), a read
 * timeout of the time left, closed after the answer. No state between queries.
 */
final readonly class SocketDnsTransport implements DnsTransportInterface
{
    /** Largest answer read. */
    private const MAX_ANSWER = 65_535;

    /**
     * @param int $port resolver port (53; another one only in tests)
     */
    public function __construct(private int $port = 53)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function exchange(string $server, string $message, bool $tcp, float $timeout): string
    {
        $deadline = microtime(true) + $timeout;
        $host     = str_contains($server, ':') ? '[' . $server . ']' : $server;
        $socket   = @stream_socket_client(sprintf('%s://%s:%d', $tcp ? 'tcp' : 'udp', $host, $this->port), $errno, $error, max(0.001, $timeout));
        if (!is_resource($socket)) {
            throw new RdnsException('RDNS_FAILED', 'The DNS resolver cannot be reached.');
        }
        try {
            @fwrite($socket, $tcp ? pack('n', strlen($message)) . $message : $message);
            if (!$tcp) {
                return self::read($socket, self::MAX_ANSWER, $deadline, true);
            }
            $length = self::read($socket, 2, $deadline, false);

            return self::read($socket, (ord($length[0]) << 8) | ord($length[1]), $deadline, false);
        } finally {
            fclose($socket);
        }
    }

    /**
     * Reads `$length` bytes (a UDP datagram: one read of at most `$length`) before the deadline.
     *
     * @param resource $socket
     *
     * @throws RdnsException
     */
    private static function read($socket, int $length, float $deadline, bool $datagram): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new RdnsException('RDNS_TIMEOUT', 'The DNS resolver did not answer in time.');
            }
            stream_set_timeout($socket, (int) $left, (int) (($left - (int) $left) * 1_000_000));
            $chunk = @fread($socket, max(1, $length - strlen($data)));
            if (stream_get_meta_data($socket)['timed_out']) {
                throw new RdnsException('RDNS_TIMEOUT', 'The DNS resolver did not answer in time.');
            }
            if ($chunk === false || $chunk === '') {
                throw new RdnsException('RDNS_FAILED', 'The DNS resolver closed the connection.');
            }
            $data .= $chunk;
            if ($datagram) {
                break;
            }
        }

        return $data;
    }
}
