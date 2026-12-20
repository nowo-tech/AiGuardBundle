<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function htmlspecialchars;
use function in_array;
use function sprintf;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * The 403 of a blocked request (contract section 9.1): `no-store, private`, never `Vary: User-Agent`. HTML page with
 * the short reference (Twig template `@NowoAiGuardBundle/blocked.html.twig`, overridable) or JSON problem details with
 * `AIG_001` (policy) / `AIG_002` (fail-closed). `auto` answers JSON when the client prefers it. With
 * `appeals.enabled` both carry the appeal link (`appeal_url`, JSON member `appeal`), 0.2 S4.
 */
final readonly class BlockedResponseFactory
{
    /** Error code of a policy block. */
    public const CODE_POLICY = 'AIG_001';

    /** Error code of a fail-closed block. */
    public const CODE_FAIL_CLOSED = 'AIG_002';

    /** Translation domain. */
    private const DOMAIN = 'NowoAiGuardBundle';

    /**
     * Creates the blocked response factory.
     */
    public function __construct(private ?Environment $twig = null, private ?TranslatorInterface $translator = null, private ?AppealLinker $appeals = null)
    {
    }

    /**
     * The response for a blocked request.
     */
    public function create(Request $request, Decision $decision, Zone $zone): Response
    {
        $code      = $decision->reason === ReasonCode::FailClosed ? self::CODE_FAIL_CLOSED : self::CODE_POLICY;
        $reference = $decision->id->reference();
        $appeal    = $this->appeals?->url($reference);
        $json      = $zone->response === 'json' || ($zone->response === 'auto' && in_array($request->getPreferredFormat('html'), ['json', 'jsonld'], true));
        if ($json) {
            $response = new JsonResponse([
                'type'      => 'about:blank',
                'title'     => $this->trans('ai_guard.blocked.title', 'Access refused'),
                'status'    => Response::HTTP_FORBIDDEN,
                'detail'    => $this->trans('ai_guard.blocked.detail', 'Automated access to this resource is not allowed.'),
                'code'      => $code,
                'reference' => $reference,
            ] + ($appeal === null ? [] : ['appeal' => $appeal]), Response::HTTP_FORBIDDEN, ['Content-Type' => 'application/problem+json']);
        } else {
            $response = new Response($this->html($code, $reference, $appeal), Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * The HTML body (the template when Twig is available, a minimal page otherwise).
     */
    private function html(string $code, string $reference, ?string $appeal): string
    {
        if ($this->twig instanceof Environment) {
            return $this->twig->render('@NowoAiGuardBundle/blocked.html.twig', ['code' => $code, 'reference' => $reference, 'appeal_url' => $appeal]);
        }
        $title = $this->escape($this->trans('ai_guard.blocked.title', 'Access refused'));

        return sprintf(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>%s</title></head><body><main><h1>%s</h1><p>%s</p><p>%s <code>%s</code></p>%s</main></body></html>',
            $title,
            $title,
            $this->escape($this->trans('ai_guard.blocked.detail', 'Automated access to this resource is not allowed.')),
            $this->escape($this->trans('ai_guard.blocked.reference', 'Reference:')),
            $this->escape($reference),
            $appeal === null ? '' : sprintf('<p><a href="%s">%s</a></p>', $this->escape($appeal), $this->escape($this->trans('ai_guard.appeal.link', 'Ask for a review'))),
        );
    }

    /**
     * A translated message, or the English fallback without a translator.
     */
    private function trans(string $key, string $fallback): string
    {
        return $this->translator?->trans($key, [], self::DOMAIN) ?? $fallback;
    }

    /**
     * HTML-escapes a text.
     */
    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
