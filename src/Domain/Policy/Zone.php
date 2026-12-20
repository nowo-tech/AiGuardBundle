<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Action;
use Nowo\AiGuardBundle\Domain\Model\Mode;
use Nowo\AiGuardBundle\Domain\Model\ZoneId;

/**
 * A zone: matcher, mode and first-match rules (contract section 10.1), with its safety switches. A zone that opted in
 * to challenges (0.2, Q-AG2-1) has a {@see ZoneChallenge}; `evidenceAction` is what an evidence-only verdict that a
 * rule would block becomes (`log` as in 0.1, `challenge` by default once the zone opted in).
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
     * @param ZoneChallenge|null $challenge the challenge settings (null: the zone did not opt in)
     * @param Action $evidenceAction `log` or `challenge` (an evidence-only verdict a rule would block)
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
        public ?ZoneChallenge $challenge = null,
        public Action $evidenceAction = Action::Log,
    ) {
    }

    /**
     * The same zone with another mode (runtime setting).
     */
    public function withMode(Mode $mode): self
    {
        return new self($this->id, $this->matcher, $mode, $this->rules, $this->defaultAction, $this->response, $this->failClosed, $this->allowEvidenceBlock, $this->tenantOverridable, $this->scoring, $this->challenge, $this->evidenceAction);
    }
}
