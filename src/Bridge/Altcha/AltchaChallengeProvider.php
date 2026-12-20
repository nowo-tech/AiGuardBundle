<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Bridge\Altcha;

use Nowo\AiGuardBundle\Domain\Challenge\ChallengeContext;
use Nowo\AiGuardBundle\Domain\Port\ChallengeProviderInterface;
use Nowo\AltchaTypeBundle\Controller\AltchaChallengeController;
use Nowo\AltchaTypeBundle\DependencyInjection\Configuration;
use Nowo\AltchaTypeBundle\Profile\AltchaTypeProfileRegistry;
use Nowo\AltchaTypeBundle\Service\AltchaVerifierInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function htmlspecialchars;
use function in_array;
use function json_encode;
use function rawurlencode;
use function sprintf;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * The default challenge provider (QB-AG-4): the proof-of-work form bundle (AltchaTypeBundle). The widget is the
 * bundle's own markup (its script syncs the solution into the hidden field), the challenge comes from its endpoint
 * with the `ai_guard` profile, and verification goes through its verifier, which checks the signature, the expiry,
 * the profile signed into the challenge and single use (replay store). Stateless.
 */
final readonly class AltchaChallengeProvider implements ChallengeProviderInterface
{
    /** Path of the proof-of-work bundle's challenge endpoint (when its route is not imported under that name). */
    public const CHALLENGE_PATH = '/_nowo/altcha/challenge';

    /** Algorithms that need the bundle's web workers. */
    private const WORKER_ALGORITHMS = ['ARGON2ID', 'SCRYPT'];

    /**
     * @param string $profile the proof-of-work profile of the challenges (`challenge.altcha_profile`)
     */
    public function __construct(
        private AltchaVerifierInterface $verifier,
        private AltchaTypeProfileRegistry $profiles,
        private UrlGeneratorInterface $urls,
        private Packages $packages,
        private string $profile = 'ai_guard',
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function render(ChallengeContext $context): string
    {
        $profile = $this->profiles->get($this->profile);
        try {
            $url = $this->urls->generate(AltchaChallengeController::ROUTE_NAME, ['profile' => $this->profile]);
        } catch (RoutingException) {
            $url = self::CHALLENGE_PATH . '?profile=' . rawurlencode($this->profile);
        }
        $package = Configuration::ALIAS;
        $nonce   = $context->nonce !== null && $context->nonce !== '' ? sprintf(' nonce="%s"', self::e($context->nonce)) : '';
        $workers = in_array($profile['algorithm'], self::WORKER_ALGORITHMS, true) ? sprintf(' data-altcha-type-workers-url-value="%s"', self::e($this->packages->getUrl('workers/', $package))) : '';

        return sprintf(
            '<link rel="stylesheet" href="%s"><script src="%s" defer%s></script>'
            . '<div class="nowo-altcha-type" data-altcha-type-debug-value="0" data-altcha-type-challenge-url-value="%s"%s>'
            . '<input type="hidden" name="%s" class="nowo-altcha-type__input" value="" autocomplete="off" data-altcha-type-target="input" tabindex="-1" aria-hidden="true">'
            . '<altcha-widget class="nowo-altcha-type__widget" challenge="%s" name="%s" display="%s" configuration="%s" data-altcha-type-target="widget"></altcha-widget>'
            . '</div>',
            self::e($this->packages->getUrl('altcha-type.css', $package)),
            self::e($this->packages->getUrl('altcha-type.js', $package)),
            $nonce,
            self::e($url),
            $workers,
            self::e($context->field),
            self::e($url),
            self::e($context->field . '_widget'),
            $profile['floating'] ? 'floating' : 'standard',
            self::e(json_encode(['hideLogo' => $profile['hide_logo'], 'hideFooter' => $profile['hide_footer']], JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function verify(string $payload): bool
    {
        return $this->verifier->verify($payload, $this->profile);
    }

    /**
     * HTML-escapes an attribute value.
     */
    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
