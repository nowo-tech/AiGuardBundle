<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use DateTimeImmutable;

/**
 * Outcome of one sync of one source.
 */
final readonly class CatalogState
{
    /** Ranges accepted. */
    public const OK = 'ok';

    /** Fetched but identical to the accepted ranges. */
    public const UNCHANGED = 'unchanged';

    /** Fetch failed or refused; previous ranges kept. */
    public const FAILED = 'failed';

    /** Format not read by this version. */
    public const SKIPPED = 'skipped';

    /**
     * @param string $status `ok`, `unchanged`, `failed`, `skipped`
     * @param string|null $errorCode stable error code when failed
     */
    public function __construct(
        public string $sourceUrl,
        public string $catalogVersion,
        public DateTimeImmutable $checkedAt,
        public string $status,
        public ?string $contentHash = null,
        public int $prefixCount = 0,
        public ?string $errorCode = null,
    ) {
    }
}
