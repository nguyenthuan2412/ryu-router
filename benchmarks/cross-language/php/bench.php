<?php

declare(strict_types=1);

/**
 * Cross-language dispatch benchmark — PHP side.
 *
 * Every included router supports regex constraints in paths; the dynamic
 * scenario always uses one ({id:\d+}).
 *
 * Emits one JSON object per line:
 *   {"impl":"...","lang":"php","scenario":"...","ns_per_op":...}
 */

$autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Ryra\\Core\\Route\\';
        $base = dirname(__DIR__, 3) . '/src/';

        if (str_starts_with($class, $prefix)) {
            $file = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use Ryra\Core\Route\CodeGenerator;
use Ryra\Core\Route\Router;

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

$data = $router->getData();

$codeFile = tempnam(sys_get_temp_dir(), 'ryra_cross_');
$compiledClass = (new CodeGenerator($data))->write($codeFile);
require $codeFile;
@unlink($codeFile);

$dispatcher = new $compiledClass();

$staticUris = [];
$dynamicUris = [];

for ($i = 0; $i < 100; ++$i) {
    $staticUris[] = '/static/route' . $i;
    $dynamicUris[] = '/api/v1/resource' . $i . '/' . (100000 + $i);
}

bench('ryra-router', 'php', 'static_hit', $staticUris, static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));
bench('ryra-router', 'php', 'dynamic_hit', $dynamicUris, static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));
bench('ryra-router', 'php', 'miss', ['/nope/x/y'], static fn (string $uri): array => $dispatcher->dispatch('GET', $uri));

if (class_exists(\FastRoute\RouteCollector::class)) {
    $fastRoute = \FastRoute\simpleDispatcher(static function (\FastRoute\RouteCollector $collector): void {
        for ($i = 0; $i < 100; ++$i) {
            $collector->addRoute('GET', '/static/route' . $i, 'static_' . $i);
        }

        for ($i = 0; $i < 100; ++$i) {
            $collector->addRoute('GET', '/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_' . $i);
        }

        $collector->addRoute('GET', '/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three');
    });

    bench('fast-route', 'php', 'static_hit', $staticUris, static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
    bench('fast-route', 'php', 'dynamic_hit', $dynamicUris, static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
    bench('fast-route', 'php', 'miss', ['/nope/x/y'], static fn (string $uri): array => $fastRoute->dispatch('GET', $uri));
}
