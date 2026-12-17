<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Catalog\IpRangeSet;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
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
    /** Broadest IPv4 allowlist network (audit ZMG-I2, same floor as the ranges gate). */
    public const MIN_PREFIX_V4 = 8;

    /** Broadest IPv6 allowlist network. */
    public const MIN_PREFIX_V6 = 16;

    /**
     * @param list<string> $operators operator ids
     * @param list<string> $operatorGroups operator groups (default `search_engine`)
     * @param list<Purpose> $purposes
     *
     * @throws InvalidValueException when a CIDR is broader than /8 (IPv4) or /16 (IPv6)
     */
    public function __construct(
        public array $operators = [],
        public array $operatorGroups = ['search_engine'],
        public array $purposes = [],
        public IpRangeSet $cidrs = new IpRangeSet([]),
    ) {
        foreach ($cidrs->networks() as $network) {
            if ($network->prefix < ($network->isIpv6() ? self::MIN_PREFIX_V6 : self::MIN_PREFIX_V4)) {
                throw InvalidValueException::of('allowlist CIDR (broader than /8 or /16)');
            }
        }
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
