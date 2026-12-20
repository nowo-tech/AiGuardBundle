<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Challenge;

use function is_string;
use function preg_match;
use function str_starts_with;
use function strlen;

/**
 * Where the visitor goes after solving a challenge (design section 7.1, no open redirect): only a same-origin path, a
 * single leading `/` (never `//`), no backslash, no control character or whitespace (browsers drop tabs and new
 * lines, which would turn `/\t/host` into `//host`), at most 2048 bytes. Anything else becomes `/`.
 */
final class ReturnPath
{
    /** Longest accepted path, in bytes. */
    public const MAX_BYTES = 2048;

    /** Where an unsafe value goes. */
    public const ROOT = '/';

    /**
     * The safe path of a submitted value.
     */
    public static function of(mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > self::MAX_BYTES || !str_starts_with($value, '/')
            || str_starts_with($value, '//') || preg_match('/[\\\\\s\x00-\x1F\x7F]/', $value) === 1) {
            return self::ROOT;
        }

        return $value;
    }
}
