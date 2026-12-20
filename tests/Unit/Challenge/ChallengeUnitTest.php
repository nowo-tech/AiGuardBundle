<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Challenge;

use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Application\Challenge\ChallengeGate;
use Nowo\AiGuardBundle\Application\Challenge\PassIssuer;
use Nowo\AiGuardBundle\Application\Challenge\ReturnPath;
use Nowo\AiGuardBundle\Application\PolicyEvaluator;
use Nowo\AiGuardBundle\Bridge\Altcha\AltchaChallengeProvider;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Challenge\PassToken;
use Nowo\AiGuardBundle\Domain\Event\AiChallengePassed;
use Nowo\AiGuardBundle\Domain\Exception\ChallengeException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Allowlist;
use Nowo\AiGuardBundle\Domain\Policy\Rule;
use Nowo\AiGuardBundle\Domain\Policy\RuleCondition;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Domain\Port\AiGuardConfigProviderInterface;
use Nowo\AiGuardBundle\Infrastructure\Challenge\HmacPassTokenCodec;
use Nowo\AiGuardBundle\Infrastructure\Symfony\DependencyInjection\ChallengeDefinitions;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealLinker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeRateLimiter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\FixedChallengeProvider;
use Nowo\AiGuardBundle\Tests\Fixtures\Host\RecordingLogger;
use Nowo\AiGuardBundle\Tests\Support\Make;
use Nowo\AiGuardBundle\Tests\Support\RecordingDispatcher;
use Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry;
use Nowo\AltchaTypeBundle\Service\AltchaVerifierInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

use function base64_encode;
use function hash;
use function hash_hmac;
use function implode;
use function range;
use function rtrim;
use function str_repeat;
use function strtr;

/**
 * The challenge pieces on their own (0.2 S3): pass codec, pass value, gate, issuer, return path, rate limiter,
 * provider markup, interstitial without Twig.
 */
final class ChallengeUnitTest extends TestCase
{
    private const SECRET = 'a-pass-secret-of-at-least-32-bytes-long';

    private const UA = 'Mozilla/5.0 Firefox/140.0';

    #[Test]
    public function passesAreBoundSignedAndExpire(): void
    {
        $codec   = new HmacPassTokenCodec('k1', self::SECRET);
        $binding = new PassBinding('198.51.100.20', self::UA);
        $value   = $codec->encode(new PassToken('k1', ['kb', 'docs', 'kb'], 2000), $binding);
        $token   = $codec->decode($value, $binding, 1000);
        self::assertInstanceOf(PassToken::class, $token);
        self::assertSame(['docs', 'kb'], $token->zones);
        self::assertSame('k1', $token->keyId);
        self::assertTrue($token->covers('kb', 1999));
        self::assertFalse($token->covers('kb', 2000));
        self::assertFalse($token->covers('api', 1000));
        self::assertNotNull($codec->decode($value, new PassBinding('198.51.100.250', self::UA), 1000), 'same /24');
        self::assertNull($codec->decode($value, new PassBinding('198.51.101.20', self::UA), 1000), 'other /24');
        self::assertNull($codec->decode($value, new PassBinding('198.51.100.20', 'Mozilla/5.0 Chrome/140.0'), 1000), 'other browser');
        self::assertNull($codec->decode($value, new PassBinding('', self::UA), 1000), 'no address');
        self::assertNull($codec->decode($value, $binding, 2000), 'expired');
        $v6 = $codec->encode(new PassToken('k1', ['kb'], 2000), new PassBinding('2001:db8:1:2::1', self::UA));
        self::assertNotNull($codec->decode($v6, new PassBinding('2001:db8:1:ffff::9', self::UA), 1000), 'same /48');
        self::assertNull($codec->decode($v6, new PassBinding('2001:db8:2::1', self::UA), 1000));
        self::assertSame(
            $codec->decode($value, new PassBinding('198.51.100.20', self::UA . str_repeat('x', 600)), 1000),
            $codec->decode($value, new PassBinding('198.51.100.20', self::UA . str_repeat('x', 600) . 'y'), 1000),
            'the User-Agent is cut like the request facts',
        );
    }

    #[Test]
    public function forgedTamperedAndMalformedPassesAreRefused(): void
    {
        $codec   = new HmacPassTokenCodec('k1', self::SECRET);
        $binding = new PassBinding('198.51.100.20', self::UA);
        $mac     = static fn (string $secret, string $kid, string $zones, string $exp): string => self::b64(hash_hmac('sha256', implode('|', ['nowo-ai-guard/pass/v1', $kid, $zones, $exp, hash('sha256', '198.51.100.0/24'), hash('sha256', self::UA)]), $secret, true));
        $forge   = static fn (string $version, string $kid, string $zones, string $exp, string $mac): string => self::b64(implode('.', [$version, $kid, $zones, $exp, $mac]));
        self::assertNotNull($codec->decode($forge('v1', 'k1', 'kb', '2000', $mac(self::SECRET, 'k1', 'kb', '2000')), $binding, 1000), 'the reference format');
        foreach ([
            'extended'        => $forge('v1', 'k1', 'kb', '9000', $mac(self::SECRET, 'k1', 'kb', '2000')),
            'more zones'      => $forge('v1', 'k1', 'api~kb', '2000', $mac(self::SECRET, 'k1', 'kb', '2000')),
            'other key'       => $forge('v1', 'k1', 'kb', '2000', $mac('another-secret-of-at-least-32-bytes!!', 'k1', 'kb', '2000')),
            'unknown key id'  => $forge('v1', 'k9', 'kb', '2000', $mac(self::SECRET, 'k9', 'kb', '2000')),
            'version'         => $forge('v2', 'k1', 'kb', '2000', $mac(self::SECRET, 'k1', 'kb', '2000')),
            'expiry text'     => $forge('v1', 'k1', 'kb', '2e3', $mac(self::SECRET, 'k1', 'kb', '2e3')),
            'empty expiry'    => $forge('v1', 'k1', 'kb', '', $mac(self::SECRET, 'k1', 'kb', '')),
            'long expiry'     => $forge('v1', 'k1', 'kb', '1234567890123', $mac(self::SECRET, 'k1', 'kb', '1234567890123')),
            'bad zone signed' => $forge('v1', 'k1', 'Kb', '2000', $mac(self::SECRET, 'k1', 'Kb', '2000')),
            'parts'           => self::b64('v1.k1.kb.2000'),
            'not base64url'   => 'a+b/c=',
            'not base64'      => 'A',
            'empty'           => '',
            'too long'        => str_repeat('A', 2049),
        ] as $case => $value) {
            self::assertNull($codec->decode($value, $binding, 1000), $case);
        }
    }

    #[Test]
    public function keysRotateAndWeakKeysAreRefused(): void
    {
        $binding = new PassBinding('198.51.100.20', self::UA);
        $old     = (new HmacPassTokenCodec('k1', self::SECRET))->encode(new PassToken('k1', ['kb'], 2000), $binding);
        $next    = new HmacPassTokenCodec('k2', 'the-next-secret-of-at-least-32-bytes!', ['k1' => self::SECRET]);
        self::assertSame('k1', $next->decode($old, $binding, 1000)?->keyId);
        self::assertNull((new HmacPassTokenCodec('k2', 'the-next-secret-of-at-least-32-bytes!', ['k1' => 'short']))->decode($old, $binding, 1000), 'a weak previous key is ignored');
        self::assertNull((new HmacPassTokenCodec('k1', 'short'))->decode($old, $binding, 1000), 'a weak current key is ignored');
        try {
            (new HmacPassTokenCodec('k1', 'short'))->encode(new PassToken('k1', ['kb'], 2000), $binding);
            self::fail('weak');
        } catch (ChallengeException $exception) {
            self::assertStringContainsString('at least 32 bytes', $exception->getMessage());
        }
        $this->expectException(ChallengeException::class);
        $this->expectExceptionMessage('client address');
        (new HmacPassTokenCodec('k1', self::SECRET))->encode(new PassToken('k1', ['kb'], 2000), new PassBinding('', self::UA));
    }

    #[Test]
    public function passTokensAndZoneChallengesValidateTheirValues(): void
    {
        foreach ([[], range(1, 17), ['Kb']] as $zones) {
            try {
                new PassToken('k1', $zones === range(1, 17) ? array_map(static fn (int $i): string => 'z' . $i, $zones) : $zones, 1);
                self::fail('accepted');
            } catch (InvalidValueException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([[Action::Allow, 403], [Action::Log, 404]] as [$fallback, $status]) {
            try {
                new ZoneChallenge($fallback, $status);
                self::fail('accepted');
            } catch (InvalidValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function theGateSettlesChallenges(): void
    {
        $codec  = new HmacPassTokenCodec('k1', self::SECRET);
        $gate   = new ChallengeGate($codec);
        $zone   = $this->zone(new ZoneChallenge(Action::Block));
        $facts  = Make::facts(self::UA, '198.51.100.20');
        $pass   = $codec->encode(new PassToken('k1', ['kb'], 2000), new PassBinding('198.51.100.20', self::UA));
        $settle = static fn (Decision $d, ?Zone $z = null, ?string $p = null, bool $html = true, string $method = 'GET'): Decision => $gate->settle($d, $z ?? $zone, Make::facts(self::UA, '198.51.100.20', method: $method), $p, $html, 1000);
        $block  = $this->decision(VerdictClass::Unknown, Action::Block, Action::Block);
        self::assertSame($block, $settle($block, null, $pass), 'a pass never changes a block');
        $unknown = $this->decision(VerdictClass::Unknown, Action::Challenge, Action::Challenge);
        self::assertSame($unknown, $settle($unknown));
        self::assertSame([Action::Allow, Action::Challenge, ReasonCode::ChallengePassed], self::parts($settle($unknown, null, $pass)));
        self::assertSame($unknown, $settle($unknown, null, 'garbage'));
        self::assertSame($unknown, $settle($unknown, null, ''));
        self::assertSame([Action::Block, Action::Challenge, ReasonCode::ChallengeFallback], self::parts($settle($unknown, null, null, true, 'POST')));
        self::assertSame([Action::Block, Action::Challenge, ReasonCode::ChallengeFallback], self::parts($settle($unknown, null, null, false)), 'prefers JSON');
        self::assertSame($unknown, $settle($unknown, $this->zone(new ZoneChallenge(), 'html'), null, false), 'html zones always show it');
        self::assertSame([Action::Log, Action::Challenge, ReasonCode::ChallengeFallback], self::parts($settle($unknown, $this->zone(new ZoneChallenge(), 'json'))));
        self::assertSame([Action::Log, Action::Challenge, ReasonCode::ChallengeFallback], self::parts($settle($unknown, $this->zone(null))), 'a zone without the opt-in never shows it');
        self::assertSame([Action::Block, Action::Block, ReasonCode::ChallengeRefused], self::parts($settle($this->decision(VerdictClass::SpoofedBot, Action::Challenge, Action::Challenge), null, $pass)));
        self::assertSame([Action::Log, Action::Block, ReasonCode::ChallengeRefused], self::parts($settle($this->decision(VerdictClass::SpoofedBot, Action::Log, Action::Challenge))), 'observe');
        self::assertSame([Action::Log, Action::Log, ReasonCode::VerifiedNoChallenge], self::parts($settle($this->decision(VerdictClass::VerifiedBot, Action::Challenge, Action::Challenge))));
        self::assertSame([Action::Log, Action::Log, ReasonCode::VerifiedNoChallenge], self::parts($settle($this->decision(VerdictClass::VerifiedAgent, Action::Log, Action::Challenge))));
        $observed = $this->decision(VerdictClass::Unknown, Action::Log, Action::Challenge);
        self::assertSame($observed, $settle($observed, null, $pass), 'observe: would challenge');
        self::assertTrue(ChallengeGate::interactive($zone, $facts, true));
        self::assertTrue(ChallengeGate::interactive($zone, Make::facts(method: 'HEAD'), true));
    }

    #[Test]
    public function evidenceOnlyBlocksBecomeTheZoneEvidenceAction(): void
    {
        $evaluator = new PolicyEvaluator();
        $rule      = new Rule(0, new RuleCondition([VerdictClass::SuspectedAutomation]), Action::Block);
        $verdict   = Make::verdict(VerdictClass::SuspectedAutomation, null, band: Band::High);
        $opted     = new Zone(new ZoneId('kb'), new ZoneMatcher(), Mode::Enforce, [$rule], challenge: new ZoneChallenge(), evidenceAction: Action::Challenge);
        $decision  = $evaluator->evaluate(new DecisionId('00000000-0000-4000-8000-000000000001'), $opted, Mode::Enforce, $verdict, Make::facts(), new Allowlist([], []));
        self::assertSame([Action::Challenge, Action::Challenge, ReasonCode::EvidenceDowngrade], self::parts($decision));
        $signedIn = $evaluator->evaluate(new DecisionId('00000000-0000-4000-8000-000000000001'), $opted, Mode::Enforce, $verdict, Make::facts(authenticated: true), new Allowlist([], []));
        self::assertSame([Action::Log, Action::Log, ReasonCode::AuthenticatedDowngrade], self::parts($signedIn));
        self::assertTrue($decision->challenges());
        self::assertFalse($decision->blocks());
    }

    #[Test]
    public function theIssuerMergesZonesAndSurvivesBrokenCollaborators(): void
    {
        $clock   = new MockClock('2026-12-17 10:00:00');
        $codec   = new HmacPassTokenCodec('k1', self::SECRET);
        $events  = new RecordingDispatcher();
        $binding = new PassBinding('198.51.100.20', self::UA);
        $config  = new class implements AiGuardConfigProviderInterface {
            public bool $broken = false;

            public function settings(): AiGuardSettings
            {
                return $this->broken ? throw new RuntimeException('down') : new AiGuardSettings(challengePassTtl: 600);
            }
        };
        $logger            = new RecordingLogger();
        $issuer            = new PassIssuer($codec, $config, $clock, $events, 'k1', new AiGuardSettings(challengePassTtl: 120), $logger);
        $now               = $clock->now()->getTimestamp();
        $many              = $codec->encode(new PassToken('k1', array_map(static fn (int $i): string => 'z' . $i, range(1, 16)), $now + 60), $binding);
        [$value, $expires] = $issuer->issue(new ZoneId('kb'), $binding, $many);
        self::assertSame($now + 600, $expires);
        $token = $codec->decode($value, $binding, $now);
        self::assertNotNull($token);
        self::assertCount(16, $token->zones);
        self::assertContains('kb', $token->zones);
        self::assertSame(['kb'], $events->of(AiChallengePassed::class) === [] ? [] : [$events->of(AiChallengePassed::class)[0]->zone->value]);
        $config->broken = true;
        [, $fallback]   = $issuer->issue(new ZoneId('kb'), $binding, null);
        self::assertSame($now + 120, $fallback);
        self::assertContains('error: AI guard settings unavailable; using the configured pass lifetime.', $logger->lines);
        $throwing = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                throw new RuntimeException('listener');
            }
        };
        $config->broken = false;
        [$kept]         = (new PassIssuer($codec, $config, $clock, $throwing, 'k1', logger: $logger))->issue(new ZoneId('kb'), $binding, '');
        self::assertNotNull($codec->decode($kept, $binding, $now));
        self::assertContains('error: AI guard event listener failed; pass kept.', $logger->lines);
    }

    #[Test]
    public function returnPathsAreSameOriginPaths(): void
    {
        self::assertSame('/a/b?c=d', ReturnPath::of('/a/b?c=d'));
        foreach ([null, 3, '', 'a', '//x', '/\\x', "/\x7f", '/a b', 'https://x/', '/' . str_repeat('a', 2048)] as $value) {
            self::assertSame('/', ReturnPath::of($value));
        }
    }

    #[Test]
    public function theRateLimiterCountsPerNetwork(): void
    {
        $clock   = new MockClock('2026-12-17 10:00:00');
        $storage = new InMemoryStorage();
        $network = new class(new RateLimiterFactory(['id' => 't', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'], $storage)) implements RateLimiterFactoryInterface {
            public int $created = 0;

            public function __construct(private readonly RateLimiterFactoryInterface $inner)
            {
            }

            public function create(?string $key = null): LimiterInterface
            {
                ++$this->created;

                return $this->inner->create($key);
            }
        };
        $limiter = new ChallengeRateLimiter($network, $clock, self::SECRET, new RateLimiterFactory(['id' => 'g', 'policy' => 'fixed_window', 'limit' => 3, 'interval' => '1 minute'], $storage));
        self::assertNull($limiter->retryAfter('198.51.100.1'));
        self::assertGreaterThanOrEqual(1, $limiter->retryAfter('198.51.100.2'));
        self::assertNull($limiter->retryAfter('203.0.113.1'));
        // ZNS-L2: the site ceiling (3, counted first) refuses a fourth network, and no counter of that network is made
        self::assertGreaterThanOrEqual(1, $limiter->retryAfter('2001:db8:4::1'));
        self::assertSame(3, $network->created);
    }

    #[Test]
    public function theProviderRendersTheProofOfWorkWidget(): void
    {
        $profile  = ['cost' => 10, 'counter_min' => 1, 'counter_max' => 2, 'timeout' => 30.0, 'expires' => '+1 hour', 'floating' => true, 'hide_logo' => true, 'hide_footer' => false, 'memory_cost' => null, 'parallelism' => null];
        $registry = new AltchaTypeProfileRegistry('ai_guard', ['ai_guard' => $profile + ['algorithm' => 'PBKDF2'], 'hard' => $profile + ['algorithm' => 'ARGON2ID']]);
        $verifier = new class implements AltchaVerifierInterface {
            public ?string $profile = null;

            public function verify(mixed $payload, ?string $expectedProfile = null): bool
            {
                $this->profile = $expectedProfile;

                return $payload === 'ok';
            }
        };
        $urls = new class implements UrlGeneratorInterface {
            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }

            /**
             * @param array<string, mixed> $parameters
             */
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                throw new RouteNotFoundException($name);
            }
        };
        $packages = new Packages(null, ['nowo_altcha_type' => new PathPackage('/bundles/nowoaltchatype', new EmptyVersionStrategy())]);
        $provider = new AltchaChallengeProvider($verifier, $registry, $urls, $packages);
        $html     = $provider->render(new ChallengeContext('kb', 'sol', 'n"1'));
        self::assertStringContainsString('challenge="/_nowo/altcha/challenge?profile=ai_guard"', $html, 'the route is not imported under its name');
        self::assertStringContainsString('<script src="/bundles/nowoaltchatype/altcha-type.js" defer nonce="n&quot;1">', $html);
        self::assertStringContainsString('name="sol" class="nowo-altcha-type__input"', $html);
        self::assertStringContainsString('display="floating"', $html);
        self::assertStringContainsString('&quot;hideLogo&quot;:true', $html);
        self::assertStringNotContainsString('workers-url', $html);
        $hard = new AltchaChallengeProvider($verifier, $registry, $urls, $packages, 'hard');
        self::assertStringContainsString('data-altcha-type-workers-url-value="/bundles/nowoaltchatype/workers/"', $hard->render(new ChallengeContext('kb')));
        self::assertStringNotContainsString('nonce=', $hard->render(new ChallengeContext('kb')));
        self::assertTrue($hard->verify('ok'));
        self::assertSame('hard', $verifier->profile);
        self::assertFalse($provider->verify('no'));
    }

    #[Test]
    public function theMinimalInterstitialLinksToTheAppealForm(): void
    {
        $linker = new AppealLinker(new AppealKeys('test-prefix-key-secret-of-32-bytes-or-more'), new MockClock('2026-12-17 10:00:00', 'UTC'), '/_ai-guard/appeal');
        $html   = (string) (new ChallengeResponseFactory(new FixedChallengeProvider(), '/_ai-guard/challenge', null, null, null, $linker))->create(Request::create('/kb/a'), $this->zone(new ZoneChallenge(Action::Log, 403)), 'ABCDEFGHJK')->getContent();
        self::assertStringContainsString('<a href="/_ai-guard/appeal/ABCDEFGHJK?t=1797501600.', $html);
    }

    #[Test]
    public function theInterstitialWorksWithoutTwig(): void
    {
        $factory = new ChallengeResponseFactory(new FixedChallengeProvider(), '/_ai-guard/challenge');
        $request = Request::create('/kb/a?b=<c>');
        $request->attributes->set('csp_nonce', 'abc');
        $page = $factory->create($request, $this->zone(new ZoneChallenge(Action::Log, 429)), 'ABCDEFGHJK');
        self::assertSame(429, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertStringContainsString('name="return" value="/kb/a?b=&lt;c&gt;"', $html);
        self::assertStringContainsString('data-host-widget="kb" data-nonce="abc"', $html);
        self::assertStringContainsString('<code>ABCDEFGHJK</code> <code>AIG_003</code>', $html);
        self::assertStringContainsString('One moment, please', $html);
        self::assertStringNotContainsString('role="alert"', $html);
        $failed = (string) $factory->create(Request::create('/kb/a'), $this->zone(null), null, ChallengeResponseFactory::FAILED, '/x')->getContent();
        self::assertStringContainsString('The check did not succeed', $failed);
        self::assertStringNotContainsString('Reference:', $failed);
        $limited = $factory->create(Request::create('/kb/a'), $this->zone(null), null, ChallengeResponseFactory::TOO_MANY, '/x', 429);
        self::assertSame(429, $limited->getStatusCode());
        self::assertStringContainsString('Too many attempts', (string) $limited->getContent());
        self::assertSame(403, $factory->create(Request::create('/kb/a'), $this->zone(null), null)->getStatusCode());
    }

    #[Test]
    public function aMissingPackageFailsTheBuild(): void
    {
        ChallengeDefinitions::requirePackage(RateLimiterFactory::class, 'symfony/rate-limiter', 'x');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nowo_ai_guard.challenge: the verify endpoint is rate-limited; composer require symfony/rate-limiter.');
        ChallengeDefinitions::requirePackage('Nope\\Missing', 'symfony/rate-limiter', 'the verify endpoint is rate-limited');
    }

    /**
     * A zone `kb`.
     */
    private function zone(?ZoneChallenge $challenge, string $response = 'auto'): Zone
    {
        return new Zone(new ZoneId('kb'), new ZoneMatcher(), Mode::Enforce, [], Action::Allow, $response, challenge: $challenge);
    }

    /**
     * A decision.
     */
    private function decision(VerdictClass $class, Action $action, Action $would): Decision
    {
        return new Decision(new DecisionId('00000000-0000-4000-8000-000000000001'), new ZoneId('kb'), Make::verdict($class), Mode::Enforce, $action, $would, ReasonCode::ZoneRule, 'rule:0');
    }

    /**
     * Action, would action and reason.
     *
     * @return array{0: Action, 1: Action, 2: ReasonCode}
     */
    private static function parts(Decision $decision): array
    {
        return [$decision->action, $decision->wouldAction, $decision->reason];
    }

    /**
     * Unpadded base64url.
     */
    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
