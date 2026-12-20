<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Decision;

use DateTimeImmutable;

use function hash_equals;
use function substr;

/**
 * A stored decision row as the admin pages read it. The prefix and User-Agent hashes are never exposed in full:
 * {@see self::prefixHashShort()} gives the first 8 hex characters.
 */
final readonly class StoredDecision
{
    /**
     * @param list<string> $evidence evidence codes
     */
    public function __construct(
        public string $id,
        public ?string $reference,
        public DateTimeImmutable $createdAt,
        public string $zone,
        public ?string $tenant,
        public string $verdictClass,
        public ?string $entryId,
        public ?string $operatorId,
        public string $purpose,
        public string $band,
        public string $action,
        public string $wouldAction,
        public string $reasonCode,
        public string $ruleRef,
        public array $evidence,
        private string $ipPrefixHash,
        public string $keyEpoch,
        public ?string $uaExcerpt,
        public ?string $routeName,
        public ?string $correlationId,
        public string $catalogVersion,
    ) {
    }

    /**
     * The first 8 hex characters of the IP-prefix hash (enough to see that two rows share a network in one month).
     */
    public function prefixHashShort(): string
    {
        return substr($this->ipPrefixHash, 0, 8);
    }

    /**
     * Whether a network hash of the same key epoch is this row's (an appeal's, 0.2 S4); null across epochs (the key
     * rotates monthly, so the hashes cannot be compared).
     */
    public function sameNetwork(string $ipPrefixHash, string $keyEpoch): ?bool
    {
        return $keyEpoch === $this->keyEpoch ? hash_equals($this->ipPrefixHash, $ipPrefixHash) : null;
    }
}
