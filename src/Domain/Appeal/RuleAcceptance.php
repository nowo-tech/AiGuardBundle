<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Appeal;

/**
 * How many appeals against the decisions of one rule were resolved in a window, and how many were approved (contract
 * section 18: a rule whose appeals are often accepted needs tuning).
 */
final readonly class RuleAcceptance
{
    /** Share of approved appeals above which the appeals page warns. */
    public const WARN_ABOVE = 0.2;

    /**
     * @param string|null $ruleRef the rule reference (null: the zone default or an unresolved decision)
     */
    public function __construct(public ?string $ruleRef, public int $resolved, public int $approved)
    {
    }

    /**
     * The share of approved appeals (0 when none was resolved).
     */
    public function rate(): float
    {
        return $this->resolved === 0 ? 0.0 : $this->approved / $this->resolved;
    }

    /**
     * Whether the share is above {@see self::WARN_ABOVE}.
     */
    public function needsTuning(): bool
    {
        return $this->rate() > self::WARN_ABOVE;
    }
}
