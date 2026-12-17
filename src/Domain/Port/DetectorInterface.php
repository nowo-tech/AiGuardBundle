<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\Signal;

/**
 * Extra evidence for requests without an identity (SPI, contract section 11; tag `nowo_ai_guard.detector` or
 * `#[AsAiGuardDetector]`). Runs on the request path: no database, no network, no lock, no state between calls. Only
 * `evidence` signals are used; they can raise a request to `suspected_automation` but never block it alone.
 */
interface DetectorInterface
{
    /**
     * Evidence about the request (empty when none).
     *
     * @return list<Signal>
     */
    public function detect(RequestFacts $facts): array;
}
