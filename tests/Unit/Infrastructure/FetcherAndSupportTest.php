<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Bridge\Messenger\MessengerDecisionSink;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecisionHandler;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Exception\CatalogException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Port\DecisionStoreInterface;
use Nowo\AiGuardBundle\Infrastructure\Http\GuardedRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\DisabledRangesFetcher;
use Nowo\AiGuardBundle\Infrastructure\Support\InstanceTenantPolicy;
use Nowo\AiGuardBundle\Infrastructure\Support\NullCatalogStateStore;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\NullDecisionStore;
use Nowo\AiGuardBundle\Infrastructure\Support\StoreDecisionSink;
use Nowo\AiGuardBundle\Infrastructure\Support\UuidIdGenerator;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDecisionStore;
use Nowo\OutboundUrlGuardBundle\Exception\UnsafeOutboundUrlException;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlDecision;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuardInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function str_repeat;

/**
 * The guarded fetcher, the support adapters and the Messenger bridge.
 */
final class FetcherAndSupportTest extends TestCase
{
    #[Test]
    public function theFetcherUsesTheGuardAndItsLimits(): void
    {
        $options = [];
        $client  = new MockHttpClient(static function (string $method, string $url, array $given) use (&$options): MockResponse {
            $options = $given;

            return new MockResponse('{"prefixes": []}');
        });
        $guard = $this->guard(['resolve' => ['ranges.example.com' => '192.0.2.1']]);
        $body  = (new GuardedRangesFetcher($guard, ['ranges.example.com'], 3.0, 100, $client))->fetch('https://Ranges.Example.com/x.json');
        self::assertSame('{"prefixes": []}', $body);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(3.0, $options['timeout']);
        self::assertSame(['ranges.example.com' => '192.0.2.1'], $options['resolve']);
    }

    #[Test]
    public function theFetcherRefusesWhatItMustNotFetch(): void
    {
        $guard = $this->guard([]);
        $cases = [
            ['http://ranges.example.com/x', new MockResponse('{}'), 'RANGES_HOST_REFUSED'],
            ['https://evil.example.com/x', new MockResponse('{}'), 'RANGES_HOST_REFUSED'],
            ['https:///x', new MockResponse('{}'), 'RANGES_HOST_REFUSED'],
            ['https://ranges.example.com/x', new MockResponse('{}', ['http_code' => 302, 'response_headers' => ['Location: https://evil.example.com/']]), 'RANGES_FETCH_FAILED'],
            ['https://ranges.example.com/x', new MockResponse(str_repeat('x', 200)), 'RANGES_TOO_LARGE'],
            ['https://ranges.example.com/x', new MockResponse('', ['error' => 'timeout']), 'RANGES_FETCH_FAILED'],
        ];
        foreach ($cases as [$url, $response, $code]) {
            try {
                (new GuardedRangesFetcher($guard, ['ranges.example.com'], 1.0, 100, new MockHttpClient($response)))->fetch($url);
                self::fail('fetched ' . $url);
            } catch (CatalogException $exception) {
                self::assertSame($code, $exception->errorCode(), $url);
            }
        }
        $refusing = new class implements OutboundUrlGuardInterface {
            public function inspect(?string $url, ?bool $resolveDns = null): OutboundUrlDecision
            {
                return OutboundUrlDecision::unsafe('no');
            }

            public function assertSafe(string $url, ?bool $resolveDns = null): OutboundUrlDecision
            {
                throw new UnsafeOutboundUrlException('no');
            }

            public function httpClientOptions(string $url, ?bool $resolveDns = null): array
            {
                throw new UnsafeOutboundUrlException('no');
            }
        };
        try {
            (new GuardedRangesFetcher($refusing, ['ranges.example.com']))->fetch('https://ranges.example.com/x');
            self::fail('fetched');
        } catch (CatalogException $exception) {
            self::assertSame('RANGES_HOST_REFUSED', $exception->errorCode());
        }
        $this->expectException(CatalogException::class);
        (new DisabledRangesFetcher())->fetch('https://ranges.example.com/x');
    }

    #[Test]
    public function supportAdapters(): void
    {
        $ids = new UuidIdGenerator();
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $ids->decisionId()->value);
        self::assertNotSame($ids->rowId(), $ids->rowId());
        $tenants = new InstanceTenantPolicy();
        self::assertNull($tenants->resolve(Make::facts()));
        self::assertNull($tenants->forTenant(new TenantRef('t'), new ZoneId('kb')));
        $null = new NullDecisionStore();
        $null->record($this->record());
        self::assertSame(0, $null->purgeDecisions(new DateTimeImmutable()));
        self::assertSame(0, $null->purgeAggregates(new DateTimeImmutable()));
        $states = new NullCatalogStateStore();
        $states->record([]);
        self::assertSame([], $states->latest());
        self::assertSame(0, $states->trim(1));
        (new NullDecisionSink())->write($this->record());
        $store = new RecordingDecisionStore();
        (new StoreDecisionSink($store))->write($this->record());
        self::assertCount(1, $store->records);
    }

    #[Test]
    public function messengerCarriesScalarRecords(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message);
            }
        };
        (new MessengerDecisionSink($bus))->write($this->record());
        self::assertInstanceOf(RecordAiGuardDecision::class, $bus->sent[0]);
        $store = new RecordingDecisionStore();
        (new RecordAiGuardDecisionHandler($store))($bus->sent[0]);
        self::assertEquals($this->record(), $store->records[0]);
        self::assertSame(serialize($bus->sent[0]), serialize(unserialize(serialize($bus->sent[0]))));
    }

    #[Test]
    public function aFailedWriteOrAMalformedMessageReachesTheTransport(): void
    {
        $failing = new class implements DecisionStoreInterface {
            public function record(DecisionRecord $record): void
            {
                throw new RuntimeException('database down');
            }

            public function purgeDecisions(DateTimeImmutable $before, int $chunk = 1000): int
            {
                return 0;
            }

            public function purgeAggregates(DateTimeImmutable $before): int
            {
                return 0;
            }
        };
        try {
            (new RecordAiGuardDecisionHandler($failing))(new RecordAiGuardDecision($this->record()->toArray()));
            self::fail('the failure was swallowed: the transport would never retry');
        } catch (RuntimeException $exception) {
            self::assertSame('database down', $exception->getMessage());
        }
        $store = new RecordingDecisionStore();
        try {
            (new RecordAiGuardDecisionHandler($store))(new RecordAiGuardDecision(['id' => 'x']));
            self::fail('a malformed message was accepted');
        } catch (InvalidValueException) {
            self::assertSame([], $store->records);
        }
    }

    /**
     * A guard answering the given options.
     *
     * @param array{resolve?: array<string, string>} $options
     */
    private function guard(array $options): OutboundUrlGuardInterface
    {
        return new class($options) implements OutboundUrlGuardInterface {
            /**
             * @param array{resolve?: array<string, string>} $options
             */
            public function __construct(private readonly array $options)
            {
            }

            public function inspect(?string $url, ?bool $resolveDns = null): OutboundUrlDecision
            {
                return OutboundUrlDecision::unsafe('unused');
            }

            public function assertSafe(string $url, ?bool $resolveDns = null): OutboundUrlDecision
            {
                return OutboundUrlDecision::unsafe('unused');
            }

            public function httpClientOptions(string $url, ?bool $resolveDns = null): array
            {
                return $this->options;
            }
        };
    }

    /**
     * A record.
     */
    private function record(): DecisionRecord
    {
        return new DecisionRecord('0194f1c2-7a3b-7c4d-8e5f-0123456789ab', new DateTimeImmutable('2026-12-17T10:00:00.000000+00:00'), 'kb', null, 'unknown', null, null, 'unknown', 'low', 'allow', 'allow', 'zone_default', 'default', [], str_repeat('a', 32), '202612', str_repeat('b', 64), null, null, null, 'v', false);
    }
}
