<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Symfony\Attribute;

use Attribute;

/**
 * Registers a `DetectorInterface` service as an evidence detector (tag `nowo_ai_guard.detector`); higher priority runs
 * first. Services implementing the interface are tagged automatically; the attribute only sets the priority.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AsAiGuardDetector
{
    /**
     * Creates the as ai guard detector.
     */
    public function __construct(public int $priority = 0)
    {
    }
}
