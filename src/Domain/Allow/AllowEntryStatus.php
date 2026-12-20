<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Allow;

/**
 * State of an allow entry at a given time: in force, past its expiry, or revoked.
 */
enum AllowEntryStatus: string
{
    /** In force. */
    case Active = 'active';

    /** Past `expires_at`. */
    case Expired = 'expired';

    /** Revoked by an admin. */
    case Revoked = 'revoked';
}
