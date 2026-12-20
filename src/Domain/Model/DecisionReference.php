<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Model;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function preg_match;
use function strtoupper;
use function strtr;
use function trim;

/**
 * The 10-character reference shown on the 403 page ({@see DecisionId::reference()}): Crockford-style base32 without
 * I, L, O, U. {@see self::normalize()} reads what a person types: case-insensitive, `I` / `L` as `1`, `O` as `0`.
 */
final readonly class DecisionReference
{
    /** Length of a reference. */
    public const LENGTH = 10;

    /**
     * @throws InvalidValueException when the value is not a reference
     */
    public function __construct(public string $value)
    {
        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{10}$/D', $value) !== 1) {
            throw InvalidValueException::of('decision reference');
        }
    }

    /**
     * The reference a person typed, normalised (upper case, `I` / `L` → `1`, `O` → `0`); null when it is not one.
     */
    public static function normalize(string $input): ?self
    {
        $value = strtr(strtoupper(trim($input)), ['I' => '1', 'L' => '1', 'O' => '0']);

        return preg_match('/^[0-9A-HJKMNP-TV-Z]{10}$/D', $value) === 1 ? new self($value) : null;
    }

    /**
     * The reference of a decision id.
     */
    public static function of(DecisionId $id): self
    {
        return new self($id->reference());
    }
}
