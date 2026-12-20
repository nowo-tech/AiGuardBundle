<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Unit\Infrastructure;

use DateTimeImmutable;
use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Confidence;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\DecisionId;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\Stage;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneMatcher;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealLinker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\BlockedResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Nowo\CorrelationContract\CorrelationId;
use Nowo\CorrelationContract\CorrelationIdProviderInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * Request facts and the blocked response.
 */
final class HttpEdgeTest extends TestCase
{
    #[Test]
    public function factsComeFromTheRequest(): void
    {
        $request = Request::create('https://Docs.Example.com/kb/a?x=1', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.9', 'HTTP_USER_AGENT' => 'TrainBot', 'HTTP_ACCEPT' => 'text/html', 'HTTP_COOKIE' => 'secret=1']);
        $request->attributes->set('_route', 'kb_show');
        $request->attributes->set('_controller', 'App\Controller\Kb::show');
        $correlation = new class implements CorrelationIdProviderInterface {
            public function current(): CorrelationId
            {
                return new CorrelationId('req-1');
            }

            public function currentOrGenerate(): CorrelationId
            {
                return new CorrelationId('req-1');
            }
        };
        $facts = (new RequestFactsFactory($correlation))->create($request);
        self::assertSame('docs.example.com', $facts->host);
        self::assertSame('/kb/a', $facts->path);
        self::assertSame('192.0.2.9', $facts->clientIp);
        self::assertSame('TrainBot', $facts->userAgent);
        self::assertSame(['accept' => 'text/html', 'accept-language' => 'en-us,en;q=0.5'], $facts->headers);
        self::assertSame('kb_show', $facts->routeName);
        self::assertSame('App\Controller\Kb::show', $facts->controller);
        self::assertSame('req-1', $facts->correlationId);
        $bare = (new RequestFactsFactory())->create(Request::create('/'));
        self::assertNull($bare->routeName);
        self::assertNull($bare->controller);
        self::assertNull($bare->correlationId);
    }

    #[Test]
    public function blockedResponsesAreNotCached(): void
    {
        $factory = new BlockedResponseFactory();
        $html    = $factory->create(Request::create('/kb'), $this->decision(ReasonCode::ZoneRule), $this->zone('auto'));
        self::assertSame(403, $html->getStatusCode());
        self::assertStringContainsString('no-store', (string) $html->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $html->headers->get('Cache-Control'));
        self::assertFalse($html->headers->has('Vary'));
        self::assertStringContainsString('Access refused', (string) $html->getContent());
        self::assertStringContainsString($this->decision(ReasonCode::ZoneRule)->id->reference(), (string) $html->getContent());
        $request = Request::create('/api');
        $request->headers->set('Accept', 'application/json');
        $json = $factory->create($request, $this->decision(ReasonCode::FailClosed), $this->zone('auto'));
        self::assertSame('application/problem+json', $json->headers->get('Content-Type'));
        $body = self::json((string) $json->getContent());
        self::assertSame('AIG_002', $body['code']);
        self::assertSame(403, $body['status']);
        self::assertSame('AIG_001', self::json((string) $factory->create(Request::create('/'), $this->decision(ReasonCode::ZoneRule), $this->zone('json'))->getContent())['code']);
        self::assertStringContainsString('<html', (string) $factory->create($request, $this->decision(ReasonCode::ZoneRule), $this->zone('html'))->getContent());
    }

    #[Test]
    public function theMinimalBlockedPageLinksToTheAppealForm(): void
    {
        $linker = new AppealLinker(new AppealKeys('test-prefix-key-secret-of-32-bytes-or-more'), new MockClock('2026-12-17 10:00:00', 'UTC'), '/_ai-guard/appeal');
        $html   = (string) (new BlockedResponseFactory(null, null, $linker))->create(Request::create('/kb'), $this->decision(ReasonCode::ZoneRule), $this->zone('html'))->getContent();
        self::assertStringContainsString('<a href="/_ai-guard/appeal/' . $this->decision(ReasonCode::ZoneRule)->id->reference() . '?t=1797501600.', $html);
        self::assertStringContainsString('Ask for a review', $html);
    }

    #[Test]
    public function blockedPagesUseTwigAndTheTranslator(): void
    {
        $twig       = new Environment(new ArrayLoader(['@NowoAiGuardBundle/blocked.html.twig' => 'page {{ code }} {{ reference }}']));
        $translator = new class implements TranslatorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return '[' . $id . ']';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
        $factory  = new BlockedResponseFactory($twig, $translator);
        $decision = $this->decision(ReasonCode::ZoneRule);
        self::assertSame('page AIG_001 ' . $decision->id->reference(), $factory->create(Request::create('/'), $decision, $this->zone('html'))->getContent());
        $json = self::json((string) $factory->create(Request::create('/'), $decision, $this->zone('json'))->getContent());
        self::assertSame('[ai_guard.blocked.title]', $json['title']);
        self::assertStringContainsString('[ai_guard.blocked.reference]', (string) (new BlockedResponseFactory(null, $translator))->create(Request::create('/'), $decision, $this->zone('html'))->getContent());
    }

    /**
     * A blocking decision.
     */
    private function decision(ReasonCode $reason): Decision
    {
        $verdict = new Verdict(VerdictClass::SpoofedBot, 'a.b', 'a', 'ai', Purpose::Training, new Confidence(1.0, Band::High), [], Stage::Edge, 'v', new DateTimeImmutable());

        return new Decision(new DecisionId('0194f1c2-7a3b-7c4d-8e5f-0123456789ab'), new ZoneId('kb'), $verdict, Mode::Enforce, Action::Block, Action::Block, $reason, 'rule:0');
    }

    /**
     * A zone with a response format.
     */
    private function zone(string $response): Zone
    {
        return new Zone(new ZoneId('kb'), new ZoneMatcher(), Mode::Enforce, [], Action::Allow, $response);
    }

    /**
     * A decoded JSON object.
     *
     * @return array<string, mixed>
     */
    private static function json(string $body): array
    {
        $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $object = [];
        foreach ($data as $key => $value) {
            $object[(string) $key] = $value;
        }

        return $object;
    }
}
