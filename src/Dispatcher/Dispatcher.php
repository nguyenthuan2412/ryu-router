<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Dispatcher;

use Ryra\Core\Route\Cache;
use Ryra\Core\Route\CodeGenerator;
use Ryra\Core\Route\Exception\CacheException;

/**
 * Facade over the compiled dispatcher.
 *
 * There is no runtime matcher: the route tables are generated into a PHP file
 * and loaded with a single require(). Handlers and middleware must be
 * exportable; closures are rejected with
 * {@see \Ryra\Core\Route\Exception\CacheException}.
 *
 * Result contract (identical to FastRoute):
 *
 *   FOUND:              [self::FOUND, $handler, $vars, $middleware]
 *   NOT_FOUND:          [self::NOT_FOUND]
 *   METHOD_NOT_ALLOWED: [self::METHOD_NOT_ALLOWED, $allowedMethods]
 *
 * Canonical upper-case HTTP methods and URIs starting with "/" are expected;
 * Router normalizes both before dispatching.
 */
final class Dispatcher
{
    public const FOUND = 0;

    public const NOT_FOUND = 1;

    public const METHOD_NOT_ALLOWED = 2;

    /** @var object Generated dispatcher instance. */
    private object $compiled;

    /**
     * @param array<string, array<string, array{0: mixed, 1: array}>> $staticRoutes
     * @param array<string, array{s: array, p: null|array, w: null|array, h: null|array}> $trees
     */
    public function __construct(array $staticRoutes, array $trees, array $names = [])
    {
        $data = [
            'static' => $staticRoutes,
            'trees' => $trees,
            'names' => $names,
        ];

        Cache::assertExportable($data, 'route data');

        try {
            $hash = hash('sha256', serialize($data));
        } catch (\Throwable $exception) {
            throw new CacheException(
                'Route handlers and middleware must be exportable (strings or arrays of strings).',
                0,
                $exception,
            );
        }

        $file = sys_get_temp_dir() . '/ryra_route_' . substr($hash, 0, 16) . '.php';

        if (!is_file($file)) {
            (new CodeGenerator($data))->write($file);
        }

        /** @var class-string $class */
        $class = require $file;

        $this->compiled = new $class();
    }

    /**
     * @return array{0: int, 1?: mixed, 2?: array<string, string>, 3?: array}
     */
    public function dispatch(string $httpMethod, string $uri): array
    {
        return $this->compiled->dispatch($httpMethod, $uri);
    }
}
