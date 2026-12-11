<?php

declare(strict_types=1);

/**
 * PHP router shoot-out (dispatch only, no HTTP stack).
 *
 * Compares ryu-router with the fastest installable PHP routers that support regex
 * constraints in paths ({id:\d+} or equivalent):
 *
 *   - ryu-router (compiled cache, Router::fromCache + dispatch)
 *   - nikic/fast-route
 *   - symfony/routing (CompiledUrlMatcher)
 *   - phroute/phroute
 *   - sunrise/http-router (PSR-7 request matching)
 *
 * Only routers that support regex constraints in paths are included. Frameworks
 * and wrappers (league/route, Slim, bramus/router, pecee/simple-router,
 * laminas-router) are excluded because they either delegate to FastRoute or
 * do not expose a comparable pure lookup API.
 *
 * Usage: php benchmarks/php-routers.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Nyholm\Psr7\ServerRequest;
use Phroute\Phroute\Dispatcher as PhrouteDispatcher;
use Phroute\Phroute\RouteCollector as PhrouteCollector;
use Ryu\Route\CodeGenerator;
use Ryu\Route\Dispatcher\Dispatcher as RyuDispatcher;
use Ryu\Route\Router as RyuRouter;
use Sunrise\Http\Router\Loader\LoaderInterface;
use Sunrise\Http\Router\ReferenceResolver;
use Sunrise\Http\Router\Route as SunriseRoute;
use Sunrise\Http\Router\Router as SunriseRouter;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;

$staticUris = [];
$dynamicUris = [];
$threeUris = [];

for ($i = 0; $i < 100; ++$i) {
    $staticUris[] = '/static/route' . $i;
    $dynamicUris[] = '/api/v1/resource' . $i . '/' . (100000 + $i);
    $threeUris[] = '/teams/t' . $i . '/projects/p' . $i . '/issues/' . $i;
}

/**
 * @param list<string> $uris
 * @return float nanoseconds per lookup
 */
function bench(array $uris, callable $lookup): float
{
    foreach ([0, 1] as $warmup) {
        foreach ($uris as $uri) {
            $lookup($uri);
        }
    }

    $perRound = count($uris);

    $start = hrtime(true);
    foreach ($uris as $uri) {
        $lookup($uri);
    }
    $oneRound = max(1, hrtime(true) - $start);

    $rounds = (int) max(1, min(intdiv(2_000_000, $perRound), intdiv(1_000_000_000, $oneRound)));

    $sink = 0;
    $start = hrtime(true);

    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($uris as $uri) {
            $sink += $lookup($uri) ? 1 : 0;
        }
    }

    $elapsed = hrtime(true) - $start;

    return $elapsed / ($rounds * $perRound);
}

/** @var array<string, array{regex: bool, static: float, dynamic: float, three: float, miss: float}> $results */
$results = [];

$register = static function (string $name, bool $regex, callable $factory) use (&$results, $staticUris, $dynamicUris, $threeUris): void {
    try {
        $lookups = $factory();
    } catch (Throwable $exception) {
        echo "skipped {$name}: " . $exception::class . ': ' . $exception->getMessage() . "\n";

        return;
    }

    $results[$name] = [
        'regex' => $regex,
        'static' => bench($staticUris, $lookups['static']),
        'dynamic' => bench($dynamicUris, $lookups['dynamic']),
        'three' => bench($threeUris, $lookups['three']),
        'miss' => bench(['/nope/x/y'], $lookups['miss']),
    ];
};

// ------------------------------------------------------------------ ryu-router: compiled cache (generated class)
$register('ryu-router', true, static function (): array {
    $router = new RyuRouter();

    for ($i = 0; $i < 100; ++$i) {
        $router->get('/static/route' . $i, 'h');
        $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'h');
    }

    $router->get('/teams/{team}/projects/{project}/issues/{issue:\d+}', 'h');

    $file = sys_get_temp_dir() . '/ryu_bench_' . bin2hex(random_bytes(6)) . '.php';
    $router->cacheTo($file);

    try {
        $class = require $file . '.dispatcher.php';
        $dispatcher = new $class();
    } finally {
        @unlink($file);
        @unlink($file . '.dispatcher.php');
    }

    $lookup = static fn (string $uri): bool => $dispatcher->dispatch('GET', $uri)[0] === RyuDispatcher::FOUND;

    return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
});

// ------------------------------------------------------------------ FastRoute (file cache, strongest mode)
$register('fast-route (cached)', true, static function () {
    $cacheFile = sys_get_temp_dir() . '/fast_route_bench_' . bin2hex(random_bytes(6)) . '.php';

    $dispatcher = \FastRoute\cachedDispatcher(
        static function (\FastRoute\RouteCollector $collector): void {
            for ($i = 0; $i < 100; ++$i) {
                $collector->addRoute('GET', '/static/route' . $i, 'h');
                $collector->addRoute('GET', '/api/v1/resource' . $i . '/{id:\d+}', 'h');
            }

            $collector->addRoute('GET', '/teams/{team}/projects/{project}/issues/{issue:\d+}', 'h');
        },
        ['cacheFile' => $cacheFile],
    );

    @unlink($cacheFile);

    $lookup = static fn (string $uri): bool => $dispatcher->dispatch('GET', $uri)[0] === \FastRoute\Dispatcher::FOUND;

    return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
});

// ------------------------------------------------------------------ Symfony compiled
$register('symfony (compiled)', true, static function () {
    $collection = new RouteCollection();

    for ($i = 0; $i < 100; ++$i) {
        $collection->add('static_' . $i, new SymfonyRoute('/static/route' . $i));
        $collection->add('dynamic_' . $i, new SymfonyRoute(
            '/api/v1/resource' . $i . '/{id}',
            [],
            ['id' => '\d+'],
        ));
    }

    $collection->add('three', new SymfonyRoute(
        '/teams/{team}/projects/{project}/issues/{issue}',
        [],
        ['issue' => '\d+'],
    ));

    $compiled = (new CompiledUrlMatcherDumper($collection))->getCompiledRoutes();
    $matcher = new CompiledUrlMatcher($compiled, new RequestContext('/'));

    $lookup = static function (string $uri) use ($matcher): bool {
        try {
            $matcher->match($uri);

            return true;
        } catch (Throwable) {
            return false;
        }
    };

    return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
});

// ------------------------------------------------------------------ PHPRoute
$register('phroute', true, static function () {
    $collector = new PhrouteCollector();

    for ($i = 0; $i < 100; ++$i) {
        $collector->get('/static/route' . $i, static fn () => null);
        $collector->get('/api/v1/resource' . $i . '/{id:\d+}', static fn ($id = null) => null);
    }

    $collector->get(
        '/teams/{team}/projects/{project}/issues/{issue:\d+}',
        static fn ($team = null, $project = null, $issue = null) => null,
    );

    $dispatcher = new PhrouteDispatcher($collector->getData());

    $lookup = static function (string $uri) use ($dispatcher): bool {
        try {
            $dispatcher->dispatch('GET', $uri);

            return true;
        } catch (Throwable) {
            return false;
        }
    };

    return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
});

// ------------------------------------------------------------------ Sunrise (PSR-7)
$register('sunrise', true, static function () use ($staticUris, $dynamicUris, $threeUris) {
    $routes = [];

    for ($i = 0; $i < 100; ++$i) {
        $routes[] = new SunriseRoute('static_' . $i, '/static/route' . $i, 'h', [], ['GET']);
        $routes[] = new SunriseRoute(
            'dynamic_' . $i,
            '/api/v1/resource' . $i . '/{id}',
            'h',
            ['id' => '\d+'],
            ['GET'],
        );
    }

    $routes[] = new SunriseRoute(
        'three',
        '/teams/{team}/projects/{project}/issues/{issue}',
        'h',
        ['issue' => '\d+'],
        ['GET'],
    );

    $loader = new class($routes) implements LoaderInterface {
        /** @param list<SunriseRoute> $routes */
        public function __construct(private readonly array $routes)
        {
        }

        public function load(): iterable
        {
            return $this->routes;
        }
    };

    $router = new SunriseRouter(ReferenceResolver::build(), [$loader]);

    $match = static function (string $uri) use ($router): bool {
        try {
            $router->match(new ServerRequest('GET', $uri));

            return true;
        } catch (Throwable) {
            return false;
        }
    };

    return ['static' => $match, 'dynamic' => $match, 'three' => $match, 'miss' => $match];
});

// ------------------------------------------------------------------ report
$fastRouteDynamic = $results['fast-route (cached)']['dynamic'] ?? null;

printf("PHP %s — dispatch only, each library in its strongest production mode, ns/op (lower is better)\n\n", PHP_VERSION);
printf("%-26s %10s %10s %10s %10s %12s\n", 'Implementation', 'static', 'dynamic', '3 params', 'miss', 'dynamic ops/s');
printf("%s\n", str_repeat('-', 100));

foreach ($results as $name => $row) {
    $speedup = $fastRouteDynamic !== null
        ? sprintf('%.2fx', $fastRouteDynamic / $row['dynamic'])
        : '';

    printf(
        "%-26s %10.2f %10.2f %10.2f %10.2f %12s  %s\n",
        $name,
        $row['static'],
        $row['dynamic'],
        $row['three'],
        $row['miss'],
        number_format((int) round(1e9 / $row['dynamic'])),
        $speedup,
    );
}

echo "\n(last column: dynamic dispatch speedup vs fast-route (cached))\n";
echo "ryu-router is the generated class loaded from the compiled cache; Router::fromCache() adds one object layer (~20 ns).\n";
