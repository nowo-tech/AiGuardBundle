<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

/**
 * The policy's answer for one request: the action executed, the action `enforce` would execute (`wouldAction`; they
 * differ in `observe` mode and for dry-run rules), why (`reason`, `ruleRef`), under which mode.
 */
final readonly class Decision
{
    /**
     * @param string $ruleRef what matched: `rule:<n>`, `tenant_rule:<n>`, `allowlist:<kind>`, `default`, `error`
     */
    public function __construct(
        public DecisionId $id,
        public ZoneId $zone,
        public Verdict $verdict,
        public Mode $mode,
        public Action $action,
        public Action $wouldAction,
        public ReasonCode $reason,
        public string $ruleRef,
        public bool $dryRun = false,
    ) {
    }

    /**
     * Whether the request is stopped before the controller.
     */
    public function blocks(): bool
    {
        return $this->action === Action::Block;
    }

    /**
     * Whether the request gets the challenge interstitial instead of the controller.
     */
    public function challenges(): bool
    {
        return $this->action === Action::Challenge;
    }

    /**
     * Whether something other than `allow` was decided or would have been (such decisions are always stored).
     */
    public function isNotable(): bool
    {
        return $this->action !== Action::Allow || $this->wouldAction !== Action::Allow;
    }
}
