<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>ai_guard_catalog_state`: one catalog sync outcome per source (written through DBAL, `DbalCatalogStateStore`). XML twin in `Resources/config/doctrine`.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ai_guard_catalog_state')]
#[ORM\Index(name: 'ai_guard_catalog_state_source_idx', columns: ['source_url', 'checked_at'])]
class AiGuardCatalogState
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'source_url', type: 'string', length: 255)]
        public readonly string $sourceUrl,
        #[ORM\Column(name: 'catalog_version', type: 'string', length: 64)]
        public readonly string $catalogVersion,
        #[ORM\Column(name: 'checked_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $checkedAt,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'content_hash', type: 'string', length: 64, nullable: true)]
        public readonly ?string $contentHash,
        #[ORM\Column(name: 'prefix_count', type: 'integer')]
        public readonly int $prefixCount,
        #[ORM\Column(name: 'error_code', type: 'string', length: 32, nullable: true)]
        public readonly ?string $errorCode,
    ) {
    }
}
