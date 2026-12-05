<?php

declare(strict_types=1);

namespace Ryra\Core\Route;

use Ryra\Core\Route\Exception\BadRouteException;

/**
 * Parses FastRoute-compatible route patterns into plain "route variants".
 *
 * Supported syntax:
 *
 *   /user/{id}                  named placeholder, matches one segment
 *   /user/{id:\d+}              placeholder with a custom constraint
 *   /posts/{year:\d{4}}/{slug}  nested braces in constraints are supported
 *   /archive[/{year:\d{4}}]     optional (trailing) segments
 *   /files/{path:.+}            trailing catch-all (constraint may match "/")
 *   /files/{*path}              shorthand for {path:.+}
 *
 * A pattern containing optional segments produces one variant per possible
 * expansion, so every variant is a flat list of literal and placeholder parts:
 *
 *   ['/archive']                                (from /archive[/{year:\d{4}}])
 *   ['/archive/', ['year', '\d{4}']]
 *
 * At build time the compiler turns every variant into path segments, which is
 * what the code generator consumes. Parsing never happens during dispatch.
 */
final class RouteParser
{
    /**
     * Matches a `{name}` or `{name:regex}` placeholder. The second group uses
     * a self-reference ((?-1), FastRoute's trick) so constraints may contain
     * balanced braces, e.g. {year:\d{4}} or {id:\d{2,3}}.
     */
    public const VARIABLE_REGEX = '\{\s*([a-zA-Z_][a-zA-Z0-9_-]*)\s*(?::\s*([^{}]*(?:\{(?-1)\}[^{}]*)*))?\}';

    public const DEFAULT_REGEX = '[^/]+';

    /** @var array<string, list<list<string|array{0: string, 1: string}>>> */
    private array $cache = [];

    /**
     * Ensures a pattern starts with a leading slash.
     */
    public static function normalize(string $pattern): string
    {
        if ($pattern === '') {
            return '/';
        }

        return $pattern[0] === '/' ? $pattern : '/' . $pattern;
    }

    /**
     * Compiles a user supplied constraint into an anchored, dot-all pattern.
     */
    public static function compileConstraint(string $requirement): string
    {
        return '~\A(?:' . $requirement . ')\z~';
    }

    /**
     * True when a constraint is able to match "/", i.e. when the placeholder
     * has to be treated as a catch-all spanning multiple path segments.
     */
    public static function spansSlashes(string $requirement): bool
    {
        if ($requirement === self::DEFAULT_REGEX) {
            return false;
        }

        return @preg_match(self::compileConstraint($requirement), '/') === 1;
    }

    /**
     * @return list<list<string|array{0: string, 1: string}>>
     */
    public function parse(string $route): array
    {
        return $this->cache[$route] ??= $this->parseUncached(self::expandWildcards($route));
    }

    private static function expandWildcards(string $route): string
    {
        if (!str_contains($route, '{*')) {
            return $route;
        }

        return preg_replace('~\{\*([a-zA-Z_][a-zA-Z0-9_-]*)\}~', '{$1:.+}', $route) ?? $route;
    }

    /**
     * @return list<list<string|array{0: string, 1: string}>>
     */
    private function parseUncached(string $route): array
    {
        $routeWithoutClosingOptionals = rtrim($route, ']');
        $numOptionals = strlen($route) - strlen($routeWithoutClosingOptionals);

        // Split on every "[" that is not part of a placeholder. Placeholders
        // may contain character classes, e.g. {id:[0-9]+}, hence (*SKIP)(*F).
        $segments = preg_split(
            '~' . self::VARIABLE_REGEX . '(*SKIP)(*F) | \[~x',
            $routeWithoutClosingOptionals,
        );

        if ($segments === false) {
            throw new BadRouteException(sprintf('Unable to parse route "%s".', $route));
        }

        if ($numOptionals !== count($segments) - 1) {
            if (preg_match('~' . self::VARIABLE_REGEX . '(*SKIP)(*F) | \]~x', $routeWithoutClosingOptionals) === 1) {
                throw new BadRouteException('Optional segments can only occur at the end of a route.');
            }

            throw new BadRouteException("Number of opening '[' and closing ']' does not match.");
        }

        $currentRoute = '';
        $routeDatas = [];

        foreach ($segments as $n => $segment) {
            if ($segment === '' && $n !== 0) {
                throw new BadRouteException('Empty optional part.');
            }

            $currentRoute .= $segment;
            $routeDatas[] = $this->parsePlaceholders($currentRoute);
        }

        return $routeDatas;
    }

    /**
     * @return list<string|array{0: string, 1: string}>
     */
    private function parsePlaceholders(string $route): array
    {
        if (preg_match_all(
            '~' . self::VARIABLE_REGEX . '~x',
            $route,
            $matches,
            PREG_OFFSET_CAPTURE | PREG_SET_ORDER,
        ) === 0) {
            return [$route];
        }

        $offset = 0;
        $routeData = [];

        foreach ($matches as $set) {
            if ($set[0][1] > $offset) {
                $routeData[] = substr($route, $offset, $set[0][1] - $offset);
            }

            $regex = isset($set[2]) ? trim($set[2][0]) : self::DEFAULT_REGEX;

            if ($regex === '') {
                throw new BadRouteException(sprintf(
                    'Placeholder "%s" in route "%s" has an empty matching regex.',
                    $set[1][0],
                    $route,
                ));
            }

            $routeData[] = [$set[1][0], $regex];
            $offset = $set[0][1] + strlen($set[0][0]);
        }

        if ($offset !== strlen($route)) {
            $routeData[] = substr($route, $offset);
        }

        return $routeData;
    }
}
