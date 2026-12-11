# ryu-router

[English](README.md) | [Tiếng Việt](README.vi.md)

[![CI](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**The fastest compiled HTTP router for PHP.** Routes are compiled once into
native PHP `switch`/`if` code and dispatched from a single generated file — no
runtime route parsing, no regex engine unless you explicitly ask for one.

- **8.9× faster** than FastRoute's cached dispatcher and **2.8× faster** than
  Symfony's compiled matcher on dynamic routes.
- **Static routes are a hash lookup**; dynamic routes are a generated segment tree.
- **FastRoute-compatible syntax** and result shape: `[FOUND, handler, vars]`.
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

### Exportability

Handlers are stored inside generated PHP, so they must be exportable: scalars or
arrays of scalars. Closures and objects throw `CacheException` at compile time.
The router never invokes handlers; it only returns them.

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
| **ryu-router** | compiled cache | **59.71** | **215.94** | **132.53** | **4,630,945** | **8.92×** |
| FastRoute | `cachedDispatcher()` | 73.20 | 1,925.22 | 547.69 | 519,422 | 1.00× |
| Symfony Routing | compiled matcher | 233.85 | 609.27 | 500.77 | 1,641,314 | 3.16× |
| Phroute | startup dispatcher | 234.46 | 2,074.88 | 826.58 | 481,955 | 0.93× |

`ryu-router` is measured as the generated class loaded from the compiled cache,
the equivalent of FastRoute's cached dispatcher and Symfony's compiled matcher.
`Router::fromCache()` adds one object layer (~20 ns); it is still the fastest PHP
option on dynamic routes.

### Radix/trie routers (parameter-only)

Two PHP radix routers are included for reference. They do not support regex
constraints, so they use `:id`; the benchmark URI is numeric, so they match the
same requests. Neither has a compiled-file mode, so the trie is built once and
`lookup()` / `resolve()` is measured.

| Implementation | Pattern | static | dynamic | 3 params | miss |
|---|---|---:|---:|---:|---:|
| **ryu-router** | `{id:\d+}` | **65.23** | **240.43** | **263.91** | **139.00** |
| wilaak/radix-router | `:id` | 97.53 | 450.99 | 512.46 | 227.21 |
| piko/router | `:id` | 134.09 | 844.01 | 1,168.29 | 451.96 |

Generated code is faster than both radix tries in PHP: ~1.5× static and ~1.9×
dynamic vs wilaak, ~2.1× / 3.5× vs piko — even though the radix routers skip the
digit check. Radix wins in JS/Go because those runtimes JIT/compile the trie walk;
in PHP userland the interpreter cost of pointer-chasing exceeds a generated
switch.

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
composer test             # PHPUnit: 69 tests, 282 assertions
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
Handlers are opaque values returned by `dispatch()`. They must be exportable
when you compile a cache: scalars or arrays of scalars. Closures are rejected
with `CacheException`.

**Can I add routes after `fromCache()`?**
No. The cache stores compiled tables, not the source route list. A cache-loaded
router is read-only and throws `LogicException` if you try.

**Does it support PSR-7 / PSR-15?**
The router returns arrays; PSR-7/PSR-15 adapters are small but not bundled.

---

## License

MIT. See [LICENSE](LICENSE).
