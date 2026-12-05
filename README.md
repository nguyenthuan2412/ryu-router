# Ryra Route

[English](#english) | [Tiếng Việt](#tiếng-việt)

**The fastest PHP HTTP router in dispatch microbenchmarks.** Routes are compiled to native PHP code (`switch`/`if`, no runtime matcher), handlers are resolved after dispatch, and the public API is FastRoute-compatible.

- Zero runtime dependencies, PHP >= 8.1.
- One dispatch mechanism: compile routes to a PHP file and `require()` it.
- Static routes: hash lookup with precomputed result arrays.
- Dynamic routes: literal-prefix/segment matchers generated as native PHP, including backtracking, optional segments and catch-alls.
- Regex constraints only run when you declare them (`{id:\d+}`); common constraints compile to `ctype_digit()` / `strlen()` checks.
- FastRoute-compatible result contract: `[status, handler, vars, middleware]`.
- 7.8–9.0× faster than FastRoute on the bundled dispatch benchmark (PHP 8.3, OPcache CLI).

---

## English

### Requirements

- PHP >= 8.1
- No extensions beyond PHP defaults (`ctype` is standard)

### Installation

The package is not on Packagist yet. Install it from GitHub:

```bash
composer config repositories.ryra-route vcs https://github.com/nguyenthuan2412/ryra-route
composer require ryra/route:dev-main
```

When the package is published to Packagist, this becomes:

```bash
composer require ryra/route
```

### Quick start

```php
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Router;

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

### Run a request (handler + middleware)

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

### Route syntax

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

### Named routes and URL generation

```php
$router->get('/users/{id:\d+}', 'show_user')->name('user');
$router->get('/archive[/{year:\d{4}}]', 'archive')->name('archive');

$router->url('user', ['id' => 42]);            // "/users/42"
$router->url('archive');                       // "/archive"
$router->url('archive', ['year' => '2024']);   // "/archive/2024"
```

Catch-all values keep `/` separators; each segment is URL-encoded.

### Compile for production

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

### Direct dispatcher usage

```php
$data = $router->getData();

$dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);
$result = $dispatcher->dispatch('GET', '/users/42');
```

`Dispatcher` compiles the tables to a generated PHP file and loads it with `require()` (handy for scripts/tests). Production should use an explicit cache path via `cacheTo()` so OPcache can keep it warm.

Canonical upper-case HTTP methods and URIs starting with `/` are expected by the dispatcher; `Router` normalizes both.

### Testing

```bash
composer test        # PHPUnit
composer test:plain  # dependency-free runner
```

### Benchmarks

```bash
composer bench:php     # PHP router shoot-out
composer bench:codegen # compile time + dispatch from the generated file
composer bench:world   # cross-language harness (node, bun, go, cargo, mvn)
```

Dispatch-only results on PHP 8.3.30 / OPcache CLI (see benchmark scripts for the full tables):

| Implementation | Static | Dynamic `\d+` | Miss | vs FastRoute |
|---|---:|---:|---:|---:|
| Ryra (compiled file) | 72.86 ns | 297.58 ns | 162.63 ns | 8.46× |
| FastRoute | 99.15 ns | 2518.92 ns | 691.86 ns | 1.00× |

### Project structure

```
src/
  Router.php                 fluent API, groups, middleware, URL generation, compile helpers
  RouteParser.php            FastRoute-compatible pattern parser
  DataGenerator/RouteTable.php  compile-time route tables
  CodeGenerator.php          emits the native PHP dispatcher
  Dispatcher/Dispatcher.php  facade: compile + load generated dispatcher
  Cache.php                  atomic PHP file write/load, exportability checks
  Exception/                 library exceptions
tests/                       PHPUnit + dependency-free runner
benchmarks/                  PHP, cross-language, compile benchmarks
```

### License

MIT.

---

## Tiếng Việt

### Yêu cầu

- PHP >= 8.1
- Không cần extension ngoài mặc định (`ctype` có sẵn)

### Cài đặt

Package chưa có trên Packagist. Cài trực tiếp từ GitHub:

```bash
composer config repositories.ryra-route vcs https://github.com/nguyenthuan2412/ryra-route
composer require ryra/route:dev-main
```

Khi đã publish Packagist:

```bash
composer require ryra/route
```

### Bắt đầu nhanh

```php
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Router;

$router = new Router();

$router->get('/', 'home');
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$result = $router->dispatch('GET', '/users/42');

[$status, $handler, $vars, $middleware] = $result;

if ($status === Dispatcher::FOUND) {
    // $handler là id handler exportable (string hoặc array)
    // $vars    = ['id' => '42']
    // tự resolve/gọi $handler, hoặc dùng run()
}
```

Hằng trạng thái (giá trị giống FastRoute):

| Hằng | Giá trị | Dạng kết quả |
|---|---:|---|
| `Dispatcher::FOUND` | 0 | `[FOUND, handler, vars, middleware]` |
| `Dispatcher::NOT_FOUND` | 1 | `[NOT_FOUND]` |
| `Dispatcher::METHOD_NOT_ALLOWED` | 2 | `[METHOD_NOT_ALLOWED, allowedMethods]` |

### Chạy request (handler + middleware)

Handler được nhúng vào file compile nên phải **exportable**: string hoặc array of strings. Closure bị từ chối ngay khi compile.

```php
$router->setHandlerResolver(static fn (string $id): mixed => match ($id) {
    'ping' => static fn (array $vars): string => 'pong',
    default => $id,
});

$router->get('/ping', 'ping');

echo $router->run('GET', '/ping'); // "pong"
```

Resolver chạy **sau** dispatch nên có thể trả closure, object từ container, v.v. Middleware id cũng được resolve theo cách này.

```php
$router->middleware('auth'); // middleware toàn cục

$router->group('/api', function (Router $api): void {
    $api->get('/users/{id:\d+}', 'show_user');
}, ['rate_limit']); // middleware theo group

$router->onNotFound(static fn (string $method, string $uri) => response(404, $uri));
$router->onMethodNotAllowed(
    static fn (string $method, string $uri, array $allowed) => response(405, $allowed),
);
```

Chữ ký middleware: `fn (array $vars, callable $next): mixed`.
Thứ tự chạy: global → group (ngoài vào trong) → handler.

### Cú pháp route

| Pattern | Ý nghĩa |
|---|---|
| `/users` | route tĩnh, tra hash |
| `/users/{id}` | một segment, mặc định `[^/]+` |
| `/users/{id:\d+}` | một segment khớp regex constraint |
| `/posts/{year:\d{4}}/{slug}` | hỗ trợ ngoặc lồng trong constraint |
| `/archive[/{year:\d{4}}[/{month:\d{2}}]]` | segment tuỳ chọn ở cuối |
| `/files/{path:.+}` | catch-all, phải là segment cuối |
| `/files/{*path}` | viết tắt của `{path:.+}` |

Constraint có thể khớp `/` (`.+`, `.*`, `[\s\S]+`, …) tự động thành catch-all.

Kiểm tra lúc compile:

- placeholder phải chiếm trọn một segment — `/user-{id}.html` ném `BadRouteException`;
- catch-all phải ở cuối;
- không dùng cùng tên placeholder hai lần trong một pattern;
- trùng method + pattern sẽ ném lỗi;
- cùng vị trí, cùng dạng tham số nhưng khác tên sẽ ném lỗi (`/d/{id}` vs `/d/{name}`); khác constraint thì được phép.

### Named route và sinh URL

```php
$router->get('/users/{id:\d+}', 'show_user')->name('user');
$router->get('/archive[/{year:\d{4}}]', 'archive')->name('archive');

$router->url('user', ['id' => 42]);            // "/users/42"
$router->url('archive');                       // "/archive"
$router->url('archive', ['year' => '2024']);   // "/archive/2024"
```

Giá trị catch-all giữ dấu `/`; từng segment được URL-encode.

### Compile cho production

Chỉ có một cơ chế dispatch: route được compile ra file PHP.

```php
// Bước build (mỗi lần deploy)
$router->cacheTo(__DIR__ . '/cache/routes.php');

// Sinh ra:
//   cache/routes.php                 bảng route + tên (dùng cho url())
//   cache/routes.php.dispatcher.php  dispatcher native đã sinh
```

Mỗi request:

```php
$router = Router::fromCache(__DIR__ . '/cache/routes.php');
```

Hoặc tự compile + load:

```php
$router = Router::cached(__DIR__ . '/cache/routes.php', function (Router $router): void {
    $router->get('/users/{id:\d+}', 'show_user');
});
```

Helper tường minh:

```php
$class = $router->codegenTo(__DIR__ . '/cache/CompiledRouter.php'); // tên class
$router->useCodegen(__DIR__ . '/cache/CompiledRouter.php');         // compile + kích hoạt
```

File sinh ra được ghi atomic và invalidate OPcache. Hãy build/commit trong bước deploy để OPcache giữ class nóng. Handler/middleware phải exportable; closure ném `CacheException`.

### Dùng dispatcher trực tiếp

```php
$data = $router->getData();

$dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);
$result = $dispatcher->dispatch('GET', '/users/42');
```

`Dispatcher` compile bảng route ra file PHP rồi `require` (tiện cho script/test). Production nên dùng đường dẫn cache tường minh qua `cacheTo()` để OPcache giữ file nóng.

Dispatcher yêu cầu HTTP method viết hoa chuẩn và URI bắt đầu bằng `/`; `Router` tự chuẩn hoá cả hai.

### Kiểm thử

```bash
composer test        # PHPUnit
composer test:plain  # runner không cần dependency
```

### Benchmark

```bash
composer bench:php     # so sánh router PHP
composer bench:codegen # thời gian compile + dispatch từ file sinh ra
composer bench:world   # harness đa ngôn ngữ (node, bun, go, cargo, mvn)
```

Kết quả dispatch-only trên PHP 8.3.30 / OPcache CLI (bảng đầy đủ trong script benchmark):

| Implementation | Static | Dynamic `\d+` | Miss | vs FastRoute |
|---|---:|---:|---:|---:|
| Ryra (compiled file) | 72.86 ns | 297.58 ns | 162.63 ns | 8.46× |
| FastRoute | 99.15 ns | 2518.92 ns | 691.86 ns | 1.00× |

### Cấu trúc dự án

```
src/
  Router.php                 API fluent, group, middleware, sinh URL, helper compile
  RouteParser.php            parser pattern tương thích FastRoute
  DataGenerator/RouteTable.php  bảng route lúc compile
  CodeGenerator.php          sinh dispatcher PHP native
  Dispatcher/Dispatcher.php  facade: compile + load dispatcher đã sinh
  Cache.php                  ghi/đọc file PHP atomic, kiểm tra exportable
  Exception/                 exception của thư viện
tests/                       PHPUnit + runner không dependency
benchmarks/                  benchmark PHP, đa ngôn ngữ, compile
```

### Giấy phép

MIT.
