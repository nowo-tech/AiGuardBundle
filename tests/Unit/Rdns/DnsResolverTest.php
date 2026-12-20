<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Rdns;

use Nowo\AiGuardBundle\Domain\Exception\RdnsException;
use Nowo\AiGuardBundle\Infrastructure\Rdns\DnsResolver;
use Nowo\AiGuardBundle\Infrastructure\Rdns\SocketDnsTransport;
use Nowo\AiGuardBundle\Tests\Support\FakeDnsTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function array_column;
use function array_fill;
use function array_values;
use function chr;
use function dirname;
use function file_put_contents;
use function inet_pton;
use function is_dir;
use function mkdir;
use function ord;
use function pack;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

use const PHP_BINARY;

/**
 * 0.2.1 S5: the built-in DNS client (wire format, id and question echo, TCP retry on truncation, resolver failover,
 * NXDOMAIN, bounded name compression and record counts) and the socket transport against a local test server.
 */
final class DnsResolverTest extends TestCase
{
    private const SERVER = '192.0.2.53';

    #[Test]
    public function aPtrQueryReadsTheNamesOfTheAnswer(): void
    {
        $transport = new FakeDnsTransport(static fn (string $query): string => FakeDnsTransport::reply($query, [
            [5, FakeDnsTransport::name('alias.example')],
            [12, FakeDnsTransport::name('Crawl-1.Crawl.Finder.Example')],
            [12, FakeDnsTransport::name('other.example'), 3],
            [12, "\xC0\x0C"],
        ]));
        $names = (new DnsResolver([self::SERVER], 1.0, $transport))->ptr('192.0.2.1');
        self::assertSame(['crawl-1.crawl.finder.example', '1.2.0.192.in-addr.arpa'], $names);
        self::assertSame([[self::SERVER, false]], [[$transport->calls[0][0], $transport->calls[0][1]]]);
        $query = $transport->calls[0][2];
        self::assertSame(pack('n', 0x0100), substr($query, 2, 2));
        self::assertSame(FakeDnsTransport::name('1.2.0.192.in-addr.arpa') . pack('nn', 12, 1), substr($query, 12));
    }

    #[Test]
    public function ipv6AddressesUseNibbleNamesAndNxdomainIsNoName(): void
    {
        $transport = new FakeDnsTransport(static fn (string $query): string => FakeDnsTransport::reply($query, [], 3));
        self::assertSame([], (new DnsResolver([self::SERVER], 1.0, $transport))->ptr('2001:db8::1'));
        $name = FakeDnsTransport::name('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa');
        self::assertSame($name, substr($transport->calls[0][2], 12, strlen($name)));

        $this->expectExceptionObject(new RdnsException('RDNS_FAILED', 'The address cannot be looked up.'));
        (new DnsResolver([self::SERVER], 1.0, $transport))->ptr('not-an-address');
    }

    #[Test]
    public function aForwardQueryAsksForBothFamilies(): void
    {
        $transport = new FakeDnsTransport(static function (string $query): string {
            return FakeDnsTransport::reply($query, substr($query, -4, 2) === pack('n', 1)
                ? [[1, (string) inet_pton('192.0.2.1')], [28, (string) inet_pton('2001:db8::9')]]
                : [[28, (string) inet_pton('2001:db8::1')]]);
        });
        self::assertSame(['192.0.2.1', '2001:db8::1'], (new DnsResolver([self::SERVER], 1.0, $transport))->forward('Crawl-1.crawl.finder.example.'));
        self::assertCount(2, $transport->calls);
    }

    #[Test]
    public function aTruncatedAnswerIsAskedAgainOverTcp(): void
    {
        $transport = new FakeDnsTransport(static fn (string $query, bool $tcp): string => $tcp
            ? FakeDnsTransport::reply($query, [[12, FakeDnsTransport::name('a.example')]])
            : FakeDnsTransport::reply($query, [], 0x0200));
        self::assertSame(['a.example'], (new DnsResolver([self::SERVER], 1.0, $transport))->ptr('192.0.2.1'));
        self::assertSame([false, true], array_column($transport->calls, 1));
    }

    #[Test]
    public function theNextResolverIsAskedWhileTimeIsLeft(): void
    {
        $transport = new FakeDnsTransport(static function (string $query, bool $tcp, string $server): string {
            if ($server !== '192.0.2.55') {
                throw new RdnsException('RDNS_TIMEOUT', 'No answer.');
            }

            return FakeDnsTransport::reply($query, [[12, FakeDnsTransport::name('a.example')]]);
        });
        self::assertSame(['a.example'], (new DnsResolver(['192.0.2.53', '192.0.2.54', '192.0.2.55', '192.0.2.56'], 5.0, $transport))->ptr('192.0.2.1'));
        self::assertSame(['192.0.2.53', '192.0.2.54', '192.0.2.55'], array_column($transport->calls, 0));

        $failing = new FakeDnsTransport(static fn (): string => throw new RdnsException('RDNS_TIMEOUT', 'No answer.'));
        try {
            (new DnsResolver(['192.0.2.53', '192.0.2.54'], 0.0, $failing))->ptr('192.0.2.1');
            self::fail('A lookup without time left answered.');
        } catch (RdnsException $exception) {
            self::assertSame('RDNS_TIMEOUT', $exception->errorCode());
        }
        self::assertCount(1, $failing->calls);
    }

    #[Test]
    public function theResolversComeFromTheResolverFileWhenNoneIsConfigured(): void
    {
        $dir = sys_get_temp_dir() . '/nowo-ai-guard-unit/' . uniqid('', true);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($dir . '/resolv.conf', "# test\nsearch example\nnameserver 10.0.0.1\n  nameserver fe80::1%eth0\nnameserver bogus\nnameserver 10.0.0.2\nnameserver 10.0.0.3\n");
        $failing = new FakeDnsTransport(static fn (): string => throw new RdnsException('RDNS_FAILED', 'Refused.'));
        try {
            (new DnsResolver([], 5.0, $failing, $dir . '/resolv.conf'))->ptr('192.0.2.1');
            self::fail('A failing lookup answered.');
        } catch (RdnsException $exception) {
            self::assertSame('Refused.', $exception->getMessage());
        }
        self::assertSame(['10.0.0.1', 'fe80::1', '10.0.0.2'], array_column($failing->calls, 0));

        $this->expectExceptionObject(new RdnsException('RDNS_FAILED', 'No DNS resolver is configured.'));
        (new DnsResolver([], 1.0, $failing, $dir . '/missing.conf'))->ptr('192.0.2.1');
    }

    /**
     * @return iterable<string, array{0: callable(string): string}>
     */
    public static function badAnswers(): iterable
    {
        $ptr = static fn (string $query, array $records = [[12, "\x01a\0"]], int $flags = 0): string => FakeDnsTransport::reply($query, $records, $flags);
        yield 'too short' => [static fn (string $query): string => substr($query, 0, 11)];
        yield 'other id' => [static fn (string $query): string => FakeDnsTransport::otherId($ptr($query))];
        yield 'not an answer' => [static fn (string $query): string => substr($ptr($query), 0, 2) . chr(0x01) . substr($ptr($query), 3)];
        yield 'other opcode' => [static fn (string $query): string => $ptr($query, [], 0x0800)];
        yield 'two questions' => [static fn (string $query): string => substr($ptr($query), 0, 4) . pack('n', 2) . substr($ptr($query), 6)];
        yield 'other question' => [static fn (string $query): string => substr($ptr($query), 0, 13) . 'x' . substr($ptr($query), 14)];
        yield 'refused' => [static fn (string $query): string => $ptr($query, [], 5)];
        yield 'record header cut' => [static fn (string $query): string => substr($ptr($query), 0, -8)];
        yield 'record data cut' => [static fn (string $query): string => substr($ptr($query), 0, -1)];
        yield 'name past the end' => [static fn (string $query): string => $ptr($query, [[12, "\x05ab"]])];
        yield 'dot inside a label' => [static fn (string $query): string => $ptr($query, [[12, "\x03a.b\0"]])];
        yield 'reserved label bits' => [static fn (string $query): string => $ptr($query, [[12, "\x41a\0"]])];
        yield 'name too long' => [static fn (string $query): string => $ptr($query, [[12, str_repeat("\x3F" . str_repeat('a', 63), 5) . "\0"]])];
        yield 'pointer cut' => [static fn (string $query): string => $ptr($query, [[12, "\xC0"]])];
        yield 'pointer loop' => [static fn (string $query): string => $ptr($query, [[12, chr(0xC0 | (strlen($query) + 12) >> 8) . chr((strlen($query) + 12) & 0xFF)]])];
        yield 'count past the records' => [static fn (string $query): string => substr($ptr($query), 0, 6) . pack('n', 2) . substr($ptr($query), 8)];
    }

    /**
     * @param callable(string): string $answer
     */
    #[Test]
    #[DataProvider('badAnswers')]
    public function malformedAnswersAreRefused(callable $answer): void
    {
        $this->expectException(RdnsException::class);
        (new DnsResolver([self::SERVER], 1.0, new FakeDnsTransport($answer(...))))->ptr('192.0.2.1');
    }

    #[Test]
    public function badAddressRecordsAndNamesAreRefused(): void
    {
        $short = new FakeDnsTransport(static fn (string $query): string => FakeDnsTransport::reply($query, [[1, "\x01\x02"]]));
        try {
            (new DnsResolver([self::SERVER], 1.0, $short))->forward('a.example');
            self::fail('A short address was accepted.');
        } catch (RdnsException $exception) {
            self::assertSame('The DNS answer is malformed.', $exception->getMessage());
        }
        foreach (['a..example', str_repeat('a', 64) . '.example', str_repeat(str_repeat('a', 63) . '.', 4) . 'example'] as $name) {
            try {
                (new DnsResolver([self::SERVER], 1.0, $short))->forward($name);
                self::fail('The name ' . $name . ' was asked.');
            } catch (RdnsException $exception) {
                self::assertSame('The name cannot be looked up.', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function atMostSixtyFourRecordsAreRead(): void
    {
        $many = new FakeDnsTransport(static fn (string $query): string => FakeDnsTransport::reply($query, array_values(array_fill(0, 70, [12, "\x01a\0"]))));
        self::assertCount(64, (new DnsResolver([self::SERVER], 1.0, $many))->ptr('192.0.2.1'));
    }

    #[Test]
    public function theSocketTransportTalksUdpAndTcp(): void
    {
        $query           = pack('nnnnnn', 0x1234, 0x0100, 1, 0, 0, 0) . FakeDnsTransport::name('a.example') . pack('nn', 1, 1);
        [$server, $port] = self::server('echo');
        try {
            $transport = new SocketDnsTransport($port);
            $expected  = substr($query, 0, 2) . chr(ord($query[2]) | 0x80) . substr($query, 3);
            self::assertSame($expected, $transport->exchange('127.0.0.1', $query, false, 2.0));
            self::assertSame($expected, $transport->exchange('127.0.0.1', $query, true, 2.0));
            try {
                $transport->exchange('127.0.0.1', $query, false, 0.000_000_001);
                self::fail('An exchange without time answered.');
            } catch (RdnsException $exception) {
                self::assertSame('RDNS_TIMEOUT', $exception->errorCode());
            }
        } finally {
            $server->stop(0);
        }
        try {
            (new SocketDnsTransport($port))->exchange('127.0.0.1', $query, true, 0.5);
            self::fail('A stopped server answered.');
        } catch (RdnsException $exception) {
            self::assertSame('RDNS_FAILED', $exception->errorCode());
        }
        try {
            (new SocketDnsTransport($port))->exchange('::1', $query, false, 0.3);
            self::fail('Nobody should answer on the IPv6 loopback.');
        } catch (RdnsException $exception) {
            self::assertContains($exception->errorCode(), ['RDNS_FAILED', 'RDNS_TIMEOUT']);
        }
    }

    #[Test]
    public function theSocketTransportTimesOutAndNoticesClosedConnections(): void
    {
        $query           = pack('nnnnnn', 0x1234, 0x0100, 1, 0, 0, 0) . FakeDnsTransport::name('a.example') . pack('nn', 1, 1);
        [$silent, $port] = self::server('silent');
        try {
            (new SocketDnsTransport($port))->exchange('127.0.0.1', $query, false, 0.3);
            self::fail('A silent server answered.');
        } catch (RdnsException $exception) {
            self::assertSame('RDNS_TIMEOUT', $exception->errorCode());
        } finally {
            $silent->stop(0);
        }
        [$closing, $port] = self::server('close');
        try {
            (new SocketDnsTransport($port))->exchange('127.0.0.1', $query, true, 2.0);
            self::fail('A closed connection answered.');
        } catch (RdnsException $exception) {
            self::assertSame('The DNS resolver closed the connection.', $exception->getMessage());
        } finally {
            $closing->stop(0);
        }
    }

    /**
     * Starts the test DNS server.
     *
     * @return array{0: Process, 1: int}
     */
    private static function server(string $mode): array
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/dns-server.php', $mode]);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

        return [$process, (int) trim($process->getOutput())];
    }
}
