<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use Nowo\AiGuardBundle\Application\Challenge\PassIssuer;
use Nowo\AiGuardBundle\Application\Challenge\ReturnPath;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Exception\ChallengeException;
use Nowo\AiGuardBundle\Domain\Policy\PolicySet;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeRateLimiter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\ChallengeResponseFactory;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function is_string;

/**
 * The challenge verify endpoint (0.2 S3, `POST challenge.path`, exempt from classification): rate limit per client
 * network → zone (one that opted in) → provider verification of the solution (single use) → pass cookie
 * (`__Host-aig_pass`, Secure, HttpOnly, SameSite=Lax, Path=/) → 303 to the return path (same-origin path only).
 * A failed check answers the interstitial again with a message, never a redirect. Every answer is `no-store`.
 * Stateless: everything it reads comes from the request.
 */
final readonly class ChallengeController
{
    /**
     * Creates the challenge controller.
     */
    public function __construct(
        private PolicySet $policy,
        private ChallengeProviderInterface $provider,
        private PassIssuer $passes,
        private ChallengeRateLimiter $limiter,
        private ChallengeResponseFactory $responses,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Verifies a solution and sets the pass.
     */
    public function verify(Request $request): Response
    {
        $post   = $request->request->all();
        $zone   = $this->zone($post['zone'] ?? null);
        $return = ReturnPath::of($post['return'] ?? null);
        if (!$zone instanceof Zone) {
            return self::noStore(new Response('Bad request', Response::HTTP_BAD_REQUEST, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }
        $ip    = RequestFactsFactory::clientIp((string) $request->getClientIp());
        $retry = $this->limiter->retryAfter($ip);
        if ($retry !== null) {
            $response = $this->responses->create($request, $zone, null, ChallengeResponseFactory::TOO_MANY, $return, Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $retry);

            return $response;
        }
        $solution = $post[ChallengeContext::FIELD] ?? null;
        if (!is_string($solution) || $solution === '' || !$this->provider->verify($solution)) {
            return $this->responses->create($request, $zone, null, ChallengeResponseFactory::FAILED, $return);
        }
        $current = $request->cookies->all()[ChallengeResponseFactory::PASS_COOKIE] ?? null;
        try {
            [$value, $expires] = $this->passes->issue($zone->id, new PassBinding($ip, (string) $request->headers->get('User-Agent', '')), is_string($current) ? $current : null);
        } catch (ChallengeException $exception) {
            $this->logger->error('AI guard challenge pass could not be issued.', ['exception' => $exception::class]);

            return $this->responses->create($request, $zone, null, ChallengeResponseFactory::FAILED, $return);
        }
        $response = new RedirectResponse($return, Response::HTTP_SEE_OTHER);
        $response->headers->setCookie(Cookie::create(ChallengeResponseFactory::PASS_COOKIE, $value, $expires, '/', null, true, true, false, Cookie::SAMESITE_LAX));

        return self::noStore($response);
    }

    /**
     * The zone of a posted id, when it opted in to challenges.
     */
    private function zone(mixed $id): ?Zone
    {
        if (!is_string($id)) {
            return null;
        }
        foreach ([...$this->policy->zones, $this->policy->defaultZone] as $zone) {
            if ($zone->id->value === $id && $zone->challenge instanceof ZoneChallenge) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * The response with `Cache-Control: no-store, private`.
     */
    private static function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
