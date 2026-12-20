<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Http;

use Nowo\AiGuardBundle\Application\Challenge\ReturnPath;
use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AiGuardBundle\Infrastructure\Symfony\Form\ChallengeType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

use function htmlspecialchars;
use function is_string;
use function sprintf;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;

/**
 * The challenge interstitial (0.2 S3, design sections 6 and 7.1): a form posting the proof-of-work solution, the
 * zone and the return path (the current same-origin path) to the verify endpoint. Status `zones.<id>.challenge.status`
 * (403 by default, Q-AG2-12), `Cache-Control: no-store, private`, `Vary: Cookie`, `X-Robots-Tag: noindex`. Twig
 * template `@NowoAiGuardBundle/challenge.html.twig` (overridable, the form is {@see ChallengeType}), or a minimal
 * built-in page without Twig or symfony/form. With `appeals.enabled` the page links to the appeal form (0.2 S4).
 */
final readonly class ChallengeResponseFactory
{
    /** Code shown on the interstitial. */
    public const CODE = 'AIG_003';

    /** Name of the pass cookie (`__Host-`: Secure, Path=/, no Domain). */
    public const PASS_COOKIE = '__Host-aig_pass';

    /** Error of a solution that did not verify. */
    public const FAILED = 'failed';

    /** Error of too many attempts. */
    public const TOO_MANY = 'too_many';

    /** Translation domain. */
    private const DOMAIN = 'NowoAiGuardBundle';

    /**
     * @param string $verifyPath path of the verify endpoint (`challenge.path`)
     */
    public function __construct(
        private ChallengeProviderInterface $provider,
        private string $verifyPath,
        private ?Environment $twig = null,
        private ?TranslatorInterface $translator = null,
        private ?FormFactoryInterface $forms = null,
        private ?AppealLinker $appeals = null,
    ) {
    }

    /**
     * The interstitial.
     *
     * @param string|null $reference the decision reference (null on a failed verification)
     * @param self::FAILED|self::TOO_MANY|null $error
     * @param string|null $return where to go after solving (default: the current path)
     */
    public function create(Request $request, Zone $zone, ?string $reference, ?string $error = null, ?string $return = null, ?int $status = null): Response
    {
        $nonce   = $request->attributes->get('csp_nonce');
        $context = new ChallengeContext($zone->id->value, ChallengeContext::FIELD, is_string($nonce) && $nonce !== '' ? $nonce : null);
        $vars    = [
            'code'       => self::CODE,
            'reference'  => $reference,
            'zone'       => $zone->id->value,
            'action'     => $this->verifyPath,
            'return'     => $return ?? ReturnPath::of($request->getRequestUri()),
            'field'      => $context->field,
            'widget'     => $this->provider->render($context),
            'error'      => $error,
            'appeal_url' => $reference === null ? null : $this->appeals?->url($reference),
        ];
        if ($this->twig instanceof Environment && $this->forms instanceof FormFactoryInterface) {
            $form = $this->forms->createNamed('', ChallengeType::class, ['zone' => $vars['zone'], 'return' => $vars['return']], ['action' => $vars['action']]);
            $html = $this->twig->render('@NowoAiGuardBundle/challenge.html.twig', $vars + ['form' => $form->createView()]);
        } else {
            $html = $this->minimal($vars);
        }
        $response = new Response($html, $status ?? ($zone->challenge instanceof ZoneChallenge ? $zone->challenge->status : Response::HTTP_FORBIDDEN), ['Content-Type' => 'text/html; charset=UTF-8']);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Vary', 'Cookie');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * The built-in page.
     *
     * @param array{code: string, reference: ?string, zone: string, action: string, return: string, field: string, widget: string, error: ?string, appeal_url: ?string} $vars
     */
    private function minimal(array $vars): string
    {
        $title = $this->escape($this->trans('ai_guard.challenge.title', 'One moment, please'));
        $error = $vars['error'] === null ? '' : sprintf('<p role="alert">%s</p>', $this->escape($this->trans('ai_guard.challenge.' . $vars['error'], $vars['error'] === self::FAILED ? 'The check did not succeed. Please try again.' : 'Too many attempts. Please wait a minute and try again.')));
        $ref   = $vars['reference'] === null ? '' : sprintf('<p>%s <code>%s</code> <code>%s</code></p>', $this->escape($this->trans('ai_guard.blocked.reference', 'Reference:')), $this->escape($vars['reference']), $this->escape($vars['code']));
        if ($vars['appeal_url'] !== null) {
            $ref .= sprintf('<p><a href="%s">%s</a></p>', $this->escape($vars['appeal_url']), $this->escape($this->trans('ai_guard.appeal.link', 'Ask for a review')));
        }

        return sprintf(
            '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>%s</title></head><body><main><h1>%s</h1><p>%s</p>%s'
            . '<form method="post" action="%s"><input type="hidden" name="zone" value="%s"><input type="hidden" name="return" value="%s">%s<noscript><p>%s</p></noscript><button type="submit">%s</button></form>%s</main></body></html>',
            $title,
            $title,
            $this->escape($this->trans('ai_guard.challenge.detail', 'This page is protected against automated access. Your browser solves a short puzzle, then you continue.')),
            $error,
            $this->escape($vars['action']),
            $this->escape($vars['zone']),
            $this->escape($vars['return']),
            $vars['widget'],
            $this->escape($this->trans('ai_guard.challenge.noscript', 'The check needs JavaScript.')),
            $this->escape($this->trans('ai_guard.challenge.submit', 'Continue')),
            $ref,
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
