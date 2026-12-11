# ryu-router

[English](README.md) | [Tiếng Việt](README.vi.md)

[![CI](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**The fastest compiled HTTP router for PHP.** Routes are compiled once into
native PHP `switch`/`if` code and dispatched from a single generated file — no
runtime route parsing, no regex engine unless you explicitly ask for one.

- **~8.5× faster** than FastRoute's cached dispatcher and **~2.7× faster** than
  Symfony's compiled matcher on dynamic routes (measured runs vary ±10–20%).
- **Static routes are a hash lookup**; dynamic routes are a generated segment tree.
- **FastRoute-compatible syntax** and result shape: `[FOUND, handler, vars]`.
- **Handlers are data, not closures**: a route name or `[ClassName::class,
  'method']`, resolved by your container — see
  [why closures are rejected](#handlers-strings-or-arrays-not-closures).
- **Constraints compile to native checks**: `\d+` becomes `ctype_digit()`,
  fixed lengths become `strlen()`.
- **Small artifact, zero dependencies**: 201 routes compile to 2,118 lines /
  84.7 KB in ~4.5 ms; PHP >= 8.1.

---

## How it works in 30 seconds

1. **Register** routes.
2. **Compile** them once into a PHP file (`cacheTo()` in your deploy step).
3. **Dispatch** with the generated class, or with `Router::fromCache()`.

At compile time, static paths become a hash map and dynamic paths become a
segment tree emitted as native PHP:

```php
// simplified generated code
switch ($segments[2]) {
    case 'new':
        return [self::FOUND, 'new_user', [], []];
    // ...
}

if ($p3 !== null && ctype_digit($p3)) {
    return [self::FOUND, 'show_user', ['id' => $p3], []];
}
```

---

## Requirements

- PHP >= 8.1
- No extensions beyond the PHP defaults (`ctype` is standard)

## Installation

```bash
composer require nguyenthuan2412/ryu-router
```

---

## Quick start

```php
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Router;

$router = new Router();

$router->get('/', 'home');
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$result = $router->dispatch('GET', '/users/42');

// FastRoute-compatible result:
// [Dispatcher::FOUND, 'show_user', ['id' => '42']]
[$status, $handler, $vars] = $result;

if ($status === Dispatcher::FOUND) {
    // $handler is exactly the value you registered (string or array).
}
```

| Constant | Value | Result shape |
|---|---:|---|
| `Dispatcher::FOUND` | 0 | `[FOUND, handler, vars]` |
| `Dispatcher::NOT_FOUND` | 1 | `[NOT_FOUND]` |
| `Dispatcher::METHOD_NOT_ALLOWED` | 2 | `[METHOD_NOT_ALLOWED, allowedMethods]` |

### Handlers: strings or arrays, not closures

The router only matches routes: it returns the handler it stored and never
calls it. Because the dispatcher is compiled into a PHP file, handlers must be
values that `var_export()` can reproduce — a string or an array of scalars.
Here is one complete script, no container required:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Router;

final class PostController
{
    public function show(array $vars): string
    {
        return "post {$vars['year']}/{$vars['slug']}";
    }
}

$router = new Router();

// Handlers are data: a class name + method, never a closure.
$router->get('/posts/{year:\d{4}}/{slug}', [PostController::class, 'show']);

// A route name works too; the callable itself lives outside the router.
$router->get('/health', 'health');

$handlers = [
    'health' => static fn (array $vars): string => 'ok',
];

// In a real app: $method = $_SERVER['REQUEST_METHOD'];
// $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$result = $router->dispatch('GET', '/posts/2024/hello-world');

switch ($result[0]) {
    case Dispatcher::NOT_FOUND:
        http_response_code(404);
        break;

    case Dispatcher::METHOD_NOT_ALLOWED:
        http_response_code(405);
        header('Allow: ' . implode(', ', $result[1]));
        break;

    case Dispatcher::FOUND:
        [, $handler, $vars] = $result;

        // No container: resolve the returned value yourself.
        if (is_string($handler)) {
            $handler = $handlers[$handler];       // 'health' -> closure above
        } elseif (is_array($handler) && is_string($handler[0])) {
            [$class, $method] = $handler;         // [PostController::class, 'show']
            $handler = [new $class(), $method];
        }

        echo $handler($vars), "\n";               // post 2024/hello-world
        break;
}
```

With a container the resolution collapses to one call:
`$response = $container->call($handler, $vars);`.

Two values are rejected — at dispatch or compile time, since both compile the
tables:

```php
$router->get('/x', function (array $vars): string {
    return 'x';
});
// CacheException: Cannot export route data to a compiled route cache:
// found an object of class Closure. Use scalar or array handlers when caching.

$router->get('/y', [new PostController(), 'show']);   // object inside -> same exception
```

**Why this trade-off.** The compiled dispatcher is one `require()` plus native
`switch` code, which is what makes it ~9× faster than FastRoute's cached
dispatcher. Closures break that model: they capture `use` variables, a bound
`$this` and static state, none of which `var_export()` can write to a file. The
alternatives are worse for a routing core:

- embedding closure source (Reflection or libraries such as
  `laravel/serializable-closure`) adds dependencies and still fails when a
  captured value is an object or resource;
- keeping a runtime matcher only for closures moves matching back into userland
  on every request — about 1.5–4× slower per dispatch on the benchmark route
  set, and worse on miss-heavy linear scans.

So handlers are data, not code. If you want closures for convenience in tests,
keep them outside the router as the `$handlers` map above does: the router
stores `'health'`, your test owns the closure.

### Input contract: a path, not a URL

`dispatch()` is a matcher, not an HTTP request handler. It expects:

- a canonical **upper-case** HTTP method (`GET`, not `get`);
- a clean **pathname** that starts with `/` and contains no query string or
  fragment.

```php
$router->dispatch('GET', '/users/42');        // ✅
$router->dispatch('get', '/users/42');        // ❌ 405 (method is not canonical)
$router->dispatch('GET', 'users/42');         // ❌ NOT_FOUND (no leading slash)
$router->dispatch('GET', '/users/42?x=1');    // ❌ the query is part of the path
$router->dispatch('GET', '/users/a%20b');     // ❌ %20 is not decoded
```

Parsing `REQUEST_URI`, stripping the query, and decoding percent-encoding are
the caller's job — exactly as with FastRoute, Symfony's matcher and every other
router in the benchmark. `$vars` are returned exactly as they appear in the
path.

---

## Production cache

### Build once (deploy step)

```php
// bin/build-router.php or a deploy task
$router = new Router();
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$router->cacheTo(__DIR__ . '/cache/routes.php');
// writes:
//   cache/routes.php                 compiled tables (static, trees, names)
//   cache/routes.php.dispatcher.php  generated native dispatcher
```

`cacheTo()` validates exportability, writes both files atomically (temp file +
rename), and invalidates OPcache when available. For 201 routes, compile + write
is about **4 ms** on the benchmark machine.

### Per request

```php
$router = Router::fromCache(__DIR__ . '/cache/routes.php');

$result = $router->dispatch('GET', '/users/42');
```

`fromCache()` restores the compiled tables but **not** the original route list,
so a cache-loaded router is read-only: adding a route throws `LogicException`.
Declare the complete route set before compiling.

Or let the library build the cache on first run:

```php
$router = Router::cached(__DIR__ . '/cache/routes.php', function (Router $router): void {
    $router->get('/users/{id:\d+}', 'show_user');
});
```

`cached()` loads an existing file and only calls the registration callback when
the file is missing (or when `$refresh = true`).

### Maximum speed: use the generated class

`Router::fromCache()` adds one small object layer around the generated
dispatcher (~20 ns in our runs). If you already have a clean path, the shortest
route is:

```php
$class = $router->codegenTo(__DIR__ . '/cache/CompiledRouter.php');
require __DIR__ . '/cache/CompiledRouter.php';

$compiled = new $class();
$result = $compiled->dispatch('GET', '/users/42');
```

This is the `ryu-router` row in the benchmark below.

### Handler exportability

Handlers are stored inside the generated PHP, so they must be exportable:
a string (a route name) or an array of scalars such as
`[PostController::class, 'show']`. Closures, objects and resources throw
`CacheException` before a file is written. The router never invokes handlers;
it only returns them. See
[Handlers: strings or arrays, not closures](#handlers-strings-or-arrays-not-closures).

---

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

Constraints that can match `/` (`.+`, `.*`, `[\s\S]+`, ...) automatically become
catch-alls.

Compile-time validation rejects:

- placeholders that do not span a whole segment (`/user-{id}.html`);
- catch-alls that are not final;
- duplicate placeholder names in one pattern (`/x/{id}/{id}`);
- duplicate method + pattern registrations;
- the same parameter shape with a different name at one position
  (`/d/{id}` vs `/d/{name}`); different constraints at one position are allowed;
- empty or invalid constraints, empty optional parts, and paths with more than
  256 segments.

Static segments win over parameters, and parameters win over catch-alls. The
matcher backtracks, so `/a/{y}/c` still matches when `/a/b/{x:\d+}` rejects `b`.

---

## API

### Registration

| Method | Purpose |
|---|---|
| `get()`, `post()`, `put()`, `patch()`, `delete()`, `options()`, `head()` | one HTTP method |
| `any()` | every method (`*`) |
| `match(array $methods, $pattern, $handler)` | several methods |
| `addRoute($methods, $pattern, $handler)` | low-level form |

### Dispatch

| Method | Returns |
|---|---|
| `dispatch($method, $uri)` | FastRoute-compatible array |

### Compilation and cache

| Method | Purpose |
|---|---|
| `getData()` | compiled tables (`static`, `trees`, `names`) |
| `getDispatcher()` | `Dispatcher` facade over generated code |
| `cacheTo($file)` | write tables + dispatcher, activate it |
| `fromCache($file)` | load tables (+ dispatcher if present) |
| `cached($file, $register, $refresh = false)` | load or build |
| `codegenTo($file)` | write dispatcher class, return FQCN |
| `useCodegen($file)` | generate + activate dispatcher |

---

## Benchmarks

**Workload.** Dispatch only — no HTTP stack, no network, no handler invocation.
100 static routes, 100 dynamic routes `/api/v1/resource{i}/{id:\d+}`, 1 route
with 3 parameters, 2,000,000 lookups per scenario after warm-up. Every router is
called with a clean pathname, in its strongest production mode; building or
loading the cache is outside the measurement. `ns/op`, lower is better.

**Environment.** PHP 8.3.30 NTS with OPcache CLI, PCRE2 10.49, macOS on Apple
Silicon; Node 22.14.0, Bun 1.4.5, Go 1.27.4, Rust 1.85.0, Java 22.0.2. Values
vary ±10–20% between runs.

### PHP routers

| Implementation | Mode | static | dynamic | miss | dynamic ops/s | vs FastRoute |
|---|---|---:|---:|---:|---:|---:|
| **ryu-router** | compiled cache | **62.01** | **215.83** | **128.43** | **4,633,342** | **9.04×** |
| FastRoute | `cachedDispatcher()` | 73.27 | 1,951.93 | 529.90 | 512,313 | 1.00× |
| Symfony Routing | compiled matcher | 202.60 | 561.97 | 519.27 | 1,779,458 | 3.47× |
| Phroute | startup dispatcher | 242.46 | 1,989.62 | 836.48 | 502,608 | 0.98× |
| wilaak/radix-router* | radix trie | 83.34 | 347.61 | 175.13 | 2,876,809 | 5.62× |
| piko/router* | radix trie | 120.36 | 802.12 | 351.19 | 1,246,692 | 2.43× |

`ryu-router` is measured as the generated class loaded from the compiled cache,
the equivalent of FastRoute's cached dispatcher and Symfony's compiled matcher.
`Router::fromCache()` adds one object layer (~20 ns); it is still the fastest PHP
option on dynamic routes.

\* `wilaak/radix-router` and `piko/router` are radix tries: they use `:id` (no
regex constraint) and have no compiled-file mode, so their trie is built once and
`lookup()` / `resolve()` is measured. Generated code is still faster: ~1.3×
static and ~1.6× dynamic vs wilaak, ~1.9× / 3.7× vs piko — even though the radix
routers skip the digit check. Radix wins in JS/Go because those runtimes
JIT/compile the trie walk; in PHP userland the interpreter cost of pointer-chasing
exceeds a generated switch.

With the 3-parameter route, the codegen section of `composer bench` reports:

| static | dynamic | 3 params | miss |
|---:|---:|---:|---:|
| 61.67 | 223.33 | 248.53 | 126.21 |

Compile cost: **2,118 lines / 84.7 KB**, compile + write **~4.5 ms**.

PHP JIT: with `opcache.jit=tracing` and a 128 MB JIT buffer, the same dispatcher
measures **48.62 / 205.93 / 228.62 / 109.45 ns** (static / dynamic / 3 params /
miss). JIT is off by default; enable it in production when the host allows.

### Cross-language context

Same workload, each library in its strongest mode. Runtimes and memory models
differ, so read this as context rather than a language ranking.

| Scenario | Implementation | Language | ns/op | ops/sec |
|---|---|---|---:|---:|
| static_hit | hono (RegExpRouter) | bun | 4.49 | 222,516,859 |
| static_hit | hono (RegExpRouter) | node | 12.19 | 82,024,223 |
| static_hit | **ryu-router** | **php** | **59.71** | **16,748,250** |
| static_hit | chi | go | 63.09 | 15,849,692 |
| static_hit | find-my-way | node | 67.57 | 14,799,148 |
| static_hit | fast-route (cached) | php | 73.20 | 13,661,179 |
| static_hit | find-my-way | bun | 74.01 | 13,511,764 |
| static_hit | symfony (compiled) | php | 233.85 | 4,276,151 |
| static_hit | phroute | php | 234.46 | 4,265,165 |
| static_hit | actix-router | rust | 456.16 | 2,192,213 |
| static_hit | spring PathPattern | java | 966.47 | 1,034,688 |
| dynamic_hit | find-my-way | node | 139.97 | 7,144,188 |
| dynamic_hit | find-my-way | bun | 140.01 | 7,142,131 |
| dynamic_hit | chi | go | 159.81 | 6,257,482 |
| dynamic_hit | **ryu-router** | **php** | **215.94** | **4,630,945** |
| dynamic_hit | hono (RegExpRouter) | bun | 303.74 | 3,292,252 |
| dynamic_hit | symfony (compiled) | php | 609.27 | 1,641,314 |
| dynamic_hit | hono (RegExpRouter) | node | 795.96 | 1,256,350 |
| dynamic_hit | spring PathPattern | java | 1,630.90 | 613,158 |
| dynamic_hit | fast-route (cached) | php | 1,925.22 | 519,422 |
| dynamic_hit | phroute | php | 2,074.88 | 481,955 |
| dynamic_hit | actix-router | rust | 9,121.13 | 109,636 |
| miss | hono (RegExpRouter) | bun | 13.39 | 74,675,165 |
| miss | chi | go | 19.39 | 51,573,696 |
| miss | find-my-way | bun | 21.86 | 45,747,921 |
| miss | find-my-way | node | 25.90 | 38,611,188 |
| miss | hono (RegExpRouter) | node | 123.69 | 8,084,939 |
| miss | **ryu-router** | **php** | **132.53** | **7,545,739** |
| miss | symfony (compiled) | php | 500.77 | 1,996,908 |
| miss | fast-route (cached) | php | 547.69 | 1,825,838 |
| miss | phroute | php | 826.58 | 1,209,800 |
| miss | spring PathPattern | java | 1,352.98 | 739,111 |
| miss | actix-router | rust | 4,188.47 | 238,751 |

What the numbers say:

- ryu-router is the fastest **PHP** router in static, dynamic and miss
  scenarios.
- On dynamic routes it is ~1.4× behind chi and ~1.5× behind find-my-way on
  Bun/Node, and ahead of Hono on Node, Symfony, Spring, FastRoute, Phroute and
  actix-router as measured.
- Hono on Bun wins static and miss because those paths reduce to inlined hash
  lookups; JIT runtimes have a structural advantage there.
- actix-router's dynamic row includes building `Url`/`Path` per lookup, as
  actix-web does per request; its matcher alone is faster than the row suggests.
- Spring scans its 201 parsed patterns linearly, which is how Spring MVC
  matching works without an index.

### Reproduce

```bash
composer install
composer bench            # PHP routers, radix, codegen, Node/Bun/Go/Rust/Java
```

---

## Testing and CI

```bash
composer test             # PHPUnit: 74 tests, 300 assertions
```

CI runs `composer validate --strict` and the test suite on PHP 8.1, 8.2, 8.3
and 8.4 (see `.github/workflows/ci.yml`).

---

## Project structure

```
src/
  Router.php                    registration + dispatch + cache
  RouteParser.php               FastRoute-compatible pattern parser
  DataGenerator/RouteTable.php  compile-time route tables (hash map + segment tree)
  CodeGenerator.php             emits the native PHP dispatcher
  Dispatcher/Dispatcher.php     facade over the generated dispatcher
  Cache.php                     atomic PHP file write/load, exportability checks
  Exception/                    BadRouteException, CacheException
tests/                          PHPUnit suite
benchmarks/                     PHP, cross-language and compile benchmarks
```

---

## FAQ

**Is it a drop-in replacement for FastRoute?**
Route syntax, the `FOUND` / `NOT_FOUND` / `METHOD_NOT_ALLOWED` constants and the
result shape are the same. The dispatcher is generated instead of built at
runtime.

**Does it strip the query string?**
No. Pass a pathname. `?query` and `#fragment` are not part of a route and are
never interpreted by the matcher.

**Does it decode `%20` / `%2F`?**
No. `$vars` contain the exact bytes from the path; decode before dispatching if
your application needs decoded values.

**Are trailing slashes significant?**
Yes. `/dir` and `/dir/` are different routes.

**Can I use closures as handlers?**
No. Handlers are stored inside generated PHP, so they must be exportable: a
string (`'user.show'`) or an array of scalars (`[PostController::class,
'show']`). Closures, invokable objects and any array containing an object throw
`CacheException` — even on a plain `dispatch()`, because dispatching compiles
the tables. The router only returns the handler; resolve it in your container.
See [Handlers](#handlers-strings-or-arrays-not-closures).

**Can I add routes after `fromCache()`?**
No. The cache stores compiled tables, not the source route list. A cache-loaded
router is read-only and throws `LogicException` if you try.

**Does it support PSR-7 / PSR-15?**
The router returns arrays; PSR-7/PSR-15 adapters are small but not bundled.

---

## License

MIT. See [LICENSE](LICENSE).
