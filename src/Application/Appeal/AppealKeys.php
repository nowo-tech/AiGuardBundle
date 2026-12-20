<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Appeal;

use Nowo\AiGuardBundle\Application\Policy\AllowPrefixKey;
use Nowo\AiGuardBundle\Domain\Allow\AllowEntryException;
use SensitiveParameter;

use function count;
use function ctype_digit;
use function explode;
use function hash_equals;
use function hash_hmac;
use function strlen;
use function substr;

/**
 * The keyed values of the appeals (0.2 S4), all HMAC-SHA256 under the env-only `allowlist.prefix_key_secret` (at least
 * 32 bytes), each with its own label:
 *
 * - the link token of the 403 and challenge pages (`?t=`): the time the reference was shown, signed with the
 *   reference, so a reference is accepted only within the decision retention window and only from a page that showed it;
 * - the form token (stateless CSRF): an expiry signed with the reference and the network key of the visitor, so a
 *   form cannot be posted from another network or after an hour;
 * - the contact hash (64 hex) that erasure and export look a contact e-mail up by;
 * - the keys of the rate-limit counters (no reference or address in the cache).
 *
 * Tokens are compared in constant time. Stateless.
 */
final readonly class AppealKeys
{
    /** Lifetime of a form token, in seconds. */
    public const FORM_TTL = 3600;

    /** Hex characters of a token's MAC (128 bits). */
    private const MAC_HEX = 32;

    /**
     * @param string $secret `allowlist.prefix_key_secret`
     */
    public function __construct(#[SensitiveParameter] private string $secret)
    {
    }

    /**
     * The link token of a reference shown at `$issuedAt` (Unix time): `<time>.<mac>`.
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function linkToken(string $reference, int $issuedAt): string
    {
        return $issuedAt . '.' . $this->mac('link', $reference . '|' . $issuedAt);
    }

    /**
     * The time a valid link token was issued at; null for anything else.
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function linkIssuedAt(string $reference, string $token): ?int
    {
        $time = $this->verified('link', $token, static fn (string $time): string => $reference . '|' . $time);

        return $time === null ? null : (int) $time;
    }

    /**
     * The form token of a reference for a network key, valid until `$expires` (Unix time).
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function formToken(string $reference, string $networkKey, int $expires): string
    {
        return $expires . '.' . $this->mac('form', $reference . '|' . $networkKey . '|' . $expires);
    }

    /**
     * Whether a form token was issued for the reference and network key and is not expired at `$now`.
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function formTokenValid(string $reference, string $networkKey, string $token, int $now): bool
    {
        $expires = $this->verified('form', $token, static fn (string $time): string => $reference . '|' . $networkKey . '|' . $time);

        return $expires !== null && (int) $expires >= $now && (int) $expires <= $now + self::FORM_TTL;
    }

    /**
     * The lookup hash of a normalised contact e-mail (64 hex).
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function contactHash(string $email): string
    {
        return $this->hmac('contact', $email);
    }

    /**
     * The key of a rate-limit counter.
     *
     * @throws AllowEntryException when the secret is shorter than 32 bytes
     */
    public function counterKey(string $scope, string $value): string
    {
        return $this->hmac('rate/' . $scope, $value);
    }

    /**
     * The time part of a token whose MAC matches, or null.
     *
     * @param callable(string): string $message the signed message of a time part
     *
     * @throws AllowEntryException
     */
    private function verified(string $label, string $token, callable $message): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || strlen($parts[0]) > 12 || !ctype_digit($parts[0]) || strlen($parts[1]) !== self::MAC_HEX) {
            return null;
        }

        return hash_equals($this->mac($label, $message($parts[0])), $parts[1]) ? $parts[0] : null;
    }

    /**
     * A token MAC (the first 128 bits, hex).
     *
     * @throws AllowEntryException
     */
    private function mac(string $label, string $message): string
    {
        return substr($this->hmac($label, $message), 0, self::MAC_HEX);
    }

    /**
     * HMAC-SHA256 hex of a labelled message.
     *
     * @throws AllowEntryException
     */
    private function hmac(string $label, string $message): string
    {
        if (!AllowPrefixKey::isStrong($this->secret)) {
            throw AllowEntryException::weakSecret();
        }

        return hash_hmac('sha256', 'nowo-ai-guard/appeal-' . $label . '/v1/' . $message, $this->secret);
    }
}
