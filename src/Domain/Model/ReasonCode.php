<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * Why a decision was taken (stored with the decision, shown in logs and the console). The blocked response carries the
 * error code `AIG_001` (policy) or `AIG_002` (classification failed in a `fail_closed` zone) instead.
 */
enum ReasonCode: string
{
    /** A zone rule matched. */
    case ZoneRule = 'zone_rule';

    /** A tenant rule matched (contract section 10.5). */
    case TenantRule = 'tenant_rule';

    /** No rule matched: the zone's default action. */
    case ZoneDefault = 'zone_default';

    /** The allowlist matched. */
    case Allowlisted = 'allowlisted';

    /** Evidence alone asked for a block; downgraded (contract section 4.4 rule 1). */
    case EvidenceDowngrade = 'evidence_downgrade';

    /** Evidence asked for more than a log on a signed-in principal; downgraded (rule 2). */
    case AuthenticatedDowngrade = 'authenticated_downgrade';

    /** Classification failed in a zone with `fail_closed`. */
    case FailClosed = 'fail_closed';

    /** Classification failed; the request was allowed (fail-open). */
    case FailOpen = 'fail_open';

    /** The policy asked for a challenge and the request carried a valid pass for the zone (0.2). */
    case ChallengePassed = 'challenge_passed';

    /** The policy asked for a challenge, but the request cannot show the interstitial (not an HTML GET / HEAD): the zone's `challenge.fallback` applies. */
    case ChallengeFallback = 'challenge_fallback';

    /** The policy asked for a challenge for a verified bot or agent: verified operators are never challenged, the request is logged. */
    case VerifiedNoChallenge = 'verified_no_challenge';

    /** The policy asked for a challenge for a spoofed claim: a pass can never help it, the request is blocked. */
    case ChallengeRefused = 'challenge_refused';
}
