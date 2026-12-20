<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Infrastructure\Challenge;

use Nowo\AiGuardBundle\Domain\Catalog\Cidr;
use Nowo\AiGuardBundle\Domain\Challenge\PassBinding;
use Nowo\AiGuardBundle\Domain\Challenge\PassToken;
use Nowo\AiGuardBundle\Domain\Exception\ChallengeException;
use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;
use Nowo\AiGuardBundle\Domain\Port\PassTokenCodecInterface;
use SensitiveParameter;

use function base64_decode;
use function base64_encode;
use function count;
use function ctype_digit;
use function explode;
use function hash;
use function hash_equals;
use function hash_hmac;
use function implode;
use function is_string;
use function preg_match;
use function rtrim;
use function strlen;
use function strtr;

/**
 * The default challenge pass (Q-AG2-5): the cookie value is base64url(`v1.<key id>.<zones>.<expires>.<mac>`) with
 * `mac = HMAC-SHA256(secret of key id, "nowo-ai-guard/pass/v1|<key id>|<zones>|<expires>|sha256(prefix)|sha256(UA)")`.
 * The /24 or /48 network and the User-Agent are inside the MAC and never in the cookie, so a pass replayed from another
 * network or browser, a tampered or extended pass, and a pass of an unknown key all fail. The MAC is compared with
 * `hash_equals`. Rotation: passes are signed with the current key only; the previous keys (`challenge.previous`) are
 * still accepted until their passes expire. Stateless: no storage, no request data kept.
 */
final readonly class HmacPassTokenCodec implements PassTokenCodecInterface
{
    /** Shortest accepted secret, in bytes. */
    public const MIN_SECRET_BYTES = 32;

    /** Version of the format. */
    public const VERSION = 'v1';

    /** Longest accepted cookie value, in bytes. */
    private const MAX_LENGTH = 2048;

    /** Domain separation of the MAC. */
    private const LABEL = 'nowo-ai-guard/pass/v1';

    /** The expiry field. */
    private const MAX_EXPIRY_DIGITS = 12;

    /**
     * @param string $keyId id of the current key (written in every pass)
     * @param string $secret secret of the current key (env-only, at least 32 bytes)
     * @param array<string, string> $previous key id => secret of previous keys, accepted (never issued) during a rotation
     */
    public function __construct(private string $keyId, #[SensitiveParameter] private string $secret, #[SensitiveParameter] private array $previous = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function encode(PassToken $token, PassBinding $binding): string
    {
        if (strlen($this->secret) < self::MIN_SECRET_BYTES) {
            throw ChallengeException::weakSecret(self::MIN_SECRET_BYTES);
        }
        $prefix = Cidr::prefixOf($binding->clientIp);
        if ($prefix === '') {
            throw ChallengeException::unbound();
        }
        $zones = implode('~', $token->zones);
        $mac   = $this->mac($this->secret, $this->keyId, $zones, (string) $token->expiresAt, $prefix, $binding->userAgent);

        return self::base64(implode('.', [self::VERSION, $this->keyId, $zones, (string) $token->expiresAt, self::base64($mac)]));
    }

    /**
     * {@inheritDoc}
     */
    public function decode(string $value, PassBinding $binding, int $now): ?PassToken
    {
        if ($value === '' || strlen($value) > self::MAX_LENGTH || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            return null;
        }
        $raw   = base64_decode(strtr($value, '-_', '+/'), true);
        $parts = is_string($raw) ? explode('.', $raw) : [];
        if (count($parts) !== 5) {
            return null;
        }
        [$version, $keyId, $zones, $expires, $mac] = $parts;
        $secret                                    = $keyId === $this->keyId ? $this->secret : ($this->previous[$keyId] ?? null);
        $prefix                                    = Cidr::prefixOf($binding->clientIp);
        if ($version !== self::VERSION || $secret === null || strlen($secret) < self::MIN_SECRET_BYTES || $prefix === ''
            || $expires === '' || strlen($expires) > self::MAX_EXPIRY_DIGITS || !ctype_digit($expires)) {
            return null;
        }
        if (!hash_equals($this->mac($secret, $keyId, $zones, $expires, $prefix, $binding->userAgent), (string) base64_decode(strtr($mac, '-_', '+/'), true))) {
            return null;
        }
        $expiresAt = (int) $expires;
        if ($expiresAt <= $now) {
            return null;
        }
        try {
            return new PassToken($keyId, explode('~', $zones), $expiresAt);
        } catch (InvalidValueException) {
            return null;
        }
    }

    /**
     * The MAC of a pass.
     */
    private function mac(#[SensitiveParameter] string $secret, string $keyId, string $zones, string $expires, string $prefix, string $userAgent): string
    {
        return hash_hmac('sha256', implode('|', [self::LABEL, $keyId, $zones, $expires, hash('sha256', $prefix), hash('sha256', $userAgent)]), $secret, true);
    }

    /**
     * Unpadded base64url.
     */
    private static function base64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
