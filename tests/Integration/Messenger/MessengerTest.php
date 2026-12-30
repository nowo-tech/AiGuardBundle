<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Messenger;

use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecisionHandler;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

use function substr_count;

/**
 * Beacon QB-AG (a): with the host's asynchronous transport, every request dispatches its own decision on
 * `kernel.terminate`; nothing stays buffered between requests of one kernel; a redelivered message does not duplicate
 * the stored row.
 */
final class MessengerTest extends KernelTestCase
{
    #[Test]
    public function eachRequestDispatchesItsDecisionOnTerminate(): void
    {
        $this->boot([], ['messenger' => true]);
        $transport = $this->service('messenger.transport.async', InMemoryTransport::class);
        $sent      = [];
        foreach ([['/kb/a', 'GPTBot/1.3'], ['/kb/b', 'Mozilla/5.0']] as [$uri, $ua]) {
            $this->request($uri, $ua, '203.0.113.9');
            self::assertCount(1, $transport->getSent(), 'one message per request (the kernel resets the transport between requests)');
            $message = $transport->getSent()[0]->getMessage();
            self::assertInstanceOf(RecordAiGuardDecision::class, $message);
            $sent[] = $message;
        }
        self::assertSame(0, $this->rows('ai_guard_daily_stat'), 'nothing written on the request side');
        $handler = $this->service(RecordAiGuardDecisionHandler::class, RecordAiGuardDecisionHandler::class);
        foreach ($sent as $message) {
            $handler($message);
        }
        self::assertSame(2, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
        self::assertTrue($sent[0]->record['store_row']);
        self::assertFalse($sent[1]->record['store_row']);
        $handler($sent[0]);
        self::assertSame(1, $this->rows('ai_guard_decision'), 'redelivery does not duplicate the row');
        self::assertSame(2, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')), 'nor count it twice');
    }

    #[Test]
    public function theAttributeRegistersTheHandlerExactlyOnce(): void
    {
        $this->boot([], ['messenger' => true], schema: false);
        [$code, $display] = $this->command('debug:messenger');
        self::assertSame(0, $code);
        self::assertSame(1, substr_count($display, RecordAiGuardDecisionHandler::class), $display);
    }

    #[Test]
    public function aHostThatAlsoTagsTheHandlerStillHandlesAMessageOnce(): void
    {
        $this->boot([], ['messenger' => true, 'tagged_handler' => true]);
        self::assertCount(1, $this->receive()->all(HandledStamp::class));
        self::assertSame(1, $this->rows('ai_guard_decision'));
        self::assertSame(1, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
    }

    #[Test]
    public function aSecondServiceOfTheClassUnderAnotherIdHandlesTheMessageToo(): void
    {
        // docs/UPGRADING.md: a host removes such a service, because a decision without a row counts twice
        $this->boot([], ['messenger' => true, 'second_handler' => true]);
        self::assertCount(2, $this->receive('Mozilla/5.0')->all(HandledStamp::class));
        self::assertSame(2, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
    }

    #[Test]
    public function withTwoBusesTheHandlerIsListedOncePerBusAndHandlesAMessageOnce(): void
    {
        $this->boot([], ['messenger' => true, 'two_buses' => true]);
        self::assertCount(1, $this->receive()->all(HandledStamp::class));
        [$code, $display] = $this->command('debug:messenger');
        self::assertSame(0, $code);
        self::assertSame(2, substr_count($display, RecordAiGuardDecisionHandler::class), $display);
    }

    #[Test]
    public function withoutTheMessengerTransportThereIsNoHandler(): void
    {
        $this->boot([], [], schema: false);
        self::assertFalse($this->container()->has(RecordAiGuardDecisionHandler::class));
    }

    /**
     * One request (blocked by default), and its message through the bus as a worker receives it.
     */
    private function receive(string $userAgent = 'GPTBot/1.3'): Envelope
    {
        $this->request('/kb/a', $userAgent, '203.0.113.9');
        $sent = $this->service('messenger.transport.async', InMemoryTransport::class)->getSent();
        self::assertCount(1, $sent);

        return $this->service('messenger.default_bus', MessageBusInterface::class)->dispatch(new Envelope($sent[0]->getMessage(), [new ReceivedStamp('async')]));
    }
}
