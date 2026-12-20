<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Audit;

/**
 * One entry of the policy audit trail (0.2 S2): who changed what. Ids and codes only (`before` / `after` hold
 * modes, kinds, zones, expiry dates, setting values that are codes or numbers): never an address, a prefix, a
 * message body or a free-text reason.
 */
final readonly class AuditEntry
{
    /** An allow entry was created. */
    public const ALLOW_ENTRY_CREATE = 'allow_entry.create';

    /** An allow entry was revoked. */
    public const ALLOW_ENTRY_REVOKE = 'allow_entry.revoke';

    /** A zone mode was changed. */
    public const ZONE_MODE_CHANGE = 'zone_mode.change';

    /** A runtime setting was changed. */
    public const SETTING_CHANGE = 'setting.change';

    /** An appeal was approved (0.2 S4). */
    public const APPEAL_APPROVE = 'appeal.approve';

    /** An appeal was rejected (0.2 S4). */
    public const APPEAL_REJECT = 'appeal.reject';

    /**
     * @param string $action one of the constants (`catalog.sync` arrives with a later slice)
     * @param string $actor the actor's identifier (`cli:<user>` from the console)
     * @param array<string, scalar|null> $before
     * @param array<string, scalar|null> $after
     */
    public function __construct(
        public string $action,
        public string $actor,
        public ?string $recordId = null,
        public ?string $tenant = null,
        public array $before = [],
        public array $after = [],
    ) {
    }

    /**
     * The flat form for logs and the audit bundle.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'action'    => $this->action,
            'actor'     => $this->actor,
            'record_id' => $this->recordId,
            'tenant'    => $this->tenant,
            'before'    => $this->before,
            'after'     => $this->after,
        ];
    }
}
