<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Model\Band;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\RequestFacts;
use Nowo\AiGuardBundle\Domain\Model\TenantRef;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;

use function in_array;

/**
 * The `when` of a rule (contract section 10.2). Every given criterion must hold; a null criterion is not checked.
 * Lists match when the value is one of them; ids compare byte for byte.
 */
final readonly class RuleCondition
{
    /**
     * @param list<VerdictClass>|null $classes
     * @param list<Purpose>|null $purposes
     * @param list<string>|null $operators operator ids
     * @param list<string>|null $operatorGroups operator groups (`ai`, `search_engine`, `archive`)
     * @param list<string>|null $entries catalog entry ids
     * @param list<Band>|null $bands
     * @param list<string>|null $methods uppercase HTTP methods
     * @param list<string>|null $tenants tenant references (byte-exact)
     */
    public function __construct(
        public ?array $classes = null,
        public ?array $purposes = null,
        public ?array $operators = null,
        public ?array $operatorGroups = null,
        public ?array $entries = null,
        public ?bool $verified = null,
        public ?array $bands = null,
        public ?bool $authenticated = null,
        public ?array $methods = null,
        public ?array $tenants = null,
    ) {
    }

    /**
     * Whether the verdict and the request satisfy every criterion.
     */
    public function matches(Verdict $verdict, RequestFacts $facts): bool
    {
        return ($this->classes === null || in_array($verdict->class, $this->classes, true))
            && ($this->purposes === null || in_array($verdict->purpose, $this->purposes, true))
            && ($this->operators === null || in_array($verdict->operatorId, $this->operators, true))
            && ($this->operatorGroups === null || in_array($verdict->operatorGroup, $this->operatorGroups, true))
            && ($this->entries === null || in_array($verdict->entryId, $this->entries, true))
            && ($this->verified === null || $verdict->isVerified() === $this->verified)
            && ($this->bands === null || in_array($verdict->confidence->band, $this->bands, true))
            && ($this->authenticated === null || $facts->authenticated === $this->authenticated)
            && ($this->methods === null || in_array($facts->method, $this->methods, true))
            && ($this->tenants === null || ($facts->tenant instanceof TenantRef && in_array($facts->tenant->value, $this->tenants, true)));
    }
}
