<?php

declare(strict_types=1);

/**
 * Cross-language dispatch benchmark — PHP side.
 *
 * Each router runs in its strongest production mode:
 *   - ryu-router: the generated class loaded from the compiled cache
 *   - FastRoute: cachedDispatcher() with a file cache
 *   - Symfony: CompiledUrlMatcher (the dumper's compiled routes)
 *   - Phroute: startup-built dispatcher (it has no file-cache mode)
 *
 * Sunrise is excluded from this table because its public API requires building
 * a PSR-7 request per lookup, which would measure allocation rather than
 * routing; see benchmarks/php-routers.php for its PSR-7 numbers.
 *
 * Emits one JSON object per line:
 *   {"impl":"...","lang":"php","scenario":"...","ns_per_op":...}
 */

$autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Ryu\\Route\\';
        $base = dirname(__DIR__, 3) . '/src/';

        if (str_starts_with($class, $prefix)) {
            $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use Phroute\Phroute\Dispatcher as PhrouteDispatcher;
use Phroute\Phroute\RouteCollector as PhrouteCollector;
use Ryu\Route\Router;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;

/**
 * @param list<string> $uris
 */
function bench(string $impl, string $language, string $scenario, array $uris, callable $lookup): void
{
    $perRound = count($uris);

    for ($round = 0; $round < 2; ++$round) {
        foreach ($uris as $uri) {
            $lookup($uri);
        }
    }

    $rounds = max(1, intdiv(2_000_000, $perRound));
    $sink = 0;

    $start = hrtime(true);

    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($uris as $uri) {
            $result = $lookup($uri);
            $sink += $result === null ? 0 : 1;
        }
    }

    $elapsed = hrtime(true) - $start;
    $ops = $rounds * $perRound;
    $ns = $elapsed / $ops;

    printf(
        "{\"impl\":\"%s\",\"lang\":\"%s\",\"scenario\":\"%s\",\"ns_per_op\":%.3f,\"ops_per_sec\":%d,\"sink\":%d}\n",
        $impl,
        $language,
        $scenario,
        $ns,
        (int) round(1e9 / $ns),
        $sink,
    );
}

$router = new Router();

for ($i = 0; $i < 100; ++$i) {
    $router->get('/static/route' . $i, 'static_' . $i);
}

for ($i = 0; $i < 100; ++$i) {
    $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_' . $i);
}

$router->get('/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three');

$staticUris = [];
$dynamicUris = [];

for ($i = 0; $i < 100; ++$i) {
    $staticUris[] = '/static/route' . $i;
    $dynamicUris[] = '/api/v1/resource' . $i . '/' . (100000 + $i);
}

// ------------------------------------------------------------------ ryu-router: compiled cache (generated class)
$cacheFile = sys_get_temp_dir() . '/ryu_cross_cache_' . bin2hex(random_bytes(6)) . '.php';
$router->cacheTo($cacheFile);

$class = require $cacheFile . '.dispatcher.php';
$dispatcher = new $class();

@unlink($cacheFile);
@unlink($cacheFile . '.dispatcher.php');

bench('ryu-router', 'php', 'static_hit', $staticUris, static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));
bench('ryu-router', 'php', 'dynamic_hit', $dynamicUris, static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));
bench('ryu-router', 'php', 'miss', ['/nope/x/y'], static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));

// ------------------------------------------------------------------ FastRoute: file cache
if (class_exists(\FastRoute\RouteCollector::class)) {
    $fastCache = sys_get_temp_dir() . '/fast_route_cross_' . bin2hex(random_bytes(6)) . '.php';

    $fastRoute = \FastRoute\cachedDispatcher(
        static function (\FastRoute\RouteCollector $collector): void {
            for ($i = 0; $i < 100; ++$i) {
                $collector->addRoute('GET', '/static/route' . $i, 'static_' . $i);
            }

            for ($i = 0; $i < 100; ++$i) {
                $collector->addRoute('GET', '/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_' . $i);
            }

            $collector->addRoute('GET', '/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three');
        },
        ['cacheFile' => $fastCache],
    );

    @unlink($fastCache);

    bench('fast-route (cached)', 'php', 'static_hit', $staticUris, static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
    bench('fast-route (cached)', 'php', 'dynamic_hit', $dynamicUris, static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
    bench('fast-route (cached)', 'php', 'miss', ['/nope/x/y'], static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
}

// ------------------------------------------------------------------ Symfony: compiled matcher
if (class_exists(CompiledUrlMatcher::class)) {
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

    $compiledRoutes = (new CompiledUrlMatcherDumper($collection))->getCompiledRoutes();
    $matcher = new CompiledUrlMatcher($compiledRoutes, new RequestContext('/'));

    $symfony = static function (string $uri) use ($matcher): bool {
        try {
            $matcher->match($uri);

            return true;
        } catch (Throwable) {
            return false;
        }
    };

    bench('symfony (compiled)', 'php', 'static_hit', $staticUris, $symfony);
    bench('symfony (compiled)', 'php', 'dynamic_hit', $dynamicUris, $symfony);
    bench('symfony (compiled)', 'php', 'miss', ['/nope/x/y'], $symfony);
}

// ------------------------------------------------------------------ Phroute: no file-cache mode
if (class_exists(PhrouteCollector::class)) {
    $collector = new PhrouteCollector();

    for ($i = 0; $i < 100; ++$i) {
        $collector->get('/static/route' . $i, static fn () => true);
        $collector->get('/api/v1/resource' . $i . '/{id:\d+}', static fn ($id = null) => true);
    }

    $collector->get(
        '/teams/{team}/projects/{project}/issues/{issue:\d+}',
        static fn ($team = null, $project = null, $issue = null) => true,
    );

    $phroute = new PhrouteDispatcher($collector->getData());

    $lookup = static function (string $uri) use ($phroute): bool {
        try {
            $phroute->dispatch('GET', $uri);

            return true;
        } catch (Throwable) {
            return false;
        }
    };

    bench('phroute', 'php', 'static_hit', $staticUris, $lookup);
    bench('phroute', 'php', 'dynamic_hit', $dynamicUris, $lookup);
    bench('phroute', 'php', 'miss', ['/nope/x/y'], $lookup);
}
