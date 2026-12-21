<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Application\GuardOutcome;
use Nowo\AiGuardBundle\Application\GuardRequest;
use Nowo\AiGuardBundle\Application\Rdns\RdnsCandidateCapture;
use Nowo\AiGuardBundle\Domain\Decision\DecisionRecord;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Port\DecisionSinkInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Throwable;

use function in_array;
use function is_string;
use function str_starts_with;

/**
 * The edge stage (contract sections 9, 15, 16). On `kernel.request` at priority 16 (after the router, before the
 * firewall): build the facts, guard, keep the verdict and the pending decision on the request (attributes, never in a
 * service), and answer 403 when the decision blocks, or the challenge interstitial when it challenges (0.2; the pass cookie is
 * checked by the guard). On `kernel.terminate`: hand the pending decision to the sink and
 * remove it, so nothing outlives the request in a worker; a claim waiting for its reverse-DNS check (0.2.1) also
 * lists its address as a candidate then. No database, no network before the response.
 */
final class AiGuardListener
{
    /** Request attribute holding the verdict. */
    public const VERDICT_ATTRIBUTE = '_nowo_ai_guard_verdict';

    /** Request attribute holding the decision. */
    public const DECISION_ATTRIBUTE = '_nowo_ai_guard_decision';

    /** Request attribute holding the record to write after the response. */
    private const PENDING_ATTRIBUTE = '_nowo_ai_guard_pending';

    /** Request attribute holding the address of a claim waiting for its reverse-DNS check (0.2.1). */
    private const RDNS_ATTRIBUTE = '_nowo_ai_guard_rdns';

    /** Paths of the profiler and the debug toolbar (never classified). */
    private const DEBUG_PREFIXES = ['/_wdt', '/_profiler'];

    /** Whether the missing-trusted-proxy warning was logged in this process. */
    private bool $proxyWarned = false;

    /**
     * Creates the ai guard listener.
     */
    public function __construct(
        private readonly GuardRequest $guard,
        private readonly RequestFactsFactory $facts,
        private readonly BlockedResponseFactory $responses,
        private readonly DecisionSinkInterface $sink,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ChallengeResponseFactory $challenges = null,
        private readonly ?RdnsCandidateCapture $rdns = null,
    ) {
    }

    /**
     * Classifies and decides; answers 403 on a block.
     */
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $path    = $request->getPathInfo();
        foreach (self::DEBUG_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return;
            }
        }
        $this->warnProxy($request);
        try {
            $pass    = $request->cookies->all()[ChallengeResponseFactory::PASS_COOKIE] ?? null;
            $facts   = $this->facts->create($request);
            $outcome = $this->guard->guard($facts, false, is_string($pass) ? $pass : null, !in_array($request->getPreferredFormat('html'), ['json', 'jsonld'], true));
        } catch (Throwable $exception) {
            $this->logger->error('AI guard failed; request allowed.', ['exception' => $exception::class]);

            return;
        }
        if (!$outcome instanceof GuardOutcome) {
            return;
        }
        $request->attributes->set(self::VERDICT_ATTRIBUTE, $outcome->decision->verdict);
        $request->attributes->set(self::DECISION_ATTRIBUTE, $outcome->decision);
        $request->attributes->set(self::PENDING_ATTRIBUTE, $outcome->record);
        if ($this->rdns instanceof RdnsCandidateCapture && RdnsCandidateCapture::pending($outcome->decision->verdict)) {
            $request->attributes->set(self::RDNS_ATTRIBUTE, $facts->clientIp);
        }
        if ($outcome->decision->blocks()) {
            $event->setResponse($this->responses->create($request, $outcome->decision, $outcome->zone));
        } elseif ($outcome->decision->challenges()) {
            $this->challenge($event, $outcome);
        }
    }

    /**
     * Writes the pending decision after the response was sent; a failure is logged, never thrown.
     */
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $record  = $request->attributes->get(self::PENDING_ATTRIBUTE);
        $address = $request->attributes->get(self::RDNS_ATTRIBUTE);
        $request->attributes->remove(self::PENDING_ATTRIBUTE);
        $request->attributes->remove(self::RDNS_ATTRIBUTE);
        $verdict = $request->attributes->get(self::VERDICT_ATTRIBUTE);
        if ($this->rdns instanceof RdnsCandidateCapture && is_string($address) && $verdict instanceof Verdict) {
            try {
                $this->rdns->capture($verdict, $address);
            } catch (Throwable $exception) {
                $this->logger->error('AI guard reverse-DNS candidate could not be written.', ['exception' => $exception::class]);
            }
        }
        if (!$record instanceof DecisionRecord) {
            return;
        }
        try {
            $this->sink->write($record);
        } catch (Throwable $exception) {
            $this->logger->error('AI guard decision could not be written.', ['exception' => $exception::class]);
        }
    }

    /**
     * Answers the challenge interstitial; when it cannot be rendered, the zone's fallback applies (a block answers the
     * 403, a log lets the request through) and the failure is logged.
     */
    private function challenge(RequestEvent $event, GuardOutcome $outcome): void
    {
        $request = $event->getRequest();
        $failure = 'none';
        try {
            if ($this->challenges instanceof ChallengeResponseFactory) {
                $event->setResponse($this->challenges->create($request, $outcome->zone, $outcome->decision->id->reference()));

                return;
            }
        } catch (Throwable $exception) {
            $failure = $exception::class;
        }
        $this->logger->error('AI guard challenge could not be shown; zone fallback applied.', ['zone' => $outcome->zone->id->value, 'exception' => $failure]);
        if ($outcome->zone->challenge instanceof ZoneChallenge && $outcome->zone->challenge->fallback === Action::Block) {
            $event->setResponse($this->responses->create($request, $outcome->decision, $outcome->zone));
        }
    }

    /**
     * Warns once per process when a request carries `X-Forwarded-For` but no trusted proxy is configured (the
     * address used is then the proxy's, contract section 14.1).
     */
    private function warnProxy(Request $request): void
    {
        if ($this->proxyWarned || !$request->headers->has('X-Forwarded-For') || Request::getTrustedProxies() !== []) {
            return;
        }
        // @igor-ignore - a once-per-process log guard; it holds no request data.
        $this->proxyWarned = true;
        $this->logger->warning('AI guard: requests carry X-Forwarded-For but no trusted proxy is configured; the proxy address is classified.');
    }
}
