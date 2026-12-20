<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

/**
 * State of an appeal (0.2 S4): waiting for an admin, approved, rejected, or closed by the purge after
 * `retention.appeals_days` without an answer.
 */
enum AppealStatus: string
{
    /** Waiting for an admin. */
    case Open = 'open';

    /** Approved by an admin (with or without an allow entry). */
    case Approved = 'approved';

    /** Rejected by an admin. */
    case Rejected = 'rejected';

    /** Closed unanswered after the retention window. */
    case Expired = 'expired';
}
