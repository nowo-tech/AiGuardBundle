<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Catalog\CatalogEntry;

/**
 * The catalog entries (default: `nowo-tech/ai-crawler-catalog`, validated when read).
 */
interface CatalogDataInterface
{
    /**
     * The data version (`catalog_version`).
     */
    public function version(): string;

    /**
     * The entries.
     *
     * @return list<CatalogEntry>
     */
    public function entries(): array;
}
