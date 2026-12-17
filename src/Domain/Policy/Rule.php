<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Action;

/**
 * A `when` → `action` rule of a zone or a tenant override; the first matching rule wins. A `dryRun` rule only logs
 * what it would do.
 */
final readonly class Rule
{
    /**
     * @param int $index position in its list (shown as `rule:<index>`)
     */
    public function __construct(public int $index, public RuleCondition $when, public Action $action, public bool $dryRun = false)
    {
    }
}
