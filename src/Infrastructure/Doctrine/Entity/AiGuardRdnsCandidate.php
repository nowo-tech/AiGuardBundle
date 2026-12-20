<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_rdns_candidate` (0.2.1): an address claiming an entry verified by reverse DNS,
 * kept at most `rdns.candidate_ttl` (written through DBAL, `DbalRdnsCandidateStore`). XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_rdns_candidate')]
#[ORM\Index(name: 'ai_guard_rdns_candidate_seen_idx', columns: ['first_seen'])]
#[ORM\Index(name: 'ai_guard_rdns_candidate_network_idx', columns: ['entry_id', 'network'])]
class AiGuardRdnsCandidate
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'entry_id', type: 'string', length: 64)]
        public readonly string $entryId,
        #[ORM\Id]
        #[ORM\Column(name: 'address', type: 'string', length: 45)]
        public readonly string $address,
        #[ORM\Column(name: 'network', type: 'string', length: 64)]
        public readonly string $network,
        #[ORM\Column(name: 'first_seen', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $firstSeen,
    ) {
    }
}
