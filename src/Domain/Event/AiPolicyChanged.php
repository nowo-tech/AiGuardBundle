<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * The policy changed at runtime (0.2 S2), dispatched after the change committed: an allow entry was created or
 * revoked, a zone mode or a runtime setting changed. Ids and codes only.
 */
final readonly class AiPolicyChanged
{
    /**
     * @param string $action the audit action (`allow_entry.create`, `allow_entry.revoke`, `zone_mode.change`, `setting.change`)
     * @param string|null $recordId the allow entry id, the zone id or the setting key
     * @param array<string, scalar|null> $codes the new codes (kind, zone, mode, setting value)
     */
    public function __construct(public string $action, public ?string $recordId, public array $codes = [])
    {
    }
}
