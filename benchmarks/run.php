<?php

declare(strict_types=1);

/**
 * The single benchmark entry point.
 *
 * Runs, in order:
 *   1. PHP routers with regex constraints (each in its strongest cache mode)
 *   2. PHP radix/trie routers (parameter-only)
 *   3. Codegen compile cost + generated dispatcher
 *   4. Cross-language context: PHP, Node, Bun, Go, Rust, Java
 *
 * Dispatch only: no HTTP stack, no network, no handler invocation.
 *
 * Usage: composer bench   (or: php benchmarks/run.php)
 */

require __DIR__ . '/../vendor/autoload.php';

use Nyholm\Psr7\ServerRequest;
use Phroute\Phroute\Dispatcher as PhrouteDispatcher;
use Phroute\Phroute\RouteCollector as PhrouteCollector;
use Piko\Router as PikoRouter;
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
use Wilaak\Http\RadixRouter;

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
function benchNs(array $uris, callable $lookup, int $target = 2_000_000): float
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

    $rounds = (int) max(1, min(
        intdiv($target, $perRound),
        intdiv(1_000_000_000, $oneRound),
    ));

    $sink = 0;
    $start = hrtime(true);

    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($uris as $uri) {
            $sink += $lookup($uri) ? 1 : 0;
        }
    }

    return (hrtime(true) - $start) / ($rounds * $perRound);
}

/**
 * @param list<string> $uris
 */
function median3(array $uris, callable $lookup): float
{
    $samples = [benchNs($uris, $lookup), benchNs($uris, $lookup), benchNs($uris, $lookup)];
    sort($samples);

    return $samples[1];
}

/**
 * @param list<string> $staticUris
 * @param list<string> $dynamicUris
 * @param list<string> $threeUris
 */
function runPhpRouters(array $staticUris, array $dynamicUris, array $threeUris): void
{
    /** @var array<string, array{static: float, dynamic: float, three: float, miss: float}> $results */
    $results = [];

    $register = static function (string $name, callable $factory) use (
        &$results,
        $staticUris,
        $dynamicUris,
        $threeUris,
    ): void {
        try {
            $lookups = $factory();
        } catch (Throwable $exception) {
            echo "skipped {$name}: " . $exception::class . ': ' . $exception->getMessage() . "\n";

            return;
        }

        $results[$name] = [
            'static' => benchNs($staticUris, $lookups['static']),
            'dynamic' => benchNs($dynamicUris, $lookups['dynamic']),
            'three' => benchNs($threeUris, $lookups['three']),
            'miss' => benchNs(['/nope/x/y'], $lookups['miss']),
        ];
    };

    $register('ryu-router', static function (): array {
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

    $register('fast-route (cached)', static function (): array {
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

    $register('symfony (compiled)', static function (): array {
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

    $register('phroute', static function (): array {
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

    $register('sunrise', static function (): array {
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

        $lookup = static function (string $uri) use ($router): bool {
            try {
                $router->match(new ServerRequest('GET', $uri));

                return true;
            } catch (Throwable) {
                return false;
            }
        };

        return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
    });

    $fastRouteDynamic = $results['fast-route (cached)']['dynamic'] ?? null;

    printf("PHP %s — regex-capable routers, production mode, ns/op (lower is better)\n\n", PHP_VERSION);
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

    echo "\n(last column: dynamic speedup vs fast-route cached)\n";
}

/**
 * @param list<string> $staticUris
 * @param list<string> $dynamicUris
 * @param list<string> $threeUris
 */
function runRadixRouters(array $staticUris, array $dynamicUris, array $threeUris): void
{
    $results = [];

    $register = static function (string $name, callable $factory) use (
        &$results,
        $staticUris,
        $dynamicUris,
        $threeUris,
    ): void {
        try {
            $lookups = $factory();
        } catch (Throwable $exception) {
            echo "skipped {$name}: " . $exception::class . ': ' . $exception->getMessage() . "\n";

            return;
        }

        $results[$name] = [
            'static' => benchNs($staticUris, $lookups['static']),
            'dynamic' => benchNs($dynamicUris, $lookups['dynamic']),
            'three' => benchNs($threeUris, $lookups['three']),
            'miss' => benchNs(['/nope/x/y'], $lookups['miss']),
        ];
    };

    $register('wilaak/radix-router', static function (): array {
        $router = new RadixRouter();

        for ($i = 0; $i < 100; ++$i) {
            $router->add('GET', '/static/route' . $i, 'h');
            $router->add('GET', '/api/v1/resource' . $i . '/:id', 'h');
        }

        $router->add('GET', '/teams/:team/projects/:project/issues/:issue', 'h');

        $lookup = static fn (string $uri): bool => $router->lookup('GET', $uri)['code'] === 200;

        return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
    });

    $register('piko/router', static function (): array {
        $router = new PikoRouter();

        for ($i = 0; $i < 100; ++$i) {
            $router->addRoute('/static/route' . $i, 'h');
            $router->addRoute('/api/v1/resource' . $i . '/:id', 'h');
        }

        $router->addRoute('/teams/:team/projects/:project/issues/:issue', 'h');

        $lookup = static fn (string $uri): bool => $router->resolve($uri)->found;

        return ['static' => $lookup, 'dynamic' => $lookup, 'three' => $lookup, 'miss' => $lookup];
    });

    printf("\nPHP %s — radix/trie routers, in-memory mode, ns/op (lower is better)\n\n", PHP_VERSION);
    printf("%-26s %10s %10s %10s %10s\n", 'Implementation', 'static', 'dynamic', '3 params', 'miss');
    printf("%s\n", str_repeat('-', 70));

    foreach ($results as $name => $row) {
        printf(
            "%-26s %10.2f %10.2f %10.2f %10.2f\n",
            $name,
            $row['static'],
            $row['dynamic'],
            $row['three'],
            $row['miss'],
        );
    }

    echo "\nwilaak and piko use ':id' (no regex constraint); no compiled-file mode exists for either.\n";
}

function runCodegen(): void
{
    $staticUris = [];
    $dynamicUris = [];
    $threeUris = [];

    $router = new RyuRouter();

    for ($i = 0; $i < 100; ++$i) {
        $router->get('/static/route' . $i, 'static_' . $i);
        $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'dynamic_' . $i);
        $staticUris[] = '/static/route' . $i;
        $dynamicUris[] = '/api/v1/resource' . $i . '/100' . $i;
        $threeUris[] = '/teams/t' . $i . '/projects/p' . $i . '/issues/' . $i;
    }

    $router->get('/teams/{team}/projects/{project}/issues/{issue:\d+}', 'three');

    $compileStart = hrtime(true);

    $cacheFile = tempnam(sys_get_temp_dir(), 'ryu_compile_');
    $router->cacheTo($cacheFile);

    $compiledClass = require $cacheFile . '.dispatcher.php';
    $compileMs = (hrtime(true) - $compileStart) / 1e6;

    $source = (string) file_get_contents($cacheFile . '.dispatcher.php');

    /** @var object $compiled */
    $compiled = new $compiledClass();

    @unlink($cacheFile);
    @unlink($cacheFile . '.dispatcher.php');

    $lookup = static fn (string $uri): bool => $compiled->dispatch('GET', $uri)[0] === RyuDispatcher::FOUND;

    $scenarios = [
        'static' => $staticUris,
        'dynamic' => $dynamicUris,
        '3 params' => $threeUris,
        'miss' => ['/nope/x/y'],
    ];

    printf("\nPHP %s — compiled dispatcher (median of 3, ns/op)\n", PHP_VERSION);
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
        $row[$scenario] = median3($uris, $lookup);
    }

    printf(
        "%-14s %10.2f %10.2f %10.2f %10.2f\n",
        'compiled file',
        $row['static'],
        $row['dynamic'],
        $row['3 params'],
        $row['miss'],
    );
}

function runCrossLanguage(): void
{
    $here = __DIR__ . '/cross-language';
    $results = [];
    $skipped = [];

    if (!is_dir($here . '/node/node_modules')) {
        echo "\nInstalling node dependencies...\n";
        passthru('npm install --prefix ' . escapeshellarg($here . '/node') . ' --silent 2>&1');
    }

    $bun = (getenv('HOME') ?: '') . '/.bun/bin/bun';

    $runs = [
        'php' => PHP_BINARY . ' ' . escapeshellarg($here . '/php/bench.php'),
        'node/find-my-way' => 'node ' . escapeshellarg($here . '/node/run.mjs'),
        'node/hono' => 'node ' . escapeshellarg($here . '/node/hono.mjs'),
    ];

    if (is_executable($bun)) {
        $runs['bun/find-my-way'] = 'BENCH_LANG=bun ' . escapeshellarg($bun) . ' run ' . escapeshellarg($here . '/node/run.mjs');
        $runs['bun/hono'] = 'BENCH_LANG=bun ' . escapeshellarg($bun) . ' run ' . escapeshellarg($here . '/node/hono.mjs');
    } else {
        $skipped['bun'] = 'bun binary not found at ' . $bun;
    }

    if (is_dir($here . '/rust')) {
        $runs['rust/actix-router'] = 'cargo run --release --quiet --bin actix --manifest-path '
            . escapeshellarg($here . '/rust/Cargo.toml');
    }

    if (is_dir($here . '/go')) {
        $runs['go'] = 'cd ' . escapeshellarg($here . '/go')
            . ' && go mod tidy >/dev/null 2>&1; go run .';
    }

    if (is_dir($here . '/java')) {
        $runs['java'] = 'cd ' . escapeshellarg($here . '/java')
            . ' && mvn -q dependency:build-classpath -Dmdep.outputFile=target/cp.txt'
            . ' && mkdir -p target/classes'
            . ' && javac -d target/classes -cp "$(cat target/cp.txt)" Bench.java'
            . ' && java -cp "target/classes:$(cat target/cp.txt)" Bench';
    }

    echo "\n";

    foreach ($runs as $name => $command) {
        echo "▶ {$name}\n";

        $output = [];
        $code = 0;
        exec($command . ' 2>&1', $output, $code);

        if ($code !== 0) {
            $skipped[$name] = 'exit code ' . $code . ': ' . implode(' | ', array_slice($output, 0, 3));

            continue;
        }

        $before = count($results);

        foreach ($output as $line) {
            $decoded = json_decode($line, true);

            if (is_array($decoded) && isset($decoded['scenario'], $decoded['impl'], $decoded['ns_per_op'])) {
                $results[] = $decoded;
            }
        }

        if (count($results) === $before) {
            $skipped[$name] = 'no JSON rows parsed: ' . implode(' | ', array_slice($output, 0, 3));
        }
    }

    if ($skipped !== []) {
        echo "\nSkipped implementations:\n";

        foreach ($skipped as $name => $reason) {
            echo "  - {$name}: {$reason}\n";
        }
    }

    if ($results === []) {
        echo "\nNo cross-language results collected.\n";

        return;
    }

    $scenarioOrder = ['static_hit', 'dynamic_hit', 'miss'];

    usort($results, static function (array $a, array $b) use ($scenarioOrder): int {
        $orderA = array_search($a['scenario'], $scenarioOrder, true);
        $orderB = array_search($b['scenario'], $scenarioOrder, true);
        $orderA = $orderA === false ? PHP_INT_MAX : $orderA;
        $orderB = $orderB === false ? PHP_INT_MAX : $orderB;

        return [$orderA, $a['ns_per_op']] <=> [$orderB, $b['ns_per_op']];
    });

    echo "\n| Scenario | Implementation | Language | ns/op | ops/sec |\n";
    echo "|---|---|---|---:|---:|\n";

    foreach ($results as $row) {
        printf(
            "| %s | %s | %s | %.2f | %s |\n",
            $row['scenario'],
            $row['impl'],
            $row['lang'],
            (float) $row['ns_per_op'],
            number_format((int) $row['ops_per_sec']),
        );
    }

    file_put_contents($here . '/results.json', json_encode($results, JSON_PRETTY_PRINT) . "\n");
}

runPhpRouters($staticUris, $dynamicUris, $threeUris);
runRadixRouters($staticUris, $dynamicUris, $threeUris);
runCodegen();
runCrossLanguage();
