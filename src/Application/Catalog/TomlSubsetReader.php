<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Application\Catalog;

use Nowo\AiGuardBundle\Domain\Exception\CatalogException;

use function array_key_exists;
use function ctype_digit;
use function implode;
use function is_string;
use function preg_match;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;

/**
 * Reads the strict TOML subset a SAIL document needs (0.2.1, no TOML dependency): `#` comments, `key = value` lines,
 * `[table]` and `[[array.of.tables]]` headers, basic (`"…"`, escapes `\"` `\\` `\n` `\t` only) and literal (`'…'`)
 * one-line strings, bare scalars (booleans, integers and dates, kept as tokens), and arrays of those over several
 * lines (nested at most {@see self::MAX_DEPTH} deep). Inline tables, multi-line strings, dotted keys and duplicate
 * keys are refused. Stateless: every call parses its own body.
 */
final readonly class TomlSubsetReader
{
    /** Deepest array nesting accepted. */
    public const MAX_DEPTH = 2;

    /** Bare keys. */
    private const BARE_KEY = '/\G[A-Za-z0-9_-]+/';

    /** Bare scalars: booleans, integers, floats, dates and times. */
    private const BARE_VALUE = '/\G[A-Za-z0-9_:.+-]+/';

    /**
     * The arrays of tables of a document by name (`[[prefix_sets]]` ⇒ `prefix_sets`), each table as key ⇒ value.
     * Values of plain `[table]` sections and of the root are checked, then dropped.
     *
     * @throws CatalogException `RANGES_INVALID` on anything outside the subset
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function read(string $body): array
    {
        $arrays  = [];
        $current = [];
        $name    = null;
        $offset  = 0;
        $length  = strlen($body);
        while ($offset < $length) {
            $offset = self::skipBlank($body, $offset, true);
            if ($offset >= $length) {
                break;
            }
            if ($body[$offset] === '[') {
                if ($name !== null) {
                    $arrays[$name][] = $current;
                }
                $current         = [];
                [$name, $offset] = self::header($body, $offset);
            } else {
                [$key, $value, $offset] = self::pair($body, $offset);
                if (array_key_exists($key, $current)) {
                    throw self::invalid();
                }
                $current[$key] = $value;
            }
            $offset = self::endOfLine($body, $offset);
        }
        if ($name !== null) {
            $arrays[$name][] = $current;
        }
        $tables = [];
        foreach ($arrays as $key => $list) {
            if (is_string($key) && str_starts_with($key, '[')) {
                $tables[substr($key, 1)] = $list;
            }
        }

        return $tables;
    }

    /**
     * A table header: `[[a.b]]` gives `[a.b`, `[a]` gives `a` (plain tables are dropped by the caller).
     *
     * @return array{0: string, 1: int}
     */
    private static function header(string $body, int $offset): array
    {
        $array = substr($body, $offset, 2) === '[[';
        $start = $offset + ($array ? 2 : 1);
        $close = strpos($body, $array ? ']]' : ']', $start);
        $name  = $close === false ? '' : substr($body, $start, $close - $start);
        if (preg_match('/^\s*[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*\s*$/D', $name) !== 1) {
            throw self::invalid();
        }
        $name = (string) preg_replace('/\s+/', '', $name);
        if (ctype_digit($name)) {
            // A digit-only table name would become an integer array key; no SAIL table is named so (ZNW-L1).
            throw self::invalid();
        }

        return [($array ? '[' : '') . $name, (int) $close + ($array ? 2 : 1)];
    }

    /**
     * A `key = value` pair.
     *
     * @return array{0: string, 1: mixed, 2: int}
     */
    private static function pair(string $body, int $offset): array
    {
        if ($body[$offset] === '"' || $body[$offset] === "'") {
            [$key, $offset] = self::string($body, $offset);
        } elseif (preg_match(self::BARE_KEY, $body, $match, 0, $offset) === 1) {
            $key = $match[0];
            $offset += strlen($key);
        } else {
            throw self::invalid();
        }
        $offset = self::skipBlank($body, $offset, false);
        if (($body[$offset] ?? '') !== '=') {
            throw self::invalid();
        }
        [$value, $offset] = self::value($body, self::skipBlank($body, $offset + 1, false), 0);

        return [$key, $value, $offset];
    }

    /**
     * A value: string, array or bare scalar.
     *
     * @return array{0: mixed, 1: int}
     */
    private static function value(string $body, int $offset, int $depth): array
    {
        $char = $body[$offset] ?? '';
        if ($char === '"' || $char === "'") {
            return self::string($body, $offset);
        }
        if ($char === '[') {
            return self::array($body, $offset, $depth + 1);
        }
        if (preg_match(self::BARE_VALUE, $body, $match, 0, $offset) !== 1) {
            throw self::invalid();
        }
        $token = $match[0];
        $offset += strlen($token);
        if ($token === 'true' || $token === 'false') {
            return [$token === 'true', $offset];
        }

        return [preg_match('/^[+-]?[0-9]+$/D', $token) === 1 ? (int) $token : $token, $offset];
    }

    /**
     * An array over one or more lines (comments and a trailing comma allowed).
     *
     * @return array{0: list<mixed>, 1: int}
     */
    private static function array(string $body, int $offset, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw self::invalid();
        }
        $items  = [];
        $offset = self::skipBlank($body, $offset + 1, true);
        while (($body[$offset] ?? '') !== ']') {
            [$items[], $offset] = self::value($body, $offset, $depth);
            $offset             = self::skipBlank($body, $offset, true);
            $char               = $body[$offset] ?? '';
            if ($char === ',') {
                $offset = self::skipBlank($body, $offset + 1, true);
            } elseif ($char !== ']') {
                throw self::invalid();
            }
        }

        return [$items, $offset + 1];
    }

    /**
     * A one-line basic or literal string.
     *
     * @return array{0: string, 1: int}
     */
    private static function string(string $body, int $offset): array
    {
        $quote = $body[$offset];
        if (substr($body, $offset, 3) === $quote . $quote . $quote) {
            throw self::invalid();
        }
        $parts = [];
        $index = $offset + 1;
        $limit = strlen($body);
        while ($index < $limit) {
            $char = $body[$index];
            if ($char === $quote) {
                return [implode('', $parts), $index + 1];
            }
            if ($char === "\n" || $char === "\r") {
                break;
            }
            if ($char === '\\' && $quote === '"') {
                $parts[] = match ($body[$index + 1] ?? '') {
                    '"'     => '"',
                    '\\'    => '\\',
                    'n'     => "\n",
                    't'     => "\t",
                    default => throw self::invalid(),
                };
                $index += 2;

                continue;
            }
            $parts[] = $char;
            ++$index;
        }

        throw self::invalid();
    }

    /**
     * Skips spaces and tabs (and with `$lines` newlines and comments).
     */
    private static function skipBlank(string $body, int $offset, bool $lines): int
    {
        $length = strlen($body);
        while ($offset < $length) {
            $char = $body[$offset];
            if ($char === ' ' || $char === "\t" || ($lines && ($char === "\n" || $char === "\r"))) {
                ++$offset;
            } elseif ($lines && $char === '#') {
                $end    = strpos($body, "\n", $offset);
                $offset = $end === false ? $length : $end;
            } else {
                break;
            }
        }

        return $offset;
    }

    /**
     * After a statement only blanks and a comment may follow on the line.
     */
    private static function endOfLine(string $body, int $offset): int
    {
        $offset = self::skipBlank($body, $offset, false);
        $length = strlen($body);
        if ($offset >= $length) {
            return $offset;
        }
        if ($body[$offset] === '#') {
            $end = strpos($body, "\n", $offset);

            return $end === false ? $length : $end + 1;
        }
        if ($body[$offset] === "\n" || $body[$offset] === "\r") {
            return $offset + 1;
        }

        throw self::invalid();
    }

    /**
     * The error of a document outside the subset.
     */
    private static function invalid(): CatalogException
    {
        return new CatalogException('RANGES_INVALID', 'The SAIL document is not in the accepted TOML subset.');
    }
}
