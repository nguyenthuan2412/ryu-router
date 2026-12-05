<?php

declare(strict_types=1);

/**
 * Compilation benchmark: how long it takes to generate the dispatcher file and
 * how fast the compiled file dispatches afterwards.
 *
 * There is only one dispatch mechanism: routes are compiled to a PHP file and
 * loaded with require(). This script reports compile+write time and per-op
 * dispatch cost from that file.
 *
 * Usage:
 *   php benchmarks/codegen-benchmark.php
 *   php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=128M benchmarks/codegen-benchmark.php
 */

require __DIR__ . '/../vendor/autoload.php';

use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Router;

$staticUris = [];
$dynamicUris = [];
$threeUris = [];

$router = new Router();

for ($i = 0; $i < 100; ++$i) {
    $router->get('/static/route' . $i, 'static_' . $i);
    $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_' . $i);
    $staticUris[] = '/static/route' . $i;
    $dynamicUris[] = '/api/v1/resource' . $i . '/100' . $i;
    $threeUris[] = '/teams/t' . $i . '/projects/p' . $i . '/issues/' . $i;
}

$router->get('/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three');

$compileStart = hrtime(true);

$cacheFile = tempnam(sys_get_temp_dir(), 'ryra_compile_');
$router->cacheTo($cacheFile);

$compiledClass = require $cacheFile . '.dispatcher.php';

$compileMs = (hrtime(true) - $compileStart) / 1e6;

$source = (string) file_get_contents($cacheFile . '.dispatcher.php');

/** @var object $compiled */
$compiled = new $compiledClass();

@unlink($cacheFile);
@unlink($cacheFile . '.dispatcher.php');

// Parity check before timing.
$data = $router->getData();
$memory = new Dispatcher($data['static'], $data['trees'], $data['names']);

$parity = [
    ['GET', '/static/route42'],
    ['GET', '/api/v1/resource42/10042'],
    ['GET', '/teams/t1/projects/p1/issues/7'],
    ['GET', '/nope/x/y'],
    ['POST', '/static/route42'],
];

foreach ($parity as [$method, $uri]) {
    if (json_encode($memory->dispatch($method, $uri)) !== json_encode($compiled->dispatch($method, $uri))) {
        fwrite(STDERR, "Parity failure for {$method} {$uri}\n");
        exit(1);
    }
}

/**
 * @param list<string> $uris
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

    $rounds = (int) max(1, min(intdiv(2_000_000, $perRound), intdiv(800_000_000, $oneRound)));

    $sink = 0;
    $start = hrtime(true);

    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($uris as $uri) {
            $sink += $lookup($uri)[0] === Dispatcher::FOUND ? 1 : 0;
        }
    }

    $elapsed = hrtime(true) - $start;

    return $elapsed / ($rounds * $perRound);
}

/**
 * @param list<string> $uris
 */
function medianOfThree(array $uris, callable $lookup): float
{
    $samples = [bench($uris, $lookup), bench($uris, $lookup), bench($uris, $lookup)];
    sort($samples);

    return $samples[1];
}

$lookup = static fn (string $uri): array => $compiled->dispatch('GET', $uri);

$scenarios = [
    'static' => $staticUris,
    'dynamic' => $dynamicUris,
    '3 params' => $threeUris,
    'miss' => ['/nope/x/y'],
];

printf("PHP %s — compiled dispatcher (median of 3, ns/op)\n", PHP_VERSION);
printf(
    "Generated: %d lines, %.1f KB, compile+write %.2f ms\n\n",
    substr_count($source, "\n"),
    strlen($source) / 1024,
    $compileMs,
);

printf("%-14s %10s %10s %10s %10s\n", 'Scenarios', 'static', 'dynamic', '3 params', 'miss');
printf("%s\n", str_repeat('-', 58));

$row = [];

foreach ($scenarios as $scenario => $uris) {
    $row[$scenario] = medianOfThree($uris, $lookup);
}

printf(
    "%-14s %10.2f %10.2f %10.2f %10.2f\n",
    'compiled file',
    $row['static'],
    $row['dynamic'],
    $row['3 params'],
    $row['miss'],
);
