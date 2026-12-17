<?php

declare(strict_types=1);

namespace Nowo\AiGuardBundle\Domain\Policy;

use Nowo\AiGuardBundle\Domain\Exception\InvalidValueException;

use function preg_match;
use function preg_quote;
use function str_replace;

/**
 * Selects the requests of a zone: path patterns (PCRE, as written), route-name globs (`*` = any characters) and host
 * names or globs. Patterns are compiled when the zone is built; an invalid pattern fails the container build.
 */
final readonly class ZoneMatcher
{
    /** @var list<string> */
    private array $paths;

    /** @var list<string> */
    private array $routes;

    /** @var list<string> */
    private array $hosts;

    /**
     * @param list<string> $paths PCRE bodies without delimiters, for example `^/kb(/|$)`
     * @param list<string> $routeGlobs route-name globs, for example `dashboard_*`
     * @param list<string> $hostGlobs host names or globs, for example `*.example.com`
     *
     * @throws InvalidValueException when a pattern does not compile
     */
    public function __construct(array $paths = [], array $routeGlobs = [], array $hostGlobs = [])
    {
        $compiled = [];
        foreach ($paths as $path) {
            $compiled[] = self::compile($path);
        }
        $this->paths  = $compiled;
        $this->routes = self::globs($routeGlobs, false);
        $this->hosts  = self::globs($hostGlobs, true);
    }

    /**
     * Whether a request belongs to the zone: any path, route or host criterion given matches (criteria of different
     * kinds are alternatives; a matcher with none never matches).
     */
    public function matches(string $path, ?string $routeName, string $host): bool
    {
        foreach ($this->paths as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }
        if ($routeName !== null) {
            foreach ($this->routes as $pattern) {
                if (preg_match($pattern, $routeName) === 1) {
                    return true;
                }
            }
        }
        foreach ($this->hosts as $pattern) {
            if (preg_match($pattern, $host) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compiles one PCRE body.
     *
     * @throws InvalidValueException when it does not compile
     */
    public static function compile(string $body): string
    {
        $pattern = '#' . str_replace('#', '\#', $body) . '#Du';
        if (@preg_match($pattern, '') === false) {
            throw InvalidValueException::of('zone path pattern');
        }

        return $pattern;
    }

    /**
     * Compiles globs to anchored patterns.
     *
     * @param list<string> $globs
     *
     * @return list<string>
     */
    private static function globs(array $globs, bool $caseInsensitive): array
    {
        $patterns = [];
        foreach ($globs as $glob) {
            $patterns[] = '#^' . str_replace('\*', '.*', preg_quote($glob, '#')) . '$#D' . ($caseInsensitive ? 'i' : '');
        }

        return $patterns;
    }
}
