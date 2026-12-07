# ryu-router

[English](README.md) | [Tiếng Việt](README.vi.md)

[![CI](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml)

**The fastest PHP HTTP router in dispatch microbenchmarks.** Routes are compiled to native PHP code (`switch`/`if`, no runtime matcher), handlers are resolved after dispatch, and the public API is FastRoute-compatible.

- Zero runtime dependencies, PHP >= 8.1.
- One dispatch mechanism: compile routes to a PHP file and `require()` it.
- Static routes: hash lookup with precomputed result arrays.
- Dynamic routes: literal-prefix/segment matchers generated as native PHP, including backtracking, optional segments and catch-alls.
- Regex constraints only run when you declare them (`{id:\d+}`); common constraints compile to `ctype_digit()` / `strlen()` checks.
- FastRoute-compatible result contract: `[status, handler, vars, middleware]`.
- 7.8–8.5× faster than FastRoute on the bundled dispatch benchmark (PHP 8.3, OPcache CLI).

## Requirements

- PHP >= 8.1
- No extensions beyond PHP defaults (`ctype` is standard)

## Installation

The package is not on Packagist yet. Install it from GitHub:

```bash
composer config repositories.ryu-router vcs https://github.com/nguyenthuan2412/ryu-router
composer require ryu/route:dev-main
```

When published to Packagist:

```bash
composer require ryu/route
```

## Quick start

```php
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Router;

$router = new Router();

$router->get('/', 'home');
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$result = $router->dispatch('GET', '/users/42');

[$status, $handler, $vars, $middleware] = $result;

if ($status === Dispatcher::FOUND) {
    // $handler is your exportable handler id (string or array)
    // $vars    = ['id' => '42']
    // resolve/invoke $handler yourself, or use run()
}
```

Status constants (identical values to FastRoute):

| Constant | Value | Result shape |
|---|---:|---|
| `Dispatcher::FOUND` | 0 | `[FOUND, handler, vars, middleware]` |
| `Dispatcher::NOT_FOUND` | 1 | `[NOT_FOUND]` |
| `Dispatcher::METHOD_NOT_ALLOWED` | 2 | `[METHOD_NOT_ALLOWED, allowedMethods]` |

## Run a request (handler + middleware)

Handlers are compiled into the dispatcher file, so they must be **exportable**: strings or arrays of strings. Closures are rejected at compile time.

```php
$router->setHandlerResolver(static fn (string $id): mixed => match ($id) {
    'ping' => static fn (array $vars): string => 'pong',
    default => $id,
});

$router->get('/ping', 'ping');

echo $router->run('GET', '/ping'); // "pong"
```

The resolver runs **after** dispatch, so it can return closures, container-resolved objects, etc. Middleware ids are resolved the same way.

```php
$router->middleware('auth'); // global middleware id

$router->group('/api', function (Router $api): void {
    $api->get('/users/{id:\d+}', 'show_user');
}, ['rate_limit']); // group middleware

$router->onNotFound(static fn (string $method, string $uri) => response(404, $uri));
$router->onMethodNotAllowed(
    static fn (string $method, string $uri, array $allowed) => response(405, $allowed),
);
```

Middleware signature: `fn (array $vars, callable $next): mixed`.
Execution order: global → group (outer to inner) → handler.

## Route syntax

| Pattern | Meaning |
|---|---|
| `/users` | static route, hash lookup |
| `/users/{id}` | one segment, default `[^/]+` |
| `/users/{id:\d+}` | one segment matching a regex constraint |
| `/posts/{year:\d{4}}/{slug}` | balanced braces inside constraints are supported |
| `/archive[/{year:\d{4}}[/{month:\d{2}}]]` | optional trailing segments |
| `/files/{path:.+}` | catch-all, must be the final segment |
| `/files/{*path}` | shorthand for `{path:.+}` |

Constraints that may match `/` (`.+`, `.*`, `[\s\S]+`, …) automatically become catch-alls.

Compile-time validation:

- placeholders must span a whole path segment — `/user-{id}.html` throws `BadRouteException`;
- catch-alls must be final;
- the same placeholder cannot appear twice in one pattern;
- duplicate method + pattern registrations throw;
- the same parameter shape with a different name at one position throws (`/d/{id}` vs `/d/{name}`), while different constraints at one position are allowed.

## Named routes and URL generation

```php
$router->get('/users/{id:\d+}', 'show_user')->name('user');
$router->get('/archive[/{year:\d{4}}]', 'archive')->name('archive');

$router->url('user', ['id' => 42]);            // "/users/42"
$router->url('archive');                       // "/archive"
$router->url('archive', ['year' => '2024']);   // "/archive/2024"
```

Catch-all values keep `/` separators; each segment is URL-encoded.

## Compile for production

There is a single dispatch mechanism: routes are compiled to a PHP file.

```php
// Build step (once per deploy)
$router->cacheTo(__DIR__ . '/cache/routes.php');

// Writes:
//   cache/routes.php                 route tables + names (used by url())
//   cache/routes.php.dispatcher.php  generated native dispatcher
```

Per request:

```php
$router = Router::fromCache(__DIR__ . '/cache/routes.php');
```

Or compile-and-load automatically:

```php
$router = Router::cached(__DIR__ . '/cache/routes.php', function (Router $router): void {
    $router->get('/users/{id:\d+}', 'show_user');
});
```

Explicit helpers:

```php
$class = $router->codegenTo(__DIR__ . '/cache/CompiledRouter.php'); // class name
$router->useCodegen(__DIR__ . '/cache/CompiledRouter.php');         // compile + activate
```

The generated file is written atomically and OPcache-invalidated. Commit/build it in your deploy step so OPcache keeps the class warm. Handlers and middleware must be exportable; closures throw `CacheException`.

## Direct dispatcher usage

```php
$data = $router->getData();

$dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);
$result = $dispatcher->dispatch('GET', '/users/42');
```

`Dispatcher` compiles the tables to a generated PHP file and loads it with `require()` (handy for scripts/tests). Production should use an explicit cache path via `cacheTo()` so OPcache can keep it warm.

Canonical upper-case HTTP methods and URIs starting with `/` are expected by the dispatcher; `Router` normalizes both.

## Testing

```bash
composer test  # PHPUnit
```

## Benchmarks

Environment: PHP 8.3.30 NTS with OPcache CLI, PCRE2 10.49, macOS on Apple Silicon; Node 22.14.0, Bun 1.4.5, Rust 1.85.0, Go 1.27.4, Java 22.0.2. Dispatch only — no HTTP stack, no network, no handler invocation. Workload: 100 static routes, 100 dynamic routes `/api/v1/resource{i}/{id:\d+}`, 1 route with 3 params, 1,000 mixed lookup URIs, 2,000,000 lookups per scenario after warm-up. Only routers that support regex constraints in paths are included. Values are ns/op (lower is better) and vary ±10–20% between runs.

### PHP routers

| Implementation | Static | Dynamic `\d+` | 3 params | Miss (404) | Dynamic ops/s | vs FastRoute |
|---|---:|---:|---:|---:|---:|---:|
| **ryu-router (compiled file)** | **74.99** | **270.74** | **304.12** | **144.54** | **3,693,619** | **7.83×** |
| FastRoute 1.3 | 79.80 | 2120.69 | 2087.04 | 660.70 | 471,544 | 1.00× |
| Symfony Routing 7 (compiled) | 268.57 | 755.65 | 717.75 | 661.19 | 1,323,369 | 2.81× |
| PHPRoute 2.2 | 312.79 | 2669.80 | 1304.80 | 1054.16 | 374,560 | 0.79× |
| Sunrise HTTP Router 3.4 | 18,229.96 | 20,275.14 | 37,956.16 | 29,624.02 | 49,321 | 0.10× |

### Compile cost

`benchmarks/codegen-benchmark.php` — generated file: **3,036 lines / 111.3 KB**, compile+write **4.29 ms** (median of 3; dispatch in ns/op):

| Dispatcher | Static | Dynamic | 3 params | Miss |
|---|---:|---:|---:|---:|
| compiled file | 67.68 | 272.47 | 303.67 | 140.64 |

### Cross-language (regex-capable routers only)

| Scenario | Implementation | Language | ns/op | ops/sec |
|---|---|---|---:|---:|
| static_hit | hono (RegExpRouter) | bun | 5.88 | 170,021,040 |
| static_hit | hono (RegExpRouter) | node | 17.82 | 56,108,917 |
| static_hit | **ryu-router** | **php** | **72.94** | **13,709,859** |
| static_hit | find-my-way | node | 86.82 | 11,518,122 |
| static_hit | find-my-way | bun | 91.77 | 10,896,817 |
| static_hit | fast-route | php | 94.04 | 10,633,559 |
| static_hit | chi | go | 153.38 | 6,519,885 |
| static_hit | actix-router | rust | 537.21 | 1,861,454 |
| static_hit | spring PathPattern | java | 1052.58 | 950,046 |
| dynamic_hit | find-my-way | node | 169.13 | 5,912,728 |
| dynamic_hit | find-my-way | bun | 179.64 | 5,566,824 |
| dynamic_hit | **ryu-router** | **php** | **272.66** | **3,667,572** |
| dynamic_hit | chi | go | 330.42 | 3,026,440 |
| dynamic_hit | hono (RegExpRouter) | bun | 361.49 | 2,766,324 |
| dynamic_hit | hono (RegExpRouter) | node | 1043.42 | 958,386 |
| dynamic_hit | spring PathPattern | java | 2294.91 | 435,746 |
| dynamic_hit | fast-route | php | 2498.66 | 400,214 |
| dynamic_hit | actix-router | rust | 12,014.93 | 83,230 |
| miss | hono (RegExpRouter) | bun | 17.60 | 56,804,397 |
| miss | find-my-way | bun | 30.53 | 32,757,394 |
| miss | find-my-way | node | 35.92 | 27,838,401 |
| miss | chi | go | 75.25 | 13,289,047 |
| miss | hono (RegExpRouter) | node | 164.30 | 6,086,353 |
| miss | **ryu-router** | **php** | **171.65** | **5,825,977** |
| miss | fast-route | php | 760.81 | 1,314,389 |
| miss | spring PathPattern | java | 1960.63 | 510,039 |
| miss | actix-router | rust | 5233.88 | 191,063 |

Reading the results:

- ryu-router is the fastest PHP router in every scenario (7.8× FastRoute dynamic, 2.8× Symfony compiled, ~4.6× faster 404).
- ryu-router beats `hono (RegExpRouter)` on dynamic regex dispatch: 272.66 ns vs 361.49 ns (Bun) and 1043.42 ns (Node).
- `hono` wins static and miss because those are JIT-inlined hash lookups (5.88/17.60 ns).
- `find-my-way` (Node/Bun) is the fastest dynamic router overall (~1.5–1.6× faster than ryu-router); PHP userland cannot match V8/JSC JIT there.
- `actix-router` includes URI parse + `Url`/`Path` allocation per lookup, as used in actix-web; Spring `PathPattern` scans patterns linearly.

Reproduce:

```bash
composer install
composer bench:php
composer bench:codegen
npm install --prefix benchmarks/cross-language/node
composer bench:world
```

## Project structure

```
src/
  Router.php                    fluent API, groups, middleware, URL generation, compile helpers
  RouteParser.php               FastRoute-compatible pattern parser
  DataGenerator/RouteTable.php  compile-time route tables
  CodeGenerator.php             emits the native PHP dispatcher
  Dispatcher/Dispatcher.php     facade: compile + load generated dispatcher
  Cache.php                     atomic PHP file write/load, exportability checks
  Exception/                    library exceptions
tests/                          PHPUnit + dependency-free runner
benchmarks/                     PHP, cross-language, compile benchmarks
```

## License

MIT.
