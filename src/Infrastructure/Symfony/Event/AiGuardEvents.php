<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Event;

/**
 * Event names of the bundle's admin UI (the domain events are dispatched under their class name).
 */
final class AiGuardEvents
{
    /** {@see AiGuardAccessCheckEvent}: grant or deny an admin action (per page and per record, with the tenant). */
    public const ACCESS_CHECK = 'nowo_ai_guard.access_check';
}
