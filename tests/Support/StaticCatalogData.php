<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Tests\Support;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;
use Nowo\AiGuardBundle\Domain\Port\CatalogDataInterface;

/**
 * The test catalog ({@see Make::entries()}).
 */
final readonly class StaticCatalogData implements CatalogDataInterface
{
    /**
     * @param list<CatalogEntry>|null $entries
     */
    public function __construct(private ?array $entries = null, private string $version = '0.1.0')
    {
    }

    public function version(): string
    {
        return $this->version;
    }

    public function entries(): array
    {
        return $this->entries ?? Make::entries();
    }
}
