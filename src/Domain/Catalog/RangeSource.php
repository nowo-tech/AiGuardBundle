<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Catalog;

use function in_array;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Where a vendor publishes the IP ranges of a crawler: an https URL and its format. `prefixes_json` is always read;
 * `sail_toml` and `cidr_text` (0.2.1) only when the host lists them in `catalog.formats`. The synthetic `rdns`
 * sources (`rdns:<entry id>`, 0.2.1) hold the addresses the reverse-DNS check verified; they are never fetched.
 */
final readonly class RangeSource
{
    /** Format of the JSON prefix lists most vendors publish. */
    public const PREFIXES_JSON = 'prefixes_json';

    /** SAIL document (Internet-Draft, TOML), read from 0.2.1 when enabled in `catalog.formats`. */
    public const SAIL_TOML = 'sail_toml';

    /** One network per line with `#` comments, read from 0.2.1 when enabled in `catalog.formats`. */
    public const CIDR_TEXT = 'cidr_text';

    /** Synthetic source of the addresses verified by reverse DNS (0.2.1). */
    public const RDNS = 'rdns';

    /** URL prefix of the synthetic reverse-DNS sources. */
    public const RDNS_PREFIX = 'rdns:';

    /** Formats this version can parse. */
    public const READABLE = [self::PREFIXES_JSON, self::SAIL_TOML, self::CIDR_TEXT];

    /** Whether the host enabled the format. */
    public bool $enabled;

    /**
     * @param bool|null $enabled whether the host enabled the format (`catalog.formats`); null: only `prefixes_json`
     */
    public function __construct(public string $url, public string $format, ?bool $enabled = null)
    {
        $this->enabled = $enabled ?? $format === self::PREFIXES_JSON;
    }

    /**
     * The synthetic source of the addresses an entry's reverse-DNS check verified.
     */
    public static function rdns(string $entryId): self
    {
        return new self(self::RDNS_PREFIX . $entryId, self::RDNS, false);
    }

    /**
     * Whether the ranges of this source are fetched and read: a readable format the host enabled.
     */
    public function isSupported(): bool
    {
        return $this->enabled && in_array($this->format, self::READABLE, true);
    }

    /**
     * The entry id of a synthetic reverse-DNS source, null for any other source.
     */
    public function rdnsEntry(): ?string
    {
        return $this->format === self::RDNS && str_starts_with($this->url, self::RDNS_PREFIX) ? substr($this->url, strlen(self::RDNS_PREFIX)) : null;
    }
}
