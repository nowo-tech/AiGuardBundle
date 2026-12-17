<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute;

use Attribute;

/**
 * Puts a controller class or action in a zone (contract section 10.1), ahead of every path, route and host matcher.
 * The zone must be declared under `nowo_ai_guard.zones`; an unknown id fails the container build.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class AiGuardZone
{
    /**
     * Creates the ai guard zone.
     */
    public function __construct(public string $zone)
    {
    }
}
