<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

/**
 * Where a vendor publishes the IP ranges of a crawler: an https URL and its format (`prefixes_json`; `sail_toml` is
 * read from 0.3).
 */
final readonly class RangeSource
{
    /** Format of the JSON prefix lists most vendors publish. */
    public const PREFIXES_JSON = 'prefixes_json';

    /** SAIL document (Internet-Draft), parsed from 0.3. */
    public const SAIL_TOML = 'sail_toml';

    /**
     * Creates the range source.
     */
    public function __construct(public string $url, public string $format)
    {
    }

    /**
     * Whether 0.1 can read this format.
     */
    public function isSupported(): bool
    {
        return $this->format === self::PREFIXES_JSON;
    }
}
