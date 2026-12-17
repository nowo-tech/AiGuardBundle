<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Event;

/**
 * A ranges source could not be fetched or was refused by the plausibility gate; its previous ranges stay in use.
 */
final readonly class AiCatalogSyncFailed
{
    /**
     * @param string $errorCode stable code (`RANGES_FETCH_FAILED`, `RANGES_IMPLAUSIBLE`, …)
     */
    public function __construct(public string $sourceUrl, public string $errorCode)
    {
    }
}
