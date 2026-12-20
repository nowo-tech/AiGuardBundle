<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Policy;

use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use SensitiveParameter;

use function hash_hmac;
use function strlen;

/**
 * The stable key of a prefix allow entry (Q-AG2-4): `HMAC-SHA256(allowlist.prefix_key_secret, label | /24 or /48)`,
 * 64 hex. The secret is env-only and does not rotate monthly (unlike the decision hash key), so entries survive the
 * month and no address is stored. A secret under 32 bytes is refused when a key is asked for.
 */
final readonly class AllowPrefixKey
{
    /** Shortest accepted secret, in bytes. */
    public const MIN_SECRET_BYTES = 32;

    /** Domain separation from the decision hash. */
    private const LABEL = 'nowo-ai-guard/allow-prefix/v1/';

    /**
     * @param string $secret `allowlist.prefix_key_secret`
     */
    public function __construct(#[SensitiveParameter] private string $secret)
    {
    }

    /**
     * Whether a secret is long enough.
     */
    public static function isStrong(string $secret): bool
    {
        return strlen($secret) >= self::MIN_SECRET_BYTES;
    }

    /**
     * The key of the network of an address; null for anything that is not an IP address.
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function keyOf(string $ip): ?string
    {
        if (!self::isStrong($this->secret)) {
            throw AllowEntryException::weakSecret();
        }
        $prefix = Cidr::prefixOf($ip);

        return $prefix === '' ? null : hash_hmac('sha256', self::LABEL . $prefix, $this->secret);
    }
}
