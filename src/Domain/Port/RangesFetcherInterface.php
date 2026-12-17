<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Port;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;

/**
 * Fetches a vendor ranges file (catalog sync only, never on the request path). The default goes through
 * OutboundUrlGuard: https only, host allowlist, no redirects, timeout and size cap.
 */
interface RangesFetcherInterface
{
    /**
     * The body of the file.
     *
     * @throws CatalogException when the URL is refused, the request fails, or the body is too large
     */
    public function fetch(string $url): string;
}
