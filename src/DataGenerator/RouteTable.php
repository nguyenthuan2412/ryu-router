<?php

declare(strict_types=1);

namespace Ryu\Route\DataGenerator;

use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\BadRouteException;
use Ryu\Route\RouteParser;

/**
 * Builds the compile-time route tables consumed by the code generator.
 *
 * Algorithm:
 *
 *   1. Routes without placeholders go into a flat hash map:
 *          static[method][uri] => [handler, middleware]          O(1)
 *
 *   2. Routes with placeholders go into a segment route tree. Every node has:
 *          's' => [segment => node]        static children (hash lookup)
 *          'p' => null | list<[name, constraint, node]>   one-segment params
 *          'w' => null | list<[name, constraint, handler, middleware]>  catch-alls
 *          'h' => null | [handler, middleware]            terminal handler
 *
 * Dispatch walks the path segment by segment, preferring static children, then
 * parameter children, then catch-alls, backtracking when a subtree dead-ends.
 * No regular expression is involved unless the route author declared a
 * constraint such as {id:\d+} (then the value of that single segment is
 * validated with one anchored preg_match).
 *
 * The whole table is plain arrays, so it can be exported to a PHP file and
 * loaded with a single require() in production.
 */
final class RouteTable
{
    /**
     * Largest supported path segment count (guards against pathological input).
     */
    private const MAX_DEPTH = 256;

    private RouteParser $parser;

    /** @var array<string, array<string, array{0: mixed, 1: array}>> */
    private array $staticRoutes = [];

    /** @var array<string, array{s: array, p: null|array, w: null|array, h: null|array}> */
    private array $trees = [];

    /** @var array<string, array<string, true>> */
    private array $signatures = [];

    /** @var array<string, string> */
    private array $names = [];

    public function __construct(?RouteParser $parser = null)
    {
        $this->parser = $parser ?? new RouteParser();
    }

    /**
     * @param string|list<string> $methods
     * @param array<string|int, mixed> $middleware
     */
    public function addRoute(string|array $methods, string $pattern, mixed $handler, array $middleware = [], ?string $name = null): void
    {
        $pattern = RouteParser::normalize($pattern);
        $variants = $this->parser->parse($pattern);
        $methods = (array) $methods;

        if ($methods === []) {
            throw new BadRouteException(sprintf('Route "%s" has no HTTP method registered.', $pattern));
        }

        foreach ($methods as $method) {
            $method = strtoupper((string) $method);

            if ($method === 'ANY') {
                $method = '*';
            }

            foreach ($variants as $variant) {
                if (count($variant) === 1 && is_string($variant[0])) {
                    $this->addStaticRoute($method, $variant[0], $handler, $middleware);
                    continue;
                }

                $this->addTrieRoute($method, $variant, $handler, $middleware, $pattern);
            }
        }

        if ($name !== null) {
            if (isset($this->names[$name])) {
                throw new BadRouteException(sprintf('Route name "%s" is already in use.', $name));
            }

            $this->names[$name] = $pattern;
        }
    }

    /**
     * @param array<string|int, mixed> $middleware
     */
    private function addStaticRoute(string $method, string $uri, mixed $handler, array $middleware): void
    {
        if (isset($this->staticRoutes[$method][$uri])) {
            throw new BadRouteException(sprintf(
                'Cannot register two routes matching "%s" for method "%s".',
                $uri,
                $method,
            ));
        }

        // Precompute the whole FastRoute-compatible result so a static hit is
        // one isset() plus a return, with zero allocation at dispatch time.
        $this->staticRoutes[$method][$uri] = [Dispatcher::FOUND, $handler, [], $middleware];
    }

    /**
     * @param list<string|array{0: string, 1: string}> $variant
     * @param array<string|int, mixed> $middleware
     */
    private function addTrieRoute(string $method, array $variant, mixed $handler, array $middleware, string $pattern): void
    {
        $tokens = $this->tokenize($variant, $pattern);

        $signature = '';

        foreach ($tokens as $token) {
            $signature .= $token[0] . ':' . ($token[1] ?? '') . ':'
                . ($token[2] ?? '') . ':' . ($token[3] ?? '') . ':'
                . ($token[4] ?? '') . "\x00";
        }

        if (isset($this->signatures[$method][$signature])) {
            throw new BadRouteException(sprintf(
                'Cannot register two routes matching "%s" for method "%s".',
                $pattern,
                $method,
            ));
        }

        $this->signatures[$method][$signature] = true;
        $this->insert($method, $tokens, $handler, $middleware, $pattern);
    }

    /**
     * Splits one parsed variant into path segment tokens.
     *
     * @param list<string|array{0: string, 1: string}> $variant
     * @return list<array{0: string, 1: string, 2?: string|null}>
     */
    private function tokenize(array $variant, string $pattern): array
    {
        $template = '';
        $placeholders = [];

        foreach ($variant as $part) {
            if (is_string($part)) {
                $template .= $part;
                continue;
            }

            $index = count($placeholders);
            $placeholders[$index] = $part;
            $template .= "\x00" . $index . "\x00";
        }

        $segments = explode('/', substr($template, 1));
        $lastIndex = count($segments) - 1;

        if ($lastIndex + 1 > self::MAX_DEPTH) {
            throw new BadRouteException(sprintf('Route "%s" has too many path segments.', $pattern));
        }

        $tokens = [];
        $seenNames = [];

        foreach ($segments as $index => $segment) {
            if (strpos($segment, "\x00") === false) {
                $tokens[] = ['s', $segment];
                continue;
            }

            if (preg_match('~^\x00(\d+)\x00$~', $segment, $match) !== 1) {
                throw new BadRouteException(sprintf(
                    'Placeholder in route "%s" must span a whole path segment, e.g. "/users/{id}". '
                    . 'Mixed segments such as "/user-{id}.html" are not supported by the router.',
                    $pattern,
                ));
            }

            [$name, $requirement] = $placeholders[(int) $match[1]];

            if (isset($seenNames[$name])) {
                throw new BadRouteException(sprintf(
                    'Cannot use placeholder "%s" more than once in route "%s".',
                    $name,
                    $pattern,
                ));
            }

            $seenNames[$name] = true;
            $constraint = null;

            if ($requirement !== RouteParser::DEFAULT_REGEX) {
                $constraint = RouteParser::compileConstraint($requirement);
                error_clear_last();

                if (@preg_match($constraint, '') === false) {
                    $reason = error_get_last()['message'] ?? preg_last_error_msg();
                    $reason = (string) preg_replace('~^preg_match\(\): ~', '', (string) $reason);

                    throw new BadRouteException(sprintf(
                        'Invalid parameter constraint "%s" in route "%s": %s. Escape the "~" delimiter if needed.',
                        $requirement,
                        $pattern,
                        $reason,
                    ));
                }
            }

            if (RouteParser::spansSlashes($requirement)) {
                if ($index !== $lastIndex) {
                    throw new BadRouteException(sprintf(
                        'Catch-all parameter "%s" must be the final segment of route "%s".',
                        $name,
                        $pattern,
                    ));
                }

                // Wildcard checkers: 0 = always, 1 = non-empty, 2 = generic PCRE.
                if ($requirement === '.*') {
                    $tokens[] = ['w', $name, null, 0, 0];
                } elseif ($requirement === '.+') {
                    $tokens[] = ['w', $name, null, 1, 0];
                } else {
                    $tokens[] = ['w', $name, $constraint, 2, 0];
                }

                continue;
            }

            // Param checkers: 0 = any non-empty, 1 = digits, 2 = N digits,
            // 3 = digits or empty, 4 = generic PCRE. Fast checkers avoid PCRE.
            $checker = 4;
            $expectedLength = 0;

            if ($requirement === RouteParser::DEFAULT_REGEX) {
                $checker = 0;
                $constraint = null;
            } elseif ($requirement === '\d+' || $requirement === '[0-9]+') {
                $checker = 1;
                $constraint = null;
            } elseif ($requirement === '\d*' || $requirement === '[0-9]*') {
                $checker = 3;
                $constraint = null;
            } elseif (preg_match('~^(?:\\\\d|\[0-9\])\{(\d+)\}$~', $requirement, $lengthMatch) === 1) {
                $checker = 2;
                $expectedLength = (int) $lengthMatch[1];
                $constraint = null;
            }

            $tokens[] = ['p', $name, $constraint, $checker, $expectedLength];
        }

        return $tokens;
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string|null}> $tokens
     * @param array<string|int, mixed> $middleware
     */
    private function insert(string $method, array $tokens, mixed $handler, array $middleware, string $pattern): void
    {
        if (!isset($this->trees[$method])) {
            $this->trees[$method] = self::newNode();
        }

        $node = &$this->trees[$method];

        foreach ($tokens as $token) {
            if ($token[0] === 's') {
                $key = $token[1];

                if (!isset($node['s'][$key])) {
                    $node['s'][$key] = self::newNode();
                }

                $node = &$node['s'][$key];
                continue;
            }

            if ($token[0] === 'p') {
                $name = $token[1];
                $constraint = $token[2] ?? null;
                $checker = $token[3] ?? 0;
                $expectedLength = $token[4] ?? 0;
                $reused = false;

                if ($node['p'] !== null) {
                    foreach ($node['p'] as $index => $entry) {
                        if ($entry[1] === $constraint
                            && $entry[3] === $checker
                            && $entry[4] === $expectedLength
                        ) {
                            $node = &$node['p'][$index][2];
                            $reused = true;
                            break;
                        }
                    }
                }

                if (!$reused) {
                    if ($node['p'] === null) {
                        $node['p'] = [];
                    }

                    $node['p'][] = [$name, $constraint, self::newNode(), $checker, $expectedLength];
                    $node = &$node['p'][count($node['p']) - 1][2];
                }

                continue;
            }

            // Catch-all: always the final token.
            if ($node['w'] === null) {
                $node['w'] = [];
            }

            $node['w'][] = [
                $token[1],
                $token[2] ?? null,
                $handler,
                $middleware,
                $token[3] ?? 0,
                $token[4] ?? 0,
            ];
            unset($node);

            return;
        }

        if ($node['h'] !== null) {
            throw new BadRouteException(sprintf(
                'Cannot register two routes matching "%s" for method "%s".',
                $pattern,
                $method,
            ));
        }

        $node['h'] = [$handler, $middleware];
        unset($node);
    }

    /**
     * @return array{s: array, p: null|array, w: null|array, h: null|array}
     */
    private static function newNode(): array
    {
        return ['s' => [], 'p' => null, 'w' => null, 'h' => null];
    }

    /**
     * @return array{static: array, trees: array, names: array<string, string>}
     */
    public function getData(): array
    {
        return [
            'static' => $this->staticRoutes,
            'trees' => $this->trees,
            'names' => $this->names,
        ];
    }
}
