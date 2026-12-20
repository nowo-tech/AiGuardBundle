<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Exception\AiGuardException;
use Nowo\AiGuardBundle\Domain\Model\ActorRef;

/**
 * Changes runtime settings (`AiGuardSettings::DECLARED` keys, 0.2 S2): the zone mode switch and the settings page.
 * The default adapter writes through nowo-tech/runtime-setting-contract when the host serves the setting from the
 * database; without a writer every setting is read-only (Q-AG2-10) and the pages show the console hint. Env-only
 * switches (`fail_closed`, `allow_evidence_block`, secrets) are never writable.
 */
interface AiGuardSettingsWriterInterface
{
    /**
     * Whether the setting can be changed at runtime.
     */
    public function writable(string $key): bool;

    /**
     * Stores a new value (the text form: a mode, a number, a JSON map for `zone_modes`).
     *
     * @throws AiGuardException when the setting is read-only or the value is refused
     */
    public function write(string $key, string $value, ActorRef $actor): void;
}
