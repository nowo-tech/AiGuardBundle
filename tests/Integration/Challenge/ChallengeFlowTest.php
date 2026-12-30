<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Integration\Challenge;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Catalog\RangeSource;
use Nowo\AiGuardBundle\Domain\Catalog\SourceRanges;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Event\AiChallengeIssued;
use Nowo\AiGuardBundle\Domain\Event\AiChallengePassed;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AiGuardListener;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\BlockedResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\ExtraFieldExtension;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\FixedChallengeProvider;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\KernelTestCase;
use Nowo\AiGuardBundle\Tests\Integration\Kernel\TestKernel;
use Nowo\AiGuardBundle\Tests\Support\AltchaSolver;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

use function str_repeat;
use function strpos;
use function substr_count;

/**
 * The challenge action through a real kernel with the proof-of-work form bundle (0.2 S3): interstitial, verify
 * endpoint, pass cookie, single use, binding, expiry, tampering, zones, rotation, rate limit, open redirect, verified
 * and spoofed bots, fallbacks, observe mode, exempt endpoints and the build rules.
 */
final class ChallengeFlowTest extends KernelTestCase
{
    private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';

    private const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.3; +https://openai.com/gptbot';

    private const IP = '198.51.100.20';

    #[Test]
    public function aFieldTheHostAddsIsInTheFormAndEveryFieldAppearsOnce(): void
    {
        $this->boot([], ['challenge' => true, 'extra_form_field' => true]);
        $html   = (string) $this->send('GET', '/kb/intro')->getContent();
        $widget = strpos($html, '<altcha-widget');
        self::assertIsInt($widget);
        foreach (['zone', 'return', 'host_note'] as $field) {
            self::assertSame(1, substr_count($html, 'name="' . $field . '"'), $field);
            self::assertLessThan($widget, strpos($html, 'name="' . $field . '"'), $field . ' comes before the widget');
        }
        self::assertLessThan(strpos($html, '<button type="submit"'), $widget, 'the widget comes before the button');
        self::assertMatchesRegularExpression('~<label[^>]* for="host_note"[^>]*>Note &lt;b&gt;for us&lt;/b&gt;</label>~', $html, 'the label of the host is escaped');
        self::assertStringNotContainsString(ExtraFieldExtension::LABEL, $html);
        foreach (['zone', 'return'] as $hidden) {
            self::assertMatchesRegularExpression('~<input type="hidden" id="' . $hidden . '"~', $html);
            self::assertStringNotContainsString('for="' . $hidden . '"', $html, 'a hidden field has no label');
        }
    }

    #[Test]
    public function aBrowserSolvesTheChallengeAndPassesWithItsCookie(): void
    {
        $this->boot([], ['challenge' => true]);
        $issued = [];
        $passed = [];
        $events = $this->service('event_dispatcher', EventDispatcherInterface::class);
        $events->addListener(AiChallengeIssued::class, static function (AiChallengeIssued $event) use (&$issued): void {
            $issued[] = $event->zone->value . ':' . $event->reason->value;
        });
        $events->addListener(AiChallengePassed::class, static function (AiChallengePassed $event) use (&$passed): void {
            $passed[] = $event->zone->value;
        });
        $page = $this->send('GET', '/kb/intro?x=1');
        self::assertSame(403, $page->getStatusCode(), 'Q-AG2-12: 403');
        self::assertSame('no-store, private', $page->headers->get('Cache-Control'));
        self::assertSame('Cookie', $page->headers->get('Vary'));
        self::assertSame('noindex', $page->headers->get('X-Robots-Tag'));
        $html = (string) $page->getContent();
        self::assertStringContainsString('action="/_ai-guard/challenge"', $html);
        self::assertStringContainsString('name="zone" value="kb"', $html);
        self::assertStringContainsString('name="return" value="/kb/intro?x=1"', $html);
        self::assertStringContainsString('<altcha-widget', $html);
        self::assertStringContainsString('/_nowo/altcha/challenge?profile=ai_guard', $html);
        self::assertStringContainsString('name="' . ChallengeContext::FIELD . '"', $html);
        self::assertStringContainsString('AIG_003', $html);
        self::assertSame(['kb:zone_rule'], $issued);
        self::assertSame(1, $this->rows('ai_guard_decision', "action = 'challenge' AND would_action = 'challenge'"));

        $verified = $this->verify('kb', '/kb/intro?x=1', $this->solve());
        self::assertSame(303, $verified->getStatusCode());
        self::assertSame('/kb/intro?x=1', $verified->headers->get('Location'));
        self::assertSame('no-store, private', $verified->headers->get('Cache-Control'));
        $cookie = $this->passCookie($verified);
        self::assertTrue($cookie->isSecure());
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame('lax', $cookie->getSameSite());
        self::assertSame('/', $cookie->getPath());
        self::assertNull($cookie->getDomain());
        self::assertSame($this->clock()->now()->getTimestamp() + 1800, $cookie->getExpiresTime(), 'Q-AG2-5: 30 minutes');
        self::assertSame(['kb'], $passed);

        $pass = (string) $cookie->getValue();
        $ok   = $this->send('GET', '/kb/intro?x=1', [ChallengeResponseFactory::PASS_COOKIE => $pass]);
        self::assertSame(200, $ok->getStatusCode());
        self::assertSame(1, $this->rows('ai_guard_decision', "action = 'allow' AND would_action = 'challenge' AND reason_code = 'challenge_passed'"));
        self::assertSame(200, $this->send('GET', '/kb/other', [ChallengeResponseFactory::PASS_COOKIE => $pass], '198.51.100.99')->getStatusCode(), 'same /24 shares the pass (documented)');

        self::assertSame(403, $this->send('GET', '/kb/intro', [ChallengeResponseFactory::PASS_COOKIE => $pass], '203.0.113.20')->getStatusCode(), 'replay from another network');
        self::assertSame(403, $this->send('GET', '/kb/intro', [ChallengeResponseFactory::PASS_COOKIE => $pass], self::IP, 'Mozilla/5.0 Chrome/140.0')->getStatusCode(), 'replay from another browser');
        self::assertSame(403, $this->send('GET', '/kb/intro', [ChallengeResponseFactory::PASS_COOKIE => $pass . 'A'])->getStatusCode(), 'tampered');
        self::assertSame(403, $this->send('GET', '/kb/intro', [ChallengeResponseFactory::PASS_COOKIE => [$pass]])->getStatusCode(), 'array cookie');
        self::assertSame(429, $this->send('GET', '/other', [ChallengeResponseFactory::PASS_COOKIE => $pass])->getStatusCode(), 'a pass of another zone (status 429 configured)');

        $this->clock()->sleep(1801);
        self::assertSame(403, $this->send('GET', '/kb/intro', [ChallengeResponseFactory::PASS_COOKIE => $pass])->getStatusCode(), 'expired');
    }

    #[Test]
    public function aSolutionIsSingleUseAndWrongSolutionsFail(): void
    {
        $this->boot([], ['challenge' => true]);
        $solution = $this->solve();
        self::assertSame(303, $this->verify('kb', '/kb/a', $solution)->getStatusCode());
        $replay = $this->verify('kb', '/kb/a', $solution);
        self::assertSame(403, $replay->getStatusCode(), 'the proof of work is single use');
        self::assertStringContainsString('The check did not succeed', (string) $replay->getContent());
        self::assertSame([], $replay->headers->getCookies());
        self::assertSame(403, $this->verify('kb', '/kb/a', 'not-a-payload')->getStatusCode());
        self::assertSame(403, $this->verify('kb', '/kb/a', '')->getStatusCode());
        self::assertSame(403, $this->send('POST', '/_ai-guard/challenge', [], self::IP, self::BROWSER, ['zone' => 'kb', ChallengeContext::FIELD => ['x']])->getStatusCode());
        self::assertSame(400, $this->verify('api', '/', $this->solve())->getStatusCode(), 'a zone that did not opt in');
        self::assertSame(400, $this->verify('nope', '/', $this->solve())->getStatusCode());
        self::assertSame(400, $this->send('POST', '/_ai-guard/challenge', [], self::IP, self::BROWSER, ['zone' => ['kb']])->getStatusCode());
        self::assertSame(405, $this->send('GET', '/_ai-guard/challenge')->getStatusCode(), 'POST only; the endpoint is exempt, never challenged');
        self::assertSame(200, $this->send('GET', '/_nowo/altcha/challenge?profile=ai_guard')->getStatusCode(), 'the widget challenge endpoint is exempt');
    }

    #[Test]
    public function passesAccumulateZonesAndKeepAtMostSixteen(): void
    {
        $this->boot([], ['challenge' => true]);
        $first  = (string) $this->passCookie($this->verify('kb', '/kb/a', $this->solve()))->getValue();
        $second = (string) $this->passCookie($this->verify('other', '/other', $this->solve(), [ChallengeResponseFactory::PASS_COOKIE => $first]))->getValue();
        self::assertSame(200, $this->send('GET', '/other', [ChallengeResponseFactory::PASS_COOKIE => $second])->getStatusCode());
        self::assertSame(200, $this->send('GET', '/kb/a', [ChallengeResponseFactory::PASS_COOKIE => $second])->getStatusCode(), 'both zones in one cookie');
        $fresh = (string) $this->passCookie($this->verify('other', '/other', $this->solve(), [ChallengeResponseFactory::PASS_COOKIE => $first], '203.0.113.7'))->getValue();
        self::assertSame(403, $this->send('GET', '/kb/a', [ChallengeResponseFactory::PASS_COOKIE => $fresh], '203.0.113.7')->getStatusCode(), 'a pass of another network is not merged');
    }

    #[Test]
    public function theReturnPathIsAlwaysASameOriginPath(): void
    {
        $this->boot([], ['challenge' => true]);
        foreach (['https://evil.example/x', '//evil.example/x', '/\\evil.example', "/\t/evil.example", "/\n/evil", 'kb/a', '', '/' . str_repeat('a', 2048)] as $return) {
            self::assertSame('/', $this->verify('kb', $return, $this->solve())->headers->get('Location'), $return);
        }
        self::assertSame('/kb/a?b=c#d', $this->verify('kb', '/kb/a?b=c#d', $this->solve())->headers->get('Location'));
    }

    #[Test]
    public function theVerifyEndpointIsRateLimited(): void
    {
        $this->boot(['challenge' => ['rate_limit' => ['per_minute' => 2]]], ['challenge' => true]);
        self::assertSame(403, $this->verify('kb', '/', 'x')->getStatusCode());
        self::assertSame(403, $this->verify('kb', '/', 'x', [], '198.51.100.1')->getStatusCode());
        $limited = $this->verify('kb', '/', $this->solve(), [], '198.51.100.2');
        self::assertSame(429, $limited->getStatusCode(), 'counted per /24');
        self::assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        self::assertStringContainsString('Too many attempts', (string) $limited->getContent());
        self::assertSame(303, $this->verify('kb', '/', $this->solve(), [], '203.0.113.1')->getStatusCode(), 'another network');
    }

    #[Test]
    public function theVerifyEndpointHasASiteCeilingAgainstNetworkRotation(): void
    {
        $this->boot(['challenge' => ['rate_limit' => ['per_minute' => 5, 'global_per_minute' => 3]]], ['challenge' => true]);
        $this->service('cache.app', CacheItemPoolInterface::class)->clear();
        foreach (['2001:db8:1::1', '2001:db8:2::1', '2001:db8:3::1'] as $ip) {
            self::assertSame(403, $this->verify('kb', '/', 'x', [], $ip)->getStatusCode(), $ip);
        }
        $limited = $this->verify('kb', '/', $this->solve(), [], '2001:db8:4::1');
        self::assertSame(429, $limited->getStatusCode(), 'ZNS-L2: a fresh /48 does not get past the site ceiling');
        self::assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
    }

    #[Test]
    public function keysRotateWithAWindowForThePreviousKey(): void
    {
        $this->boot([], ['challenge' => true]);
        $old = (string) $this->passCookie($this->verify('kb', '/kb/a', $this->solve()))->getValue();
        $this->boot(['challenge' => ['key_id' => 'k2', 'secret' => 'the-next-pass-secret-of-32-bytes-or-more', 'previous' => ['k1' => TestKernel::PASS_SECRET]]], ['challenge' => true]);
        self::assertSame(200, $this->send('GET', '/kb/a', [ChallengeResponseFactory::PASS_COOKIE => $old])->getStatusCode(), 'the previous key is accepted during the rotation');
        $new = (string) $this->passCookie($this->verify('kb', '/kb/a', $this->solve(), [ChallengeResponseFactory::PASS_COOKIE => $old]))->getValue();
        $this->boot(['challenge' => ['key_id' => 'k2', 'secret' => 'the-next-pass-secret-of-32-bytes-or-more']], ['challenge' => true]);
        self::assertSame(403, $this->send('GET', '/kb/a', [ChallengeResponseFactory::PASS_COOKIE => $old])->getStatusCode(), 'the retired key is refused');
        self::assertSame(200, $this->send('GET', '/kb/a', [ChallengeResponseFactory::PASS_COOKIE => $new])->getStatusCode());
    }

    #[Test]
    public function verifiedBotsAreNeverChallengedAndSpoofedOnesAreBlocked(): void
    {
        $this->boot([], ['challenge' => true]);
        $url = 'https://openai.com/gptbot.json';
        $this->storeRanges([$url => new SourceRanges(new RangeSource($url, 'prefixes_json'), IpRangeSet::fromStrings(['192.0.2.0/24']), new DateTimeImmutable(Make::NOW), 'h')]);
        self::assertSame(200, $this->send('GET', '/other', [], '192.0.2.44', self::GPTBOT)->getStatusCode(), 'verified: logged, not challenged');
        self::assertSame(1, $this->rows('ai_guard_decision', "verdict_class = 'verified_bot' AND action = 'log' AND reason_code = 'verified_no_challenge'"));
        $spoofed = $this->send('GET', '/other', [], '203.0.113.9', self::GPTBOT);
        self::assertSame(403, $spoofed->getStatusCode());
        self::assertStringContainsString('AIG_001', (string) $spoofed->getContent());
        self::assertSame(1, $this->rows('ai_guard_decision', "verdict_class = 'spoofed_bot' AND action = 'block' AND reason_code = 'challenge_refused'"));
    }

    #[Test]
    public function requestsThatCannotShowTheInterstitialGetTheFallback(): void
    {
        $this->boot(['zones' => ['kb' => ['scoring' => ['medium_at' => 0.3, 'high_at' => 0.5]]]], ['challenge' => true, 'detector' => true]);
        self::assertSame(200, $this->send('POST', '/kb/a')->getStatusCode(), 'kb fallback: log');
        self::assertSame(200, $this->send('GET', '/kb/a', [], self::IP, self::BROWSER, [], ['HTTP_ACCEPT' => 'application/json'])->getStatusCode());
        self::assertSame(2, $this->rows('ai_guard_decision', "action = 'log' AND would_action = 'challenge' AND reason_code = 'challenge_fallback'"));
        self::assertSame(403, $this->send('POST', '/other')->getStatusCode(), 'other fallback: block');
        self::assertSame(429, $this->send('HEAD', '/other')->getStatusCode(), 'HEAD gets the interstitial');
        $headless = $this->send('GET', '/kb/a', [], '198.51.100.3', 'Mozilla/5.0 HeadlessChrome/140.0');
        self::assertSame(403, $headless->getStatusCode(), 'Q-AG2-1: an evidence-only block becomes a challenge once the zone opted in');
        self::assertSame(1, $this->rows('ai_guard_decision', "verdict_class = 'suspected_automation' AND action = 'challenge' AND reason_code = 'evidence_downgrade'"));
    }

    #[Test]
    public function observeZonesOnlyRecordWouldChallenge(): void
    {
        $this->boot(['zones' => ['kb' => ['mode' => 'observe']]], ['challenge' => true]);
        self::assertSame(200, $this->send('GET', '/kb/a')->getStatusCode());
        self::assertSame(1, $this->rows('ai_guard_decision', "action = 'log' AND would_action = 'challenge'"));
    }

    #[Test]
    public function aZoneWithoutTheOptInKeepsTheOldBehaviour(): void
    {
        $this->boot(['zones' => ['kb' => ['scoring' => ['medium_at' => 0.3, 'high_at' => 0.5]]]], ['detector' => true]);
        self::assertSame(200, $this->send('GET', '/kb/a', [], '198.51.100.3', 'Mozilla/5.0 HeadlessChrome/140.0')->getStatusCode(), 'evidence alone is still only logged');
        self::assertSame(404, $this->send('POST', '/_ai-guard/challenge')->getStatusCode(), 'no verify route without an opted-in zone');
    }

    #[Test]
    public function theBuildFailsWithoutWhatTheChallengeNeeds(): void
    {
        foreach ([
            [[], ['challenge' => true, 'no_altcha' => true], 'register Nowo\AltchaTypeBundle'],
            [[], ['challenge' => true, 'no_replay' => true], 'replay_protection'],
            [[], ['challenge' => true, 'no_assets' => true], 'symfony/asset'],
            [['challenge' => ['secret' => 'short']], ['challenge' => true], 'challenge.secret: use at least 32 bytes'],
            [['challenge' => ['previous' => ['k0' => 'short']]], ['challenge' => true], 'challenge.previous.k0: use at least 32 bytes'],
        ] as [$config, $features, $message]) {
            try {
                $this->boot($config, $features, 'standard', false);
                self::fail('built: ' . $message);
            } catch (Throwable $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function theDefaultProfileIsDeclaredForTheHost(): void
    {
        $this->boot([], ['challenge' => true, 'altcha_default_profile' => true]);
        $registry = $this->service('Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry', AltchaTypeProfileRegistry::class);
        self::assertSame(5000, $registry->get('ai_guard')['cost']);
        $this->boot(['challenge' => ['altcha_profile' => 'guard_two']], ['challenge' => true, 'altcha_default_profile' => true]);
        $registry = $this->service('Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry', AltchaTypeProfileRegistry::class);
        self::assertTrue($registry->has('guard_two'));
        self::assertStringContainsString('profile=guard_two', (string) $this->send('GET', '/kb/a')->getContent());
    }

    #[Test]
    public function aHostProviderReplacesTheProofOfWorkBundle(): void
    {
        $this->boot(['challenge' => ['provider' => 'test.challenge_provider']], ['challenge' => true, 'no_altcha' => true]);
        $page = $this->send('GET', '/kb/a', [], self::IP, self::BROWSER, [], [], ['csp_nonce' => 'n0nce']);
        self::assertStringContainsString('data-host-widget="kb" data-nonce="n0nce"', (string) $page->getContent());
        self::assertSame(303, $this->verify('kb', '/kb/a', 'solved')->getStatusCode());
        self::assertSame(403, $this->verify('kb', '/kb/a', 'wrong')->getStatusCode());
        self::assertSame(404, $this->send('GET', '/_nowo/altcha/challenge')->getStatusCode(), 'no proof-of-work bundle route');
    }

    #[Test]
    public function aWeakEnvironmentSecretRefusesToIssuePasses(): void
    {
        $this->boot(['challenge' => ['provider' => 'test.challenge_provider', 'secret' => '%env(default:test.weak_secret:AI_GUARD_TEST_UNSET_SECRET)%']], ['challenge' => true, 'no_altcha' => true]);
        $answer = $this->verify('kb', '/kb/a', 'solved');
        self::assertSame(403, $answer->getStatusCode());
        self::assertSame([], $answer->headers->getCookies());
        self::assertContains('error: AI guard challenge pass could not be issued.', $this->logger()->lines);
    }

    #[Test]
    public function aBrokenWidgetAppliesTheZoneFallback(): void
    {
        $this->boot(['challenge' => ['provider' => 'test.challenge_provider']], ['challenge' => true, 'no_altcha' => true]);
        $kernel    = $this->service('http_kernel', HttpKernelInterface::class);
        $broken    = new ChallengeResponseFactory(new FixedChallengeProvider(true), '/_ai-guard/challenge');
        $listeners = [
            new AiGuardListener($this->service(GuardRequest::class, GuardRequest::class), $this->service(RequestFactsFactory::class, RequestFactsFactory::class), $this->service(BlockedResponseFactory::class, BlockedResponseFactory::class), $this->service(DecisionSinkInterface::class, DecisionSinkInterface::class), $this->logger(), $broken),
            new AiGuardListener($this->service(GuardRequest::class, GuardRequest::class), $this->service(RequestFactsFactory::class, RequestFactsFactory::class), $this->service(BlockedResponseFactory::class, BlockedResponseFactory::class), $this->service(DecisionSinkInterface::class, DecisionSinkInterface::class), $this->logger()),
        ];
        foreach ($listeners as $listener) {
            $kb = new RequestEvent($kernel, Request::create('/kb/a', 'GET', [], [], [], ['REMOTE_ADDR' => self::IP, 'HTTP_USER_AGENT' => self::BROWSER]), HttpKernelInterface::MAIN_REQUEST);
            $listener->onRequest($kb);
            self::assertFalse($kb->hasResponse(), 'fallback log: the request passes');
            $other = new RequestEvent($kernel, Request::create('/other', 'GET', [], [], [], ['REMOTE_ADDR' => self::IP, 'HTTP_USER_AGENT' => self::BROWSER]), HttpKernelInterface::MAIN_REQUEST);
            $listener->onRequest($other);
            self::assertSame(403, $other->getResponse()?->getStatusCode(), 'fallback block: the 403 page');
        }
        self::assertContains('error: AI guard challenge could not be shown; zone fallback applied.', $this->logger()->lines);
    }

    /**
     * A solved payload for the `ai_guard` profile of the test kernel.
     */
    private function solve(): string
    {
        return AltchaSolver::payload();
    }

    /**
     * Posts a solution to the verify endpoint.
     *
     * @param array<string, mixed> $cookies
     */
    private function verify(string $zone, string $return, string $solution, array $cookies = [], string $ip = self::IP): Response
    {
        return $this->send('POST', '/_ai-guard/challenge', $cookies, $ip, self::BROWSER, ['zone' => $zone, 'return' => $return, ChallengeContext::FIELD => $solution]);
    }

    /**
     * The pass cookie of a response.
     */
    private function passCookie(Response $response): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === ChallengeResponseFactory::PASS_COOKIE) {
                return $cookie;
            }
        }
        self::fail('no pass cookie');
    }

    /**
     * Sends one request through the kernel, `kernel.terminate` included.
     *
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $post
     * @param array<string, string> $server
     * @param array<string, string> $attributes
     */
    private function send(string $method, string $uri, array $cookies = [], string $ip = self::IP, string $userAgent = self::BROWSER, array $post = [], array $server = [], array $attributes = []): Response
    {
        self::assertNotNull($this->kernel);
        $request = Request::create($uri, $method, $post, $cookies, [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $userAgent] + $server);
        foreach ($attributes as $name => $value) {
            $request->attributes->set($name, $value);
        }
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
