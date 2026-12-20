<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Admin;

use Nowo\AiGuardBundle\Infrastructure\Symfony\Controller\SimulatorController;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_fill;
use function array_key_first;
use function base64_encode;
use function html_entity_decode;
use function implode;
use function preg_match;

/**
 * 0.2.1 S7: the simulator page (contract section 19) through the kernel: off by default, manage permission, CSRF,
 * the request-path verdict and decision for the given User-Agent, address and path, nothing stored or counted, every
 * value escaped, invalid fields refused on the form.
 */
final class SimulatorUiTest extends KernelTestCase
{
    /** Admin pages and the simulator on; `viewer` may look at the pages, only `admin` may simulate. */
    private const UI = [
        'ui'       => ['enabled' => true, 'simulator' => true],
        'security' => ['access_roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'manage_roles' => ['ROLE_ADMIN']],
        'catalog'  => ['file' => __DIR__ . '/../../Fixtures/catalog-rdns.json'],
    ];

    private const PATH = '/admin/ai-guard/simulator';

    /** @var array<string, string> cookies of the current session */
    private array $cookies = [];

    #[Test]
    public function itIsOffByDefaultAndNeedsTheManagePermission(): void
    {
        $this->boot(['ui' => ['enabled' => true]], ['ui' => true]);
        self::assertSame(404, $this->send('GET', self::PATH)->getStatusCode());
        self::assertFalse($this->container()->has(SimulatorController::class));
        self::assertStringNotContainsString(self::PATH, (string) $this->send('GET', '/admin/ai-guard/')->getContent());

        $this->boot(self::UI, ['ui' => true]);
        self::assertSame(403, $this->send('GET', self::PATH, [], 'viewer')->getStatusCode());
        self::assertSame(403, $this->send('GET', self::PATH, [], null)->getStatusCode());
        $page = $this->send('GET', self::PATH);
        self::assertSame(200, $page->getStatusCode());
        self::assertSame('noindex', $page->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        self::assertStringContainsString('data-testid="ai-guard-simulator"', (string) $page->getContent());
        self::assertStringNotContainsString('data-testid="ai-guard-simulation"', (string) $page->getContent());
        self::assertStringContainsString(self::PATH, (string) $this->send('GET', '/admin/ai-guard/')->getContent());
    }

    #[Test]
    public function itShowsTheVerdictAndDecisionAndStoresNothing(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        $decisions = $this->rows('ai_guard_decision');
        $stats     = $this->rows('ai_guard_daily_stat');
        $page      = $this->simulate(['ua' => 'AcmeLister/1.0 <script>alert(1)</script>', 'ip' => '192.0.2.10', 'method' => 'GET', 'host' => '', 'path' => '/kb/page?x=1', 'route' => '', 'headers' => "accept: text/html\r\nsec-fetch-mode: navigate"]);
        $html      = (string) $page->getContent();
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-simulation"', $html);
        self::assertStringContainsString('declared_bot', $html);
        self::assertStringContainsString('acme.lister', $html);
        self::assertStringContainsString('kb (enforce)', $html);
        self::assertStringContainsString('block', $html);
        self::assertStringContainsString('UA_TOKEN:acme.lister', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertSame($decisions, $this->rows('ai_guard_decision'));
        self::assertSame($stats, $this->rows('ai_guard_daily_stat'));

        $human = (string) $this->simulate(['ua' => 'Mozilla/5.0', 'ip' => '', 'method' => 'POST', 'host' => 'www.example.com', 'path' => '/kb/page', 'route' => 'kb_show', 'headers' => ''])->getContent();
        self::assertStringContainsString('data-field="class"', $human);

        $exempt = $this->simulate(['ua' => 'AcmeLister/1.0', 'ip' => '192.0.2.10', 'method' => 'GET', 'path' => '/health']);
        self::assertSame(200, $exempt->getStatusCode());
        self::assertStringContainsString('data-testid="ai-guard-simulation-none"', (string) $exempt->getContent());
        self::assertSame($decisions, $this->rows('ai_guard_decision'));
    }

    #[Test]
    public function invalidFieldsAndForgedTokensAreRefused(): void
    {
        $this->boot(self::UI, ['ui' => true]);
        foreach ([
            ['ip' => 'nope'],
            ['host' => 'bad host'],
            ['path' => 'no-slash'],
            ['path' => '/with space'],
            ['route' => 'a b'],
            ['headers' => 'x-forwarded-for: 192.0.2.1'],
            ['headers' => 'no colon'],
            ['headers' => 'accept:'],
            ['headers' => implode("\n", array_fill(0, 11, 'accept: x'))],
        ] as $field) {
            $page = $this->simulate($field + ['ua' => 'AcmeLister/1.0', 'ip' => '192.0.2.10', 'method' => 'GET', 'path' => '/kb/page']);
            self::assertSame(422, $page->getStatusCode(), (string) array_key_first($field));
            self::assertStringNotContainsString('data-testid="ai-guard-simulation"', (string) $page->getContent());
        }
        $forged = $this->send('POST', self::PATH, ['ai_guard_simulator' => ['ua' => 'AcmeLister/1.0', 'method' => 'GET', 'path' => '/kb/page', '_token' => 'forged']]);
        self::assertSame(422, $forged->getStatusCode());
        self::assertSame(403, $this->send('POST', self::PATH, ['ai_guard_simulator' => ['path' => '/kb/page']], 'viewer')->getStatusCode());
    }

    /**
     * Loads the form, then posts it with its CSRF token.
     *
     * @param array<string, string> $fields
     */
    private function simulate(array $fields): Response
    {
        $page = (string) $this->send('GET', self::PATH)->getContent();
        self::assertSame(1, preg_match('/name="ai_guard_simulator\[_token\]"[^>]*value="([^"]*)"|value="([^"]*)"[^>]*name="ai_guard_simulator\[_token\]"/', $page, $match));
        $token = $match[1] !== '' ? $match[1] : ($match[2] ?? '');

        return $this->send('POST', self::PATH, ['ai_guard_simulator' => $fields + ['_token' => html_entity_decode($token)]]);
    }

    /**
     * Sends one request (as a user, or anonymous), keeping the session cookie.
     *
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $uri, array $body = [], ?string $user = 'admin'): Response
    {
        self::assertNotNull($this->kernel);
        $server   = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'Mozilla/5.0'] + ($user === null ? [] : ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($user . ':pw')]);
        $request  = Request::create($uri, $method, $body, $this->cookies, [], $server);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return $response;
    }
}
