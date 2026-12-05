<?php

declare(strict_types=1);

/**
 * ryra-router micro-benchmark: dispatch only, no HTTP stack, no I/O.
 *
 * Usage:
 *   php benchmarks/benchmark.php [iterations=300000]
 *
 * Compares:
 *   - ryra-router (compiled dispatcher file)
 *   - ryra-router (tables loaded from a compiled PHP file)
 *   - FastRoute (nikic/fast-route), when installed via composer
 */

$autoload = __DIR__ . '/../vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Ryra\\Core\\Route\\';

        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use Ryra\Core\Route\Router;

$iterations = isset($argv[1]) ? max(1000, (int) $argv[1]) : 300000;

/**
 * @return array{0: float, 1: int}
 */
function measure(string $scenario, string $implementation, int $iterations, array $uris, callable $lookup): array
{
    $count = count($uris);

    // Warm up.
    for ($i = 0; $i < min(5000, $iterations); ++$i) {
        $lookup($uris[$i % $count]);
    }

    $start = hrtime(true);

    for ($i = 0; $i < $iterations; ++$i) {
        $lookup($uris[$i % $count]);
    }

    $elapsed = hrtime(true) - $start;
    $ns = $elapsed / $iterations;

    return [$ns, $ns > 0 ? (int) round(1e9 / $ns) : PHP_INT_MAX];
}

$staticUris = [];
$dynamicUris = [];
$threeParamUris = [];

$router = new Router();

for ($i = 0; $i < 100; ++$i) {
    $router->get('/static/route' . $i, 'static_handler_' . $i);
    $staticUris[] = '/static/route' . $i;
}

for ($i = 0; $i < 100; ++$i) {
    $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_handler_' . $i);
    $dynamicUris[] = '/api/v1/resource' . $i . '/' . (100000 + $i);
}

$router->get('/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three_handler');

for ($i = 0; $i < 100; ++$i) {
    $threeParamUris[] = '/teams/' . $i . '/projects/p' . $i . '/issues/' . $i;
}


$cacheFile = tempnam(sys_get_temp_dir(), 'ryra_route_bench_');
$router->cacheTo($cacheFile);

$compiledClass = require $cacheFile . '.dispatcher.php';
$cachedDispatcher = new $compiledClass();

$implementations = [
    'ryra-router (compiled file)' => static fn (string $method, string $uri): array => $cachedDispatcher->dispatch($method, $uri),
];

if (class_exists(\FastRoute\RouteCollector::class)) {
    $fastRoute = \FastRoute\simpleDispatcher(static function (\FastRoute\RouteCollector $collector) use ($threeParamUris): void {
        for ($i = 0; $i < 100; ++$i) {
            $collector->addRoute('GET', '/static/route' . $i, 'static_handler_' . $i);
        }

        for ($i = 0; $i < 100; ++$i) {
            $collector->addRoute('GET', '/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_handler_' . $i);
        }

        $collector->addRoute('GET', '/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three_handler');
    });

    $implementations['fast-route'] = static fn (string $method, string $uri): array => $fastRoute->dispatch($method, $uri);
}

$scenarios = [
    'static hit' => ['GET', $staticUris],
    'dynamic hit (1 param)' => ['GET', $dynamicUris],
    'dynamic hit (3 params)' => ['GET', $threeParamUris],
    'miss (404)' => ['GET', ['/nope/x/y']],
    'miss (405)' => ['POST', $staticUris],
];

printf(
    "ryra-router benchmark — %d iterations, PHP %s, PCRE %s\n",
    $iterations,
    PHP_VERSION,
    PCRE_VERSION,
);

printf("%-24s %-20s %12s %14s\n", 'Scenario', 'Implementation', 'ns/op', 'ops/sec');
printf("%s\n", str_repeat('-', 74));

$results = [];

foreach ($scenarios as $scenario => [$method, $uris]) {
    foreach ($implementations as $name => $dispatch) {
        [$ns, $ops] = measure($scenario, $name, $iterations, $uris, static fn (string $uri): array => $dispatch($method, $uri));

        $results[$scenario][$name] = $ns;

        printf("%-24s %-20s %12.2f %14s\n", $scenario, $name, $ns, number_format($ops));
    }

    echo "\n";
}

if (isset($results['dynamic hit (1 param)']['fast-route'], $results['dynamic hit (1 param)']['ryra (memory)'])) {
    $speedup = $results['dynamic hit (1 param)']['fast-route'] / $results['dynamic hit (1 param)']['ryra (memory)'];
    printf("Dynamic dispatch speedup vs FastRoute: %.2fx\n", $speedup);
}

if (isset($results['static hit']['fast-route'], $results['static hit']['ryra (memory)'])) {
    $speedup = $results['static hit']['fast-route'] / $results['static hit']['ryra (memory)'];
    printf("Static dispatch speedup vs FastRoute:  %.2fx\n", $speedup);
}

@unlink($cacheFile);
@unlink($cacheFile . '.dispatcher.php');
