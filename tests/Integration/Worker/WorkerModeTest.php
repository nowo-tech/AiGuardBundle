<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Worker;

use Nowo\AiGuardBundle\Application\Policy\AllowlistManager;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryKind;
use Nowo\AiGuardBundle\Domain\Allow\AllowSnapshotEntry;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;
use Nowo\AiGuardBundle\Infrastructure\Allowlist\AllowSnapshotFile;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\AltchaSolver;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function gc_collect_cycles;
use function memory_get_usage;
use function sprintf;

/**
 * REQ-RUNTIME-002 / contract section 15.1 (FrankenPHP worker, kernel reset off): one booted kernel serves 5,000
 * requests of two tenants with different overrides and of no tenant, the vendor ranges are swapped mid-run, every
 * answer matches its own request, nothing is left on a request after `kernel.terminate`, and memory stays flat. 0.2
 * S2: database allow entries created, revoked and compiled by another node reach the same booted kernel after the
 * refresh time, with no stale snapshot kept across requests. 0.2 S3: two visitors with different networks, browsers
 * and pass cookies in one kernel; a pass never helps another visitor.
 */
final class WorkerModeTest extends KernelTestCase
{
    private const ITERATIONS = 5000;

    private const SWAP_AT = 2500;

    private const WARM_UP = 500;

    private const GPTBOT = 'Mozilla/5.0 (compatible; GPTBot/1.3; +https://openai.com/gptbot)';

    #[Test]
    public function oneKernelServesManyTenantsWithoutLeaks(): void
    {
        $this->boot([], ['tenants' => true, 'no_debug' => true]);
        $this->storeRanges($this->ranges('192.0.2.0/24'));
        $kernel = $this->kernel;
        self::assertNotNull($kernel);
        $verified = '192.0.2.5';
        $baseline = 0;
        $statuses = ['blocked' => 0, 'passed' => 0, 'quiet' => 0];
        for ($i = 0; $i < self::ITERATIONS; ++$i) {
            if ($i === self::WARM_UP) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
            if ($i === self::SWAP_AT) {
                $this->storeRanges($this->ranges('198.51.100.0/24'));
                $this->clock()->sleep(6);
                $verified = '198.51.100.5';
            }
            [$host, $ua, $ip, $expected] = match ($i % 6) {
                0       => ['open.example.com', self::GPTBOT, '203.0.113.9', 403],
                1       => ['open.example.com', self::GPTBOT, $verified, 200],
                2       => ['quiet.example.com', self::GPTBOT, $verified, 200],
                3       => ['www.example.com', self::GPTBOT, $verified, 403],
                4       => ['quiet.example.com', 'Mozilla/5.0 Firefox/140.0', '203.0.113.9', 200],
                default => ['www.example.com', self::GPTBOT, $i >= self::SWAP_AT ? '192.0.2.5' : '198.51.100.5', 403],
            };
            $request  = Request::create('http://' . $host . '/kb/page', 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
            $response = $kernel->handle($request);
            self::assertSame($expected, $response->getStatusCode(), sprintf('iteration %d (%s, %s)', $i, $host, $ip));
            $kernel->terminate($request, $response);
            self::assertFalse($request->attributes->has('_nowo_ai_guard_pending'), 'nothing pending after terminate');
            self::assertTrue($request->attributes->has(AiGuardListener::VERDICT_ATTRIBUTE));
            ++$statuses[$expected === 403 ? 'blocked' : 'passed'];
            $statuses['quiet'] += $i % 6 === 2 ? 1 : 0;
        }
        gc_collect_cycles();
        $growth = memory_get_usage() - $baseline;
        self::assertLessThan(2 * 1024 * 1024, $growth, sprintf('memory grew by %d bytes', $growth));
        self::assertSame(self::ITERATIONS, TestDatabase::number($this->connection()->fetchOne('SELECT SUM(hits) FROM nowo_ai_guard_daily_stat')));
        self::assertSame($statuses['blocked'], $this->rows('ai_guard_decision', "action = 'block'"));
        self::assertSame(0, $this->rows('ai_guard_decision', "tenant_ref = 'open' AND verdict_class = 'verified_bot' AND action <> 'allow'"));
        self::assertSame($statuses['quiet'], $this->rows('ai_guard_decision', "tenant_ref = 'quiet' AND action = 'log' AND would_action = 'block'"));
        self::assertSame(self::ITERATIONS, $statuses['blocked'] + $statuses['passed']);
    }

    #[Test]
    public function allowEntriesReachEveryWorkerWithoutStaleState(): void
    {
        $this->boot([], ['allowlist' => true, 'no_debug' => true]);
        $this->storeRanges($this->ranges('192.0.2.0/24'));
        $kernel = $this->kernel;
        self::assertNotNull($kernel);
        $manager  = $this->service(AllowlistManager::class, AllowlistManager::class);
        $file     = new AllowSnapshotFile($kernel->allowlist());
        $expected = 403;
        $entry    = null;
        $baseline = 0;
        $blocked  = 0;
        for ($i = 0; $i < 1200; ++$i) {
            if ($i === 100) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
            if ($i === 300) {
                // an admin on this node: compiled at once, read by the worker after the refresh time
                $entry = $manager->create(AllowEntryKind::Cidr, '192.0.2.0/24', 'kb', null, 'Partner', 5, new ActorRef('admin'));
                $this->clock()->sleep(6);
                $expected = 200;
            }
            if ($i === 600) {
                self::assertNotNull($entry);
                $manager->revoke($entry->id, $entry->version, new ActorRef('admin'));
                $this->clock()->sleep(6);
                $expected = 403;
            }
            if ($i === 900) {
                // another node compiled a new file (scheduled compile): this worker swaps to it
                $file->save([new AllowSnapshotEntry('other-node', AllowEntryKind::Operator, 'openai', null, null, $this->clock()->now()->getTimestamp() + 3600)]);
                $this->clock()->sleep(6);
                $expected = 200;
            }
            $ip       = $i % 2 === 0 ? '192.0.2.5' : '192.0.2.77';
            $request  = Request::create('http://www.example.com/kb/page', 'GET', [], [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => self::GPTBOT]);
            $response = $kernel->handle($request);
            self::assertSame($expected, $response->getStatusCode(), sprintf('iteration %d', $i));
            $kernel->terminate($request, $response);
            $blocked += $expected === 403 ? 1 : 0;
            // a spoofed claim never passes, whatever the entries
            if ($i % 50 === 0) {
                $spoofed = Request::create('http://www.example.com/kb/page', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => self::GPTBOT]);
                $answer  = $kernel->handle($spoofed);
                self::assertSame(403, $answer->getStatusCode());
                $kernel->terminate($spoofed, $answer);
                ++$blocked;
            }
        }
        gc_collect_cycles();
        $growth = memory_get_usage() - $baseline;
        self::assertLessThan(2 * 1024 * 1024, $growth, sprintf('memory grew by %d bytes', $growth));
        self::assertSame($blocked, $this->rows('ai_guard_decision', "action = 'block'"));
    }

    #[Test]
    public function passesNeverLeakBetweenVisitorsOfOneWorker(): void
    {
        $this->boot([], ['challenge' => true, 'no_debug' => true]);
        $kernel = $this->kernel;
        self::assertNotNull($kernel);
        $send = static function (string $method, string $uri, string $ip, string $ua, array $cookies = [], array $post = []) use ($kernel): Response {
            $request  = Request::create('http://www.example.com' . $uri, $method, $post, $cookies, [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            self::assertFalse($request->attributes->has('_nowo_ai_guard_pending'));

            return $response;
        };
        $passOf = static function (Response $response): string {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getName() === ChallengeResponseFactory::PASS_COOKIE) {
                    return (string) $cookie->getValue();
                }
            }
            self::fail('no pass');
        };
        $alice     = ['192.0.2.5', 'Mozilla/5.0 Firefox/140.0'];
        $bob       = ['203.0.113.9', 'Mozilla/5.0 Chrome/140.0'];
        $alicePass = $passOf($send('POST', '/_ai-guard/challenge', ...[...$alice, [], ['zone' => 'kb', 'return' => '/kb/page', ChallengeContext::FIELD => AltchaSolver::payload()]]));
        $bobPass   = null;
        $baseline  = 0;
        for ($i = 0; $i < 1500; ++$i) {
            if ($i === 100) {
                gc_collect_cycles();
                $baseline = memory_get_usage();
            }
            if ($i === 750) {
                $bobPass = $passOf($send('POST', '/_ai-guard/challenge', ...[...$bob, [], ['zone' => 'kb', 'return' => '/kb/page', ChallengeContext::FIELD => AltchaSolver::payload()]]));
            }
            [$who, $cookie, $expected] = match ($i % 4) {
                0       => [$alice, $alicePass, 200],
                1       => [$bob, $alicePass, 403],
                2       => [$bob, $bobPass, $bobPass === null ? 403 : 200],
                default => [$alice, null, 403],
            };
            $response = $send('GET', '/kb/page', $who[0], $who[1], $cookie === null ? [] : [ChallengeResponseFactory::PASS_COOKIE => $cookie]);
            self::assertSame($expected, $response->getStatusCode(), sprintf('iteration %d', $i));
        }
        gc_collect_cycles();
        $growth = memory_get_usage() - $baseline;
        self::assertLessThan(2 * 1024 * 1024, $growth, sprintf('memory grew by %d bytes', $growth));
        self::assertSame(375 + 188, $this->rows('ai_guard_decision', "reason_code = 'challenge_passed'"));
    }

    /**
     * GPTBot ranges.
     *
     * @return array<string, SourceRanges>
     */
    private function ranges(string $cidr): array
    {
        $url = 'https://openai.com/gptbot.json';

        return [$url => new SourceRanges(new RangeSource($url, 'prefixes_json'), IpRangeSet::fromStrings([$cidr]), $this->clock()->now(), $cidr)];
    }
}
