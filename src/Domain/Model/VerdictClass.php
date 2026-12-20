<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use function in_array;

/**
 * Who sent the request, as far as the classifier can tell (contract section 4.2). Facts (a published range, a valid
 * signature) beat claims (a User-Agent token), claims beat evidence.
 */
enum VerdictClass: string
{
    /** Valid signature from an allowlisted key directory (0.3). */
    case VerifiedAgent = 'verified_agent';

    /** Declared by its User-Agent token and inside that operator's published ranges. */
    case VerifiedBot = 'verified_bot';

    /** Declares an operator's token from outside that operator's published ranges. */
    case SpoofedBot = 'spoofed_bot';

    /** Declares a token that cannot be verified (no ranges, or ranges too old to trust). */
    case DeclaredBot = 'declared_bot';

    /** No token, but inside an operator's published agent ranges. */
    case AttributedAgent = 'attributed_agent';

    /** Request on an AI protocol endpoint (MCP; 0.4). */
    case AiApiClient = 'ai_api_client';

    /** No identity; the evidence score reached the medium band. */
    case SuspectedAutomation = 'suspected_automation';

    /** Nothing known. */
    case Unknown = 'unknown';

    /**
     * Whether the identity is a fact (range or signature).
     */
    public function isVerified(): bool
    {
        return $this === self::VerifiedBot || $this === self::VerifiedAgent;
    }

    /**
     * Whether the class rests on probabilistic evidence only (safety rules of contract section 4.4 apply).
     */
    public function isEvidenceOnly(): bool
    {
        return $this === self::SuspectedAutomation;
    }

    /**
     * Whether the class names a bot or an agent (its User-Agent excerpt may be kept and shown).
     */
    public function isBot(): bool
    {
        return in_array($this, [self::VerifiedBot, self::SpoofedBot, self::DeclaredBot, self::VerifiedAgent, self::AttributedAgent], true);
    }
}
