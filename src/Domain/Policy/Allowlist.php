<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Model\Purpose;
use Nowo\AiGuardBundle\Domain\Model\Verdict;
use Nowo\AiGuardBundle\Domain\Model\VerdictClass;

use function in_array;

/**
 * Checked before every rule (contract section 10.3): CIDRs (any verdict), and verified operators, operator groups or
 * purposes (verified verdicts only). A spoofed bot is never allowlisted (contract section 4.4 rule 4).
 */
final readonly class Allowlist
{
    /**
     * @param list<string> $operators operator ids
     * @param list<string> $operatorGroups operator groups (default `search_engine`)
     * @param list<Purpose> $purposes
     */
    public function __construct(
        public array $operators = [],
        public array $operatorGroups = ['search_engine'],
        public array $purposes = [],
        public IpRangeSet $cidrs = new IpRangeSet([]),
    ) {
    }

    /**
     * The kind of entry that allows the request (`cidr`, `operator`, `operator_group`, `purpose`), or null.
     */
    public function match(Verdict $verdict, string $clientIp): ?string
    {
        if ($verdict->class === VerdictClass::SpoofedBot) {
            return null;
        }
        if ($this->cidrs->contains($clientIp)) {
            return 'cidr';
        }
        if (!$verdict->isVerified()) {
            return null;
        }

        return match (true) {
            in_array($verdict->operatorId, $this->operators, true)         => 'operator',
            in_array($verdict->operatorGroup, $this->operatorGroups, true) => 'operator_group',
            in_array($verdict->purpose, $this->purposes, true)             => 'purpose',
            default                                                        => null,
        };
    }
}
