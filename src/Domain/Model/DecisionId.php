<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function bindec;
use function hex2bin;
use function ord;
use function preg_match;
use function sprintf;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;

/**
 * Id of a decision: a lowercase UUID (version 7 from the default generator). `reference()` is the short base32 form
 * shown on the 403 page (10 characters, from the random tail, so it does not reveal the time).
 */
final readonly class DecisionId
{
    /** Crockford-style base32 alphabet without I, L, O, U. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public string $value;

    /**
     * @throws InvalidValueException when the value is not a UUID
     */
    public function __construct(string $value)
    {
        $value = strtolower($value);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value) !== 1) {
            throw InvalidValueException::of('decision id');
        }
        $this->value = $value;
    }

    /**
     * The 10-character reference of the 403 page: the last 50 bits of the id in base32.
     */
    public function reference(): string
    {
        $bytes = (string) hex2bin(substr(str_replace('-', '', $this->value), -14));
        $bits  = '';
        for ($i = 0, $n = strlen($bytes); $i < $n; ++$i) {
            $bits .= sprintf('%08b', ord($bytes[$i]));
        }
        $bits      = substr($bits, -50);
        $reference = '';
        for ($i = 0; $i < 50; $i += 5) {
            $reference .= self::ALPHABET[(int) bindec(substr($bits, $i, 5))];
        }

        return $reference;
    }
}
