<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Rdns;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;
use Nowo\AiGuardBundle\Domain\Port\ReverseDnsResolverInterface;

use function array_reverse;
use function array_slice;
use function bin2hex;
use function explode;
use function file_get_contents;
use function filter_var;
use function implode;
use function inet_ntop;
use function inet_pton;
use function is_file;
use function is_string;
use function max;
use function microtime;
use function ord;
use function pack;
use function preg_match_all;
use function random_int;
use function str_contains;
use function str_split;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const FILTER_VALIDATE_IP;

/**
 * The built-in DNS client of the reverse-DNS check (0.2.1, Q-AG2-8): recursive queries (RD) to the configured
 * resolvers (`rdns.nameservers`, env-only) or the `nameserver` lines of `/etc/resolv.conf`, over UDP and again over
 * TCP when the answer is truncated. One time limit per call (`rdns.lookup_timeout`) across resolvers and retries; the
 * answer must carry the query id, the question asked and only well-formed records (name compression bounded). DNS is
 * not HTTP, so the outbound URL guard does not apply; the resolvers are the host's own. Stateless.
 */
final readonly class DnsResolver implements ReverseDnsResolverInterface
{
    /** Record types. */
    private const A = 1;

    private const PTR = 12;

    private const AAAA = 28;

    /** Most resolvers asked. */
    private const MAX_SERVERS = 3;

    /** Most compression pointers followed in one name. */
    private const MAX_JUMPS = 16;

    /** Answer records read. */
    private const MAX_RECORDS = 64;

    /**
     * @param list<string> $nameservers resolver addresses (empty: `$resolvConf`)
     * @param float $timeout seconds per call
     */
    public function __construct(
        private array $nameservers = [],
        private float $timeout = 1.0,
        private DnsTransportInterface $transport = new SocketDnsTransport(),
        private string $resolvConf = '/etc/resolv.conf',
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function ptr(string $ip): array
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            throw new RdnsException('RDNS_FAILED', 'The address cannot be looked up.');
        }
        if (strlen($packed) === 4) {
            $name = implode('.', array_reverse(explode('.', (string) inet_ntop($packed)))) . '.in-addr.arpa';
        } else {
            $name = implode('.', array_reverse(str_split(bin2hex($packed)))) . '.ip6.arpa';
        }

        return $this->query($name, self::PTR, microtime(true) + $this->timeout);
    }

    /**
     * {@inheritDoc}
     */
    public function forward(string $host): array
    {
        $deadline = microtime(true) + $this->timeout;

        return [...$this->query($host, self::A, $deadline), ...$this->query($host, self::AAAA, $deadline)];
    }

    /**
     * The records of one type for a name, asking the resolvers in turn until one answers.
     *
     * @throws RdnsException
     *
     * @return list<string>
     */
    private function query(string $name, int $type, float $deadline): array
    {
        $question = self::encodeName($name) . pack('nn', $type, 1);
        $last     = new RdnsException('RDNS_FAILED', 'No DNS resolver is configured.');
        foreach ($this->servers() as $server) {
            $id      = random_int(0, 0xFFFF);
            $message = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0) . $question;
            try {
                $answer = $this->transport->exchange($server, $message, false, max(0.001, $deadline - microtime(true)));
                if (self::truncated($answer)) {
                    $answer = $this->transport->exchange($server, $message, true, max(0.001, $deadline - microtime(true)));
                }

                return self::records($answer, $id, $question, $type);
            } catch (RdnsException $exception) {
                $last = $exception;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }

        throw $last;
    }

    /**
     * The resolvers: the configured ones, else those of the resolver configuration file (at most three).
     *
     * @return list<string>
     */
    private function servers(): array
    {
        if ($this->nameservers !== []) {
            return array_slice($this->nameservers, 0, self::MAX_SERVERS);
        }
        $body    = is_file($this->resolvConf) ? @file_get_contents($this->resolvConf) : false;
        $servers = [];
        if (is_string($body) && preg_match_all('/^\s*nameserver\s+(\S+)/m', $body, $matches) > 0) {
            foreach ($matches[1] as $server) {
                $server = trim(explode('%', $server)[0]);
                if (filter_var($server, FILTER_VALIDATE_IP) !== false) {
                    $servers[] = $server;
                }
            }
        }

        return array_slice($servers, 0, self::MAX_SERVERS);
    }

    /**
     * A name in wire format.
     *
     * @throws RdnsException
     */
    private static function encodeName(string $name): string
    {
        $wire = '';
        foreach (explode('.', strtolower(trim($name, '.'))) as $label) {
            if ($label === '' || strlen($label) > 63) {
                throw new RdnsException('RDNS_FAILED', 'The name cannot be looked up.');
            }
            $wire .= pack('C', strlen($label)) . $label;
        }
        if (strlen($wire) > 254) {
            throw new RdnsException('RDNS_FAILED', 'The name cannot be looked up.');
        }

        return $wire . "\0";
    }

    /**
     * Whether a UDP answer was cut (TC flag).
     */
    private static function truncated(string $answer): bool
    {
        return strlen($answer) >= 4 && (ord($answer[2]) & 0x02) !== 0;
    }

    /**
     * The records of the asked type in the answer section.
     *
     * @throws RdnsException
     *
     * @return list<string>
     */
    private static function records(string $answer, int $id, string $question, int $type): array
    {
        if (strlen($answer) < 12) {
            throw self::malformed();
        }
        $flags = self::u16($answer, 2);
        if (self::u16($answer, 0) !== $id || ($flags & 0x8000) === 0 || ($flags & 0x7800) !== 0 || self::u16($answer, 4) !== 1
            || strtolower(substr($answer, 12, strlen($question))) !== $question) {
            throw self::malformed();
        }
        $count = self::u16($answer, 6);
        $rcode = $flags & 0x000F;
        if ($rcode === 3) {
            return [];
        }
        if ($rcode !== 0) {
            throw new RdnsException('RDNS_FAILED', 'The DNS resolver refused the query.');
        }
        $offset  = 12 + strlen($question);
        $records = [];
        for ($index = 0; $index < $count && $index < self::MAX_RECORDS; ++$index) {
            [, $offset] = self::readName($answer, $offset);
            if (strlen($answer) < $offset + 10) {
                throw self::malformed();
            }
            $length = self::u16($answer, $offset + 8);
            $data   = $offset + 10;
            if (strlen($answer) < $data + $length) {
                throw self::malformed();
            }
            $matches = self::u16($answer, $offset) === $type && self::u16($answer, $offset + 2) === 1;
            $offset  = $data + $length;
            if (!$matches) {
                continue;
            }
            $records[] = match ($type) {
                self::PTR => self::readName($answer, $data)[0],
                default   => self::address(substr($answer, $data, $length), $type),
            };
        }

        return $records;
    }

    /**
     * An A or AAAA record as canonical text.
     *
     * @throws RdnsException
     */
    private static function address(string $data, int $type): string
    {
        $text = strlen($data) === ($type === self::A ? 4 : 16) ? inet_ntop($data) : false;
        if ($text === false) {
            throw self::malformed();
        }

        return $text;
    }

    /**
     * A (possibly compressed) name at an offset: the name in lowercase without the final dot, and the offset after it
     * in the original position.
     *
     * @throws RdnsException
     *
     * @return array{0: string, 1: int}
     */
    private static function readName(string $answer, int $offset): array
    {
        $labels = [];
        $end    = null;
        $jumps  = 0;
        $size   = 0;
        while (true) {
            if ($offset >= strlen($answer)) {
                throw self::malformed();
            }
            $length = ord($answer[$offset]);
            if ($length === 0) {
                break;
            }
            if (($length & 0xC0) === 0xC0) {
                if ($offset + 1 >= strlen($answer) || ++$jumps > self::MAX_JUMPS) {
                    throw self::malformed();
                }
                $end ??= $offset + 2;
                $offset = (($length & 0x3F) << 8) | ord($answer[$offset + 1]);

                continue;
            }
            $size += $length + 1;
            if (($length & 0xC0) !== 0 || $size > 255 || $offset + 1 + $length > strlen($answer)) {
                throw self::malformed();
            }
            $label = strtolower(substr($answer, $offset + 1, $length));
            if (str_contains($label, '.')) {
                // A dot inside a label would read as two labels (audit ZNW-I1).
                throw self::malformed();
            }
            $labels[] = $label;
            $offset += 1 + $length;
        }

        return [implode('.', $labels), $end ?? $offset + 1];
    }

    /**
     * A big-endian 16-bit number at an offset (the caller checked the length).
     */
    private static function u16(string $data, int $offset): int
    {
        return (ord($data[$offset]) << 8) | ord($data[$offset + 1]);
    }

    /**
     * The error of a malformed or unexpected answer.
     */
    private static function malformed(): RdnsException
    {
        return new RdnsException('RDNS_FAILED', 'The DNS answer is malformed.');
    }
}
