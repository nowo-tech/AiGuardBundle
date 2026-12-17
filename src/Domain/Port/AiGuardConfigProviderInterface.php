<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Model\AiGuardSettings;

/**
 * Runtime settings (REQ-RUNTIME-004, contract section 15.2): the values an operator may change without a deploy. The
 * default reads the bundle configuration. Called on every classified request: a database-backed implementation must
 * serve from a worker-safe cache with versioned invalidation (no query per request). The bundle clamps every value.
 * Security switches (`fail_closed`, `allow_evidence_block`, feed hosts, keys) are env-only and not part of this port.
 */
interface AiGuardConfigProviderInterface
{
    /**
     * The current settings.
     */
    public function settings(): AiGuardSettings;
}
