# ryu-router

[English](README.md) | [Tiếng Việt](README.vi.md)

[![CI](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml)

**Router HTTP nhanh nhất cho PHP trong benchmark dispatch.** Route được compile thành code PHP native (`switch`/`if`, không có matcher lúc chạy), handler được resolve sau dispatch, API tương thích FastRoute.

- Không phụ thuộc runtime, PHP >= 8.1.
- Một cơ chế dispatch duy nhất: compile route ra file PHP rồi `require()`.
- Route tĩnh: tra hash với mảng kết quả precompute.
- Route động: matcher theo prefix/segment được sinh thành PHP native, hỗ trợ backtracking, segment tuỳ chọn và catch-all.
- Regex chỉ chạy khi bạn khai báo (`{id:\d+}`); constraint phổ biến được compile thành `ctype_digit()` / `strlen()`.
- Kết quả tương thích FastRoute: `[status, handler, vars, middleware]`.
- Nhanh hơn FastRoute 7,8–8,5× trong benchmark dispatch (PHP 8.3, OPcache CLI).

## Yêu cầu

- PHP >= 8.1
- Không cần extension ngoài mặc định (`ctype` có sẵn)

## Cài đặt

Package chưa có trên Packagist. Cài từ GitHub:

```bash
composer config repositories.ryu-router vcs https://github.com/nguyenthuan2412/ryu-router
composer require ryu/route:dev-main
```

Khi đã publish Packagist:

```bash
composer require ryu/route
```

## Bắt đầu nhanh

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

## Chạy request (handler + middleware)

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

## Cú pháp route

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

## Named route và sinh URL

```php
$router->get('/users/{id:\d+}', 'show_user')->name('user');
$router->get('/archive[/{year:\d{4}}]', 'archive')->name('archive');

$router->url('user', ['id' => 42]);            // "/users/42"
$router->url('archive');                       // "/archive"
$router->url('archive', ['year' => '2024']);   // "/archive/2024"
```

Giá trị catch-all giữ dấu `/`; từng segment được URL-encode.

## Compile cho production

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

## Dùng dispatcher trực tiếp

```php
$data = $router->getData();

$dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);
$result = $dispatcher->dispatch('GET', '/users/42');
```

`Dispatcher` compile bảng route ra file PHP rồi `require` (tiện cho script/test). Production nên dùng đường dẫn cache tường minh qua `cacheTo()` để OPcache giữ file nóng.

Dispatcher yêu cầu HTTP method viết hoa chuẩn và URI bắt đầu bằng `/`; `Router` tự chuẩn hoá cả hai.

## Kiểm thử

```bash
composer test  # PHPUnit
```

## Benchmark

Môi trường: PHP 8.3.30 NTS + OPcache CLI, PCRE2 10.49, macOS Apple Silicon; Node 22.14.0, Bun 1.4.5, Rust 1.85.0, Go 1.27.4, Java 22.0.2. Chỉ đo dispatch — không HTTP stack, không network, không gọi handler. Workload: 100 route tĩnh, 100 route động `/api/v1/resource{i}/{id:\d+}`, 1 route 3 tham số, 1.000 URI tra cứu, 2.000.000 lookup mỗi kịch bản sau warm-up. Chỉ gồm router hỗ trợ regex trong path. Đơn vị ns/op (thấp hơn tốt hơn), dao động ±10–20% giữa các lần chạy.

### Router PHP

| Triển khai | Static | Dynamic `\d+` | 3 tham số | Miss (404) | Dynamic ops/s | vs FastRoute |
|---|---:|---:|---:|---:|---:|---:|
| **ryu-router (compiled file)** | **74,99** | **270,74** | **304,12** | **144,54** | **3.693.619** | **7,83×** |
| FastRoute 1.3 | 79,80 | 2120,69 | 2087,04 | 660,70 | 471.544 | 1,00× |
| Symfony Routing 7 (compiled) | 268,57 | 755,65 | 717,75 | 661,19 | 1.323.369 | 2,81× |
| PHPRoute 2.2 | 312,79 | 2669,80 | 1304,80 | 1054,16 | 374.560 | 0,79× |
| Sunrise HTTP Router 3.4 | 18.229,96 | 20.275,14 | 37.956,16 | 29.624,02 | 49.321 | 0,10× |

### Chi phí compile

`benchmarks/codegen-benchmark.php` — file sinh ra: **3.036 dòng / 111,3 KB**, compile+write **4,29 ms** (median 3 lần; dispatch tính bằng ns/op):

| Dispatcher | Static | Dynamic | 3 tham số | Miss |
|---|---:|---:|---:|---:|
| compiled file | 67,68 | 272,47 | 303,67 | 140,64 |

### Đa ngôn ngữ (chỉ router hỗ trợ regex)

| Kịch bản | Thư viện | Ngôn ngữ | ns/op | ops/sec |
|---|---|---|---:|---:|
| static_hit | hono (RegExpRouter) | bun | 5,88 | 170.021.040 |
| static_hit | hono (RegExpRouter) | node | 17,82 | 56.108.917 |
| static_hit | **ryu-router** | **php** | **72,94** | **13.709.859** |
| static_hit | find-my-way | node | 86,82 | 11.518.122 |
| static_hit | find-my-way | bun | 91,77 | 10.896.817 |
| static_hit | fast-route | php | 94,04 | 10.633.559 |
| static_hit | chi | go | 153,38 | 6.519.885 |
| static_hit | actix-router | rust | 537,21 | 1.861.454 |
| static_hit | spring PathPattern | java | 1052,58 | 950.046 |
| dynamic_hit | find-my-way | node | 169,13 | 5.912.728 |
| dynamic_hit | find-my-way | bun | 179,64 | 5.566.824 |
| dynamic_hit | **ryu-router** | **php** | **272,66** | **3.667.572** |
| dynamic_hit | chi | go | 330,42 | 3.026.440 |
| dynamic_hit | hono (RegExpRouter) | bun | 361,49 | 2.766.324 |
| dynamic_hit | hono (RegExpRouter) | node | 1043,42 | 958.386 |
| dynamic_hit | spring PathPattern | java | 2294,91 | 435.746 |
| dynamic_hit | fast-route | php | 2498,66 | 400.214 |
| dynamic_hit | actix-router | rust | 12.014,93 | 83.230 |
| miss | hono (RegExpRouter) | bun | 17,60 | 56.804.397 |
| miss | find-my-way | bun | 30,53 | 32.757.394 |
| miss | find-my-way | node | 35,92 | 27.838.401 |
| miss | chi | go | 75,25 | 13.289.047 |
| miss | hono (RegExpRouter) | node | 164,30 | 6.086.353 |
| miss | **ryu-router** | **php** | **171,65** | **5.825.977** |
| miss | fast-route | php | 760,81 | 1.314.389 |
| miss | spring PathPattern | java | 1960,63 | 510.039 |
| miss | actix-router | rust | 5233,88 | 191.063 |

Đọc kết quả:

- ryu-router là router PHP nhanh nhất ở mọi kịch bản (7,8× FastRoute dynamic, 2,8× Symfony compiled, nhanh ~4,6× ở 404).
- ryu-router vượt `hono (RegExpRouter)` ở dynamic regex: 272,66 ns so với 361,49 ns (Bun) và 1043,42 ns (Node).
- `hono` thắng static và miss vì đó là hash lookup được JIT inline (5,88/17,60 ns).
- `find-my-way` (Node/Bun) nhanh nhất dynamic tổng thể (~1,5–1,6× so với ryu-router); PHP userland không theo kịp JIT của V8/JSC ở kịch bản này.
- `actix-router` gồm parse URI + cấp phát `Url`/`Path` mỗi lookup như actix-web; Spring `PathPattern` quét pattern tuyến tính.

Tái lập:

```bash
composer install
composer bench:php
composer bench:codegen
npm install --prefix benchmarks/cross-language/node
composer bench:world
```

## Cấu trúc dự án

```
src/
  Router.php                    API fluent, group, middleware, sinh URL, helper compile
  RouteParser.php               parser pattern tương thích FastRoute
  DataGenerator/RouteTable.php  bảng route lúc compile
  CodeGenerator.php             sinh dispatcher PHP native
  Dispatcher/Dispatcher.php     facade: compile + load dispatcher đã sinh
  Cache.php                     ghi/đọc file PHP atomic, kiểm tra exportable
  Exception/                    exception của thư viện
tests/                          PHPUnit + runner không dependency
benchmarks/                     benchmark PHP, đa ngôn ngữ, compile
```

## Giấy phép

MIT.
