<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Controller;

use Nowo\AiGuardBundle\Application\Appeal\AppealKeys;
use Nowo\AiGuardBundle\Application\Appeal\AppealSubmitter;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Appeal\Appeal;
use Nowo\AiGuardBundle\Domain\Appeal\AppealException;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Model\DecisionReference;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\AppealType;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealLinker;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\AppealRateLimiter;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Http\RequestFactsFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

use function in_array;
use function is_array;
use function is_string;

/**
 * The public appeal pages (0.2 S4, `GET|POST {appeals.path}/{reference}` and `GET .../status`, exempt from
 * classification). The link of the 403 / challenge page carries a signed token: without a valid one, or after the
 * decision retention window, the form is not shown. A submission goes through the per-network rate limit, the link
 * token, the stateless form token (signed with the reference and the visitor's network; a cross-site `Origin` or
 * `Sec-Fetch-Site` is refused), the single-use proof of work, then the per-reference and site limits (only a post that
 * passed every check counts there, so junk cannot use up the site quota), then the submitter. The answer is the same thank-you
 * page for a new, a merged or an unknown reference (no reference oracle); the status page shows only the appeal sent
 * from the visitor's own network. Every answer is `no-store`, `noindex` and `no-referrer`. Stateless.
 */
final readonly class AppealController
{
    /** States of the page template. */
    public const FORM = 'form';

    public const THANKS = 'thanks';

    public const INVALID_LINK = 'invalid_link';

    public const TOO_MANY = 'too_many';

    public const FULL = 'full';

    public const STATUS = 'status';

    /**
     * Creates the controller.
     */
    public function __construct(
        private AppealSubmitter $submitter,
        private AppealKeys $keys,
        private AppealLinker $links,
        private AppealRateLimiter $limiter,
        private ChallengeProviderInterface $provider,
        private Environment $twig,
        private FormFactoryInterface $forms,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * `GET|POST {path}/{reference}?t=`: the form, or after a valid submission the thank-you page.
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function form(Request $request, string $reference): Response
    {
        $ref = DecisionReference::normalize($reference);
        $ip  = RequestFactsFactory::clientIp((string) $request->getClientIp());
        if ($request->isMethod('POST')) {
            $retry = $this->limiter->network($ip);
            if ($retry !== null) {
                return $this->tooMany($reference, $retry);
            }
        }
        $form = $this->appealForm($request, []);
        $form->handleRequest($request);
        $data  = is_array($form->getData()) ? $form->getData() : [];
        $token = $form->isSubmitted() ? ($data['t'] ?? null) : $request->query->get('t');
        if (!$ref instanceof DecisionReference || !is_string($token) || !$this->submitter->linkValid($ref, $token)) {
            return $this->page(self::INVALID_LINK, $reference, [], Response::HTTP_GONE);
        }
        $network = $this->submitter->networkKey($ip);
        if ($network === null) {
            return $this->page(self::INVALID_LINK, $reference, [], Response::HTTP_BAD_REQUEST);
        }
        if (!$form->isSubmitted()) {
            return $this->formPage($request, $data, $ref, $network, $token, null, Response::HTTP_OK);
        }
        $formToken = $data['token'] ?? null;
        if (self::crossSite($request) || !is_string($formToken) || !$this->keys->formTokenValid($ref->value, $network, $formToken, $this->clock->now()->getTimestamp())) {
            return $this->formPage($request, $data, $ref, $network, $token, 'token', Response::HTTP_FORBIDDEN);
        }
        $solution = $request->request->all()[ChallengeContext::FIELD] ?? null;
        if (!is_string($solution) || $solution === '' || !$this->provider->verify($solution)) {
            return $this->formPage($request, $data, $ref, $network, $token, 'solution', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // the reference and site quotas count only posts with a valid link, form token and proof of work (ZNS-L1)
        $retry = $this->limiter->accepted($ref->value);
        if ($retry !== null) {
            return $this->tooMany($ref->value, $retry);
        }
        $message = $data['message'] ?? null;
        $contact = $data['contact'] ?? null;
        try {
            $this->submitter->submit($ref, is_string($message) ? $message : '', is_string($contact) ? $contact : null, $ip);
        } catch (AppealException $exception) {
            if ($exception->reason === AppealException::FULL) {
                $response = $this->page(self::FULL, $ref->value, [], Response::HTTP_SERVICE_UNAVAILABLE);
                $response->headers->set('Retry-After', '3600');

                return $response;
            }

            return $this->formPage($request, $data, $ref, $network, $token, $exception->field ?? $exception->reason, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->logger->info('AI guard appeal received.', ['reference' => $ref->value]);

        return $this->page(self::THANKS, $ref->value, ['status_url' => $this->links->statusUrl($ref->value, $token)]);
    }

    /**
     * `GET {path}/{reference}/status?t=`: the appeal the visitor's network sent for the reference, with the reply.
     *
     * @throws AllowEntryException when the prefix key secret is too short
     */
    public function status(Request $request, string $reference): Response
    {
        $ref   = DecisionReference::normalize($reference);
        $ip    = RequestFactsFactory::clientIp((string) $request->getClientIp());
        $retry = $this->limiter->status($ip);
        if ($retry !== null) {
            $response = $this->page(self::TOO_MANY, $reference, [], Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $retry);

            return $response;
        }
        if (!$ref instanceof DecisionReference || !$this->submitter->linkValid($ref, $request->query->get('t'))) {
            return $this->page(self::INVALID_LINK, $reference, [], Response::HTTP_GONE);
        }
        $appeal = $this->submitter->statusOf($ref, $ip);

        return $this->page(self::STATUS, $ref->value, ['appeal' => $appeal instanceof Appeal ? [
            'status'      => $appeal->status->value,
            'created_at'  => $appeal->createdAt->format('Y-m-d'),
            'resolved_at' => $appeal->resolvedAt?->format('Y-m-d'),
            'reply'       => $appeal->resolutionNote,
        ] : null]);
    }

    /**
     * The appeal form (with initial data: the form page).
     *
     * @param array<string, mixed> $data
     *
     * @return FormInterface<array<string, mixed>>
     */
    private function appealForm(Request $request, array $data): FormInterface
    {
        return $this->forms->createNamed('ai_guard_appeal', AppealType::class, $data, [
            'message_max' => $this->submitter->messageMax(),
            'contact'     => $this->submitter->settings()->appealsCollectContact,
            'action'      => $request->getRequestUri(),
        ]);
    }

    /**
     * The form page: a fresh form (the posted message and contact kept) with a new form token, and the proof-of-work
     * widget.
     *
     * @param array<mixed> $posted
     *
     * @throws AllowEntryException
     */
    private function formPage(Request $request, array $posted, DecisionReference $reference, string $network, string $linkToken, ?string $error, int $status): Response
    {
        $form = $this->appealForm($request, [
            'message' => is_string($posted['message'] ?? null) ? $posted['message'] : null,
            'contact' => is_string($posted['contact'] ?? null) ? $posted['contact'] : null,
            't'       => $linkToken,
            'token'   => $this->keys->formToken($reference->value, $network, $this->clock->now()->getTimestamp() + AppealKeys::FORM_TTL),
        ]);
        $nonce = $request->attributes->get('csp_nonce');

        return $this->page(self::FORM, $reference->value, [
            'form'        => $form->createView(),
            'widget'      => $this->provider->render(new ChallengeContext('appeal', ChallengeContext::FIELD, is_string($nonce) && $nonce !== '' ? $nonce : null)),
            'error'       => $error,
            'message_max' => $this->submitter->messageMax(),
        ], $status);
    }

    /**
     * Renders the page in a state.
     *
     * @param array<string, mixed> $vars
     */
    private function page(string $state, string $reference, array $vars = [], int $status = Response::HTTP_OK): Response
    {
        $html = $this->twig->render('@NowoAiGuardBundle/appeal.html.twig', $vars + [
            'state'       => $state,
            'reference'   => $reference,
            'form'        => null,
            'widget'      => null,
            'error'       => null,
            'status_url'  => null,
            'appeal'      => null,
            'message_max' => $this->submitter->messageMax(),
        ]);

        return new Response($html, $status, [
            'Content-Type'    => 'text/html; charset=UTF-8',
            'Cache-Control'   => 'no-store, private',
            'X-Robots-Tag'    => 'noindex',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * The 429 page with `Retry-After`.
     */
    private function tooMany(string $reference, int $retry): Response
    {
        $response = $this->page(self::TOO_MANY, $reference, [], Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $retry);

        return $response;
    }

    /**
     * Whether the browser says the post comes from another site (`Sec-Fetch-Site`, else an `Origin` of another host).
     */
    private static function crossSite(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if (is_string($site) && $site !== '') {
            return !in_array($site, ['same-origin', 'none'], true);
        }
        $origin = $request->headers->get('Origin');

        return is_string($origin) && $origin !== '' && $origin !== 'null' && $origin !== $request->getSchemeAndHttpHost();
    }
}
