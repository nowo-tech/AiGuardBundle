<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Challenge;

use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Challenge\PassToken;
use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Decision;
use Nowo\AiGuardBundle\Domain\Model\ReasonCode;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;
use Nowo\AiGuardBundle\Domain\Policy\Zone;
use Nowo\AiGuardBundle\Domain\Policy\ZoneChallenge;
use Nowo\AiGuardBundle\Domain\Port\PassTokenCodecInterface;

use function in_array;

/**
 * Settles a `challenge` decision on the request path (0.2 S3, design section 6), after the policy and before the
 * events. Pure but for the codec (no storage): a spoofed claim is blocked (a pass can never help it), a verified bot
 * or agent is only logged (verified operators are never challenged), a valid pass of the zone turns the challenge
 * into `allow` (`challenge_passed`), a request that cannot show the interstitial gets the zone's fallback
 * (`challenge_fallback`), anything else keeps `challenge`. The same rules shape `wouldAction` in `observe`. A pass
 * never changes a `block`.
 */
final readonly class ChallengeGate
{
    /**
     * Creates the challenge gate.
     */
    public function __construct(private PassTokenCodecInterface $codec)
    {
    }

    /**
     * The settled decision.
     *
     * @param string|null $pass the pass cookie of the request
     * @param bool $prefersHtml whether the client prefers HTML over JSON (the `response: auto` negotiation)
     * @param int $now Unix time
     */
    public function settle(Decision $decision, Zone $zone, RequestFacts $facts, ?string $pass, bool $prefersHtml, int $now): Decision
    {
        if ($decision->wouldAction !== Action::Challenge) {
            return $decision;
        }
        $class = $decision->verdict->class;
        if ($class === VerdictClass::SpoofedBot) {
            return $this->with($decision, $decision->action === Action::Challenge ? Action::Block : $decision->action, Action::Block, ReasonCode::ChallengeRefused);
        }
        if ($class->isVerified()) {
            return $this->with($decision, $decision->action === Action::Challenge ? Action::Log : $decision->action, Action::Log, ReasonCode::VerifiedNoChallenge);
        }
        if ($decision->action !== Action::Challenge) {
            return $decision;
        }
        if (!$zone->challenge instanceof ZoneChallenge) {
            return $this->with($decision, Action::Log, Action::Challenge, ReasonCode::ChallengeFallback);
        }
        $token = $pass === null || $pass === '' ? null : $this->codec->decode($pass, new PassBinding($facts->clientIp, $facts->userAgent), $now);
        if ($token instanceof PassToken && $token->covers($zone->id->value, $now)) {
            return $this->with($decision, Action::Allow, Action::Challenge, ReasonCode::ChallengePassed);
        }
        if (!self::interactive($zone, $facts, $prefersHtml)) {
            return $this->with($decision, $zone->challenge->fallback, Action::Challenge, ReasonCode::ChallengeFallback);
        }

        return $decision;
    }

    /**
     * Whether a request can show the interstitial: `GET` or `HEAD`, in a zone that answers HTML (`html`, or `auto` when
     * the client does not prefer JSON).
     */
    public static function interactive(Zone $zone, RequestFacts $facts, bool $prefersHtml): bool
    {
        return in_array($facts->method, ['GET', 'HEAD'], true) && ($zone->response === 'html' || ($zone->response === 'auto' && $prefersHtml));
    }

    /**
     * The decision with other actions and reason.
     */
    private function with(Decision $decision, Action $action, Action $would, ReasonCode $reason): Decision
    {
        return new Decision($decision->id, $decision->zone, $decision->verdict, $decision->mode, $action, $would, $reason, $decision->ruleRef, $decision->dryRun);
    }
}
