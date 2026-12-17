<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Worker;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;

use function gc_collect_cycles;
use function memory_get_usage;
use function sprintf;

/**
 * REQ-RUNTIME-002 / contract section 15.1 (FrankenPHP worker, kernel reset off): one booted kernel serves 5,000
 * requests of two tenants with different overrides and of no tenant, the vendor ranges are swapped mid-run, every
 * answer matches its own request, nothing is left on a request after `kernel.terminate`, and memory stays flat.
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
