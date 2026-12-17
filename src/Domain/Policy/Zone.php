<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A zone: matcher, mode and first-match rules (contract section 10.1), with its safety switches.
 */
final readonly class Zone
{
    /** Response formats of a blocked request. */
    public const RESPONSES = ['auto', 'html', 'json'];

    /**
     * @param list<Rule> $rules first match wins
     * @param string $response `auto` (JSON when the client asks for it), `html` or `json`
     * @param bool $failClosed block when classification fails (env-only)
     * @param bool $allowEvidenceBlock let evidence alone block (env-only, risky)
     * @param list<Action> $tenantOverridable actions a tenant override may choose
     */
    public function __construct(
        public ZoneId $id,
        public ZoneMatcher $matcher,
        public Mode $mode = Mode::Observe,
        public array $rules = [],
        public Action $defaultAction = Action::Allow,
        public string $response = 'auto',
        public bool $failClosed = false,
        public bool $allowEvidenceBlock = false,
        public array $tenantOverridable = [Action::Allow, Action::Log, Action::Block],
        public Scoring $scoring = new Scoring(),
    ) {
    }

    /**
     * The same zone with another mode (runtime setting).
     */
    public function withMode(Mode $mode): self
    {
        return new self($this->id, $this->matcher, $mode, $this->rules, $this->defaultAction, $this->response, $this->failClosed, $this->allowEvidenceBlock, $this->tenantOverridable, $this->scoring);
    }
}
