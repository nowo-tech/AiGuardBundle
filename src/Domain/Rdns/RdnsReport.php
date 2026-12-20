<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Rdns;

/**
 * Outcome of one reverse-DNS verify run (counts only, never an address).
 */
final readonly class RdnsReport
{
    /**
     * @param int $checked candidates looked up
     * @param int $verified addresses verified (PTR in a suffix of the entry, forward lookup back to the address)
     * @param int $rejected addresses that failed the check (kept as a keyed hash for `rdns.negative_ttl`)
     * @param int $skipped candidates dropped without a lookup (expired, already known, entry not checked by rDNS)
     * @param int $lookups DNS queries sent
     * @param bool $exhausted whether the run stopped at `rdns.max_lookups` or `rdns.run_budget`
     * @param int $expired verified addresses dropped after `rdns.positive_ttl` or over `rdns.max_verified_per_entry`
     * @param bool $locked whether the run was skipped because another run holds the lock
     */
    public function __construct(
        public int $checked = 0,
        public int $verified = 0,
        public int $rejected = 0,
        public int $skipped = 0,
        public int $lookups = 0,
        public bool $exhausted = false,
        public int $expired = 0,
        public bool $locked = false,
    ) {
    }
}
