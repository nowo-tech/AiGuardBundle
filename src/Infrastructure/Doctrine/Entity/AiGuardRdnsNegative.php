<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_rdns_negative` (0.2.1): the keyed hash of an address that failed the
 * reverse-DNS check, skipped until it expires (written through DBAL, `DbalRdnsCandidateStore`). XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_rdns_negative')]
#[ORM\Index(name: 'ai_guard_rdns_negative_expires_idx', columns: ['expires_at'])]
class AiGuardRdnsNegative
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'addr_hash', type: 'string', length: 64, options: ['fixed' => true])]
        public readonly string $addrHash,
        #[ORM\Column(name: 'entry_id', type: 'string', length: 64)]
        public readonly string $entryId,
        #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $expiresAt,
    ) {
    }
}
