<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Messenger;

use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecision;
use Nowo\AiGuardBundle\Bridge\Messenger\RecordAiGuardDecisionHandler;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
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
    public function withoutTheMessengerTransportThereIsNoHandler(): void
    {
        $this->boot([], [], schema: false);
        self::assertFalse($this->container()->has(RecordAiGuardDecisionHandler::class));
    }
}
