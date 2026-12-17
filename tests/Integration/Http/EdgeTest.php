<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Http;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Event\AiPolicyEnforced;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\BlockedResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function array_filter;
use function json_decode;
use function json_encode;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * The edge stage through a real kernel: zones by attribute, path and route; exempt paths; 403 pages; decisions written
 * after the response; nothing left on the request.
 */
final class EdgeTest extends KernelTestCase
{
    /** A GPTBot User-Agent (in the real catalog). */
    private const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot';

    #[Test]
    public function aSpoofedCrawlerIsBlockedAndRecorded(): void
    {
        $this->boot([], ['twig' => true]);
        $this->storeRanges($this->gptRanges());
        $blocked = $this->request('/kb/intro', self::GPTBOT, '203.0.113.9');
        self::assertSame(403, $blocked->getStatusCode());
        self::assertSame('no-store, private', $blocked->headers->get('Cache-Control'));
        self::assertStringContainsString('AIG_001', (string) $blocked->getContent());
        self::assertStringContainsString('Access refused', (string) $blocked->getContent());
        self::assertSame(1, $this->rows('ai_guard_decision', "verdict_class = 'spoofed_bot' AND action = 'block'"));
        $row = $this->connection()->fetchAssociative('SELECT * FROM nowo_ai_guard_decision');
        self::assertIsArray($row);
        self::assertSame('kb', $row['zone']);
        self::assertSame('openai.gptbot', $row['entry_id']);
        self::assertSame('kb_show', $row['route_name']);
        self::assertSame('202612', $row['key_epoch']);
        self::assertStringNotContainsString('203.0.113', (string) json_encode($row));
        self::assertSame(1, $this->rows('ai_guard_daily_stat', "hits = 1 AND verdict_class = 'spoofed_bot'"));
        foreach (['/%6Bb/intro', '/%6B%62/intro'] as $encoded) {
            self::assertSame(403, $this->request($encoded, self::GPTBOT, '203.0.113.9')->getStatusCode(), $encoded . ' is the kb zone, as the router sees it');
        }
        self::assertSame(403, $this->request('/kb/intro', self::GPTBOT, '::ffff:203.0.113.9')->getStatusCode(), 'IPv4-mapped client');
    }

    #[Test]
    public function verifiedTrainingCrawlersAreBlockedAndHumansPass(): void
    {
        $this->boot();
        $this->storeRanges($this->gptRanges());
        self::assertSame(403, $this->request('/kb/intro', self::GPTBOT, '192.0.2.44')->getStatusCode());
        $human = $this->request('/kb/intro', 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0', '192.0.2.44');
        self::assertSame(200, $human->getStatusCode());
        self::assertSame('kb:intro:unknown', $human->getContent());
        self::assertSame(1, $this->rows('ai_guard_decision'), 'allow decisions are not stored by default');
        self::assertSame(2, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
        $minimal = $this->request('/kb/x', self::GPTBOT, '203.0.113.1');
        self::assertStringContainsString('Reference:', (string) $minimal->getContent(), 'built-in page without Twig');
    }

    #[Test]
    public function zonesComeFromAttributesRoutesAndPaths(): void
    {
        $this->boot(['zones' => ['kb' => ['scoring' => ['medium_at' => 0.3, 'high_at' => 0.5]]]], ['detector' => true]);
        $this->storeRanges($this->gptRanges());
        $api = $this->request('/api/raw', self::GPTBOT, '203.0.113.9');
        self::assertSame(403, $api->getStatusCode());
        self::assertSame('application/problem+json', $api->headers->get('Content-Type'));
        $problem = json_decode((string) $api->getContent(), true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame('AIG_001', $problem['code']);
        $observed = $this->request('/app/home', self::GPTBOT, '192.0.2.44');
        self::assertSame(200, $observed->getStatusCode(), 'app zone observes');
        self::assertSame(1, $this->rows('ai_guard_decision', "zone = 'app' AND action = 'log' AND would_action = 'block'"));
        self::assertSame(200, $this->request('/health', self::GPTBOT, '203.0.113.9')->getStatusCode());
        self::assertSame(200, $this->request('/_profiler/x', self::GPTBOT, '203.0.113.9')->getStatusCode());
        self::assertSame(200, $this->request('/other', self::GPTBOT, '203.0.113.9')->getStatusCode(), 'default zone is off');
        self::assertSame(0, $this->rows('ai_guard_decision', "zone = 'default'"));
        $headless = $this->request('/kb/a', 'Mozilla/5.0 HeadlessChrome/140.0', '198.51.100.3');
        self::assertSame(200, $headless->getStatusCode(), 'evidence alone never blocks');
        self::assertSame(1, $this->rows('ai_guard_decision', "verdict_class = 'suspected_automation' AND reason_code = 'evidence_downgrade'"));
    }

    #[Test]
    public function beforeTheFirstSyncClaimsAreOnlyDeclared(): void
    {
        $this->boot();
        self::assertSame(200, $this->request('/api/raw', self::GPTBOT, '203.0.113.9')->getStatusCode());
        self::assertSame(0, $this->rows('ai_guard_decision'));
        self::assertSame(1, $this->rows('ai_guard_daily_stat', "verdict_class = 'declared_bot'"));
    }

    #[Test]
    public function aBrokenGuardOrSinkNeverBreaksTheRequest(): void
    {
        $this->boot(['config_provider' => 'test.throwing_config']);
        self::assertSame(403, $this->request('/kb/a', self::GPTBOT, '203.0.113.9')->getStatusCode(), 'a failing settings provider keeps the configured policy');
        self::assertContains('error: AI guard settings unavailable; using the configured values.', $this->logger()->lines);
        $this->boot([], ['tenants' => true]);
        $listener = $this->service(AiGuardListener::class, AiGuardListener::class);
        $request  = Request::create('/kb/a', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4']);
        $kernel   = $this->service('http_kernel', HttpKernelInterface::class);
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        self::assertFalse($request->attributes->has(AiGuardListener::DECISION_ATTRIBUTE), 'sub-requests are not guarded');
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $listener->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertTrue($request->attributes->has(AiGuardListener::DECISION_ATTRIBUTE));
        self::assertCount(1, array_filter($this->logger()->lines, static fn (string $line): bool => str_contains($line, 'X-Forwarded-For')), 'warned once per process');
        $failing = new AiGuardListener(
            $this->service(GuardRequest::class, GuardRequest::class),
            $this->service(RequestFactsFactory::class, RequestFactsFactory::class),
            $this->service(BlockedResponseFactory::class, BlockedResponseFactory::class),
            new class implements DecisionSinkInterface {
                public function write(DecisionRecord $record): void
                {
                    throw new RuntimeException('database down');
                }
            },
            $this->logger(),
        );
        $failing->onTerminate(new TerminateEvent($kernel, $request, new Response()));
        self::assertContains('error: AI guard decision could not be written.', $this->logger()->lines);
        $broken = new AiGuardListener(
            $this->service(GuardRequest::class, GuardRequest::class),
            new RequestFactsFactory(new class implements CorrelationIdProviderInterface {
                public function current(): CorrelationId
                {
                    throw new RuntimeException('correlation down');
                }

                public function currentOrGenerate(): CorrelationId
                {
                    throw new RuntimeException('correlation down');
                }
            }),
            $this->service(BlockedResponseFactory::class, BlockedResponseFactory::class),
            $this->service(DecisionSinkInterface::class, DecisionSinkInterface::class),
            $this->logger(),
        );
        $event = new RequestEvent($kernel, Request::create('/kb/a', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9']), HttpKernelInterface::MAIN_REQUEST);
        $broken->onRequest($event);
        self::assertFalse($event->hasResponse());
        self::assertContains('error: AI guard failed; request allowed.', $this->logger()->lines);
        $failing->onTerminate(new TerminateEvent($kernel, $request, new Response()));
        self::assertCount(1, array_filter($this->logger()->lines, static fn (string $line): bool => str_contains($line, 'could not be written')), 'the pending decision is removed after the first terminate');
    }

    #[Test]
    public function eventsAreDispatchedOnTheHostDispatcher(): void
    {
        $this->boot();
        $this->storeRanges($this->gptRanges());
        $seen = [];
        $this->service('event_dispatcher', EventDispatcherInterface::class)->addListener(AiPolicyEnforced::class, static function (AiPolicyEnforced $event) use (&$seen): void {
            $seen[] = $event->action->value;
        });
        $this->request('/kb/a', self::GPTBOT, '203.0.113.9');
        self::assertSame(['block'], $seen);
    }

    #[Test]
    public function disabledListenerLeavesRequestsAlone(): void
    {
        $this->boot(['enabled' => false]);
        $this->storeRanges($this->gptRanges());
        self::assertSame(200, $this->request('/kb/a', self::GPTBOT, '203.0.113.9')->getStatusCode());
        self::assertFalse($this->container()->has(AiGuardListener::class));
    }

    /**
     * Ranges of GPTBot: 192.0.2.0/24.
     *
     * @return array<string, SourceRanges>
     */
    private function gptRanges(): array
    {
        $url = 'https://openai.com/gptbot.json';

        return [$url => new SourceRanges(new RangeSource($url, 'prefixes_json'), IpRangeSet::fromStrings(['192.0.2.0/24']), new DateTimeImmutable(Make::NOW), 'h')];
    }
}
