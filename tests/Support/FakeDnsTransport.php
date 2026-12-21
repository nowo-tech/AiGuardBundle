<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Closure;
use Nowo\AiGuardBundle\Infrastructure\Rdns\DnsTransportInterface;

use function chr;
use function count;
use function explode;
use function is_array;
use function is_string;
use function ord;
use function pack;
use function strlen;
use function substr;

/**
 * A DNS transport answering through a closure `(query, tcp, server): answer`, with builders of answers.
 */
final class FakeDnsTransport implements DnsTransportInterface
{
    /** @var list<array{0: string, 1: bool, 2: string}> server, TCP, query */
    public array $calls = [];

    /**
     * @param Closure(string, bool, string): string $answer
     */
    public function __construct(private readonly Closure $answer)
    {
    }

    public function exchange(string $server, string $message, bool $tcp, float $timeout): string
    {
        $this->calls[] = [$server, $tcp, $message];

        return ($this->answer)($message, $tcp, $server);
    }

    /**
     * An answer to a query: the query id and question, flags `0x8180 | $flags`, and the records (name = pointer to
     * the question, class IN unless given).
     *
     * @param array<array-key, mixed> $records type, data and class of each record
     */
    public static function reply(string $query, array $records = [], int $flags = 0): string
    {
        $body = '';
        foreach ($records as $record) {
            [$type, $data, $class] = is_array($record) ? $record + [2 => 1] : [0, '', 1];
            $data                  = is_string($data) ? $data : '';
            $body .= "\xC0\x0C" . pack('nnNn', $type, $class, 300, strlen($data)) . $data;
        }

        return substr($query, 0, 2) . pack('nnnnn', 0x8180 | $flags, 1, count($records), 0, 0) . substr($query, 12) . $body;
    }

    /**
     * A name in wire format (no compression).
     */
    public static function name(string $name): string
    {
        $wire = '';
        foreach ($name === '' ? [] : explode('.', $name) as $label) {
            $wire .= chr(strlen($label)) . $label;
        }

        return $wire . "\0";
    }

    /**
     * The query with its first byte changed (another id).
     */
    public static function otherId(string $answer): string
    {
        return chr(ord($answer[0]) ^ 0xFF) . substr($answer, 1);
    }
}
