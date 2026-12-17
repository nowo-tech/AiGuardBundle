<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * Strength of a signal (contract section 4.1).
 */
enum SignalKind: string
{
    /** Verified: an IP inside a published range, a valid signature. */
    case Fact = 'fact';

    /** Self-declared and unverified: a User-Agent token. */
    case Claim = 'claim';

    /** Probabilistic: weighs into the score only. */
    case Evidence = 'evidence';
}
