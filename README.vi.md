# ryu-router

[English](README.md) | [Tiếng Việt](README.vi.md)

[![CI](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/ryu-router/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Router HTTP biên dịch nhanh nhất cho PHP.** Route được compile một lần thành
mã PHP native (`switch`/`if`) và dispatch từ một file đã sinh — không parse route
lúc chạy, không regex trừ khi bạn khai báo.

- **Nhanh hơn FastRoute (cached) ~8,5×** và **nhanh hơn compiled matcher của
  Symfony ~2,7×** ở route động (các lần đo dao động ±10–20%).
- **Route tĩnh là tra hash**; route động là cây segment sinh thành mã PHP.
- **Tương thích cú pháp FastRoute** và cùng dạng kết quả `[FOUND, handler, vars]`.
- **Handler là dữ liệu, không phải closure**: tên route hoặc
  `[ClassName::class, 'method']`, do container của bạn resolve — xem
  [lý do closure bị từ chối](#handler-string-hoặc-array-không-phải-closure).
- **Constraint biên dịch thành check native**: `\d+` → `ctype_digit()`,
  độ dài cố định → `strlen()`.
- **File sinh gọn, không dependency**: 201 route → 2.118 dòng / 84.7 KB,
  compile ~4.5 ms; PHP >= 8.1.

---

## Cách hoạt động trong 30 giây

1. **Đăng ký** route.
2. **Biên dịch** một lần thành file PHP (`cacheTo()` ở bước deploy).
3. **Dispatch** bằng class đã sinh, hoặc bằng `Router::fromCache()`.

Lúc biên dịch, path tĩnh thành hash map, path động thành cây segment và sinh ra
PHP native:

```php
// mã sinh ra, rút gọn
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

## Yêu cầu

- PHP >= 8.1
- Không cần extension ngoài mặc định (`ctype` là chuẩn)

## Cài đặt

```bash
composer require nguyenthuan2412/ryu-router
```

---

## Bắt đầu nhanh

```php
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Router;

$router = new Router();

$router->get('/', 'home');
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$result = $router->dispatch('GET', '/users/42');

// Kết quả tương thích FastRoute:
// [Dispatcher::FOUND, 'show_user', ['id' => '42']]
[$status, $handler, $vars] = $result;

if ($status === Dispatcher::FOUND) {
    // $handler đúng là giá trị bạn đã đăng ký (string hoặc array).
}
```

| Hằng số | Giá trị | Dạng kết quả |
|---|---:|---|
| `Dispatcher::FOUND` | 0 | `[FOUND, handler, vars]` |
| `Dispatcher::NOT_FOUND` | 1 | `[NOT_FOUND]` |
| `Dispatcher::METHOD_NOT_ALLOWED` | 2 | `[METHOD_NOT_ALLOWED, allowedMethods]` |

### Handler: string hoặc array, không phải closure

Router chỉ match route: nó trả lại handler đã lưu và không bao giờ gọi handler.
Vì dispatcher được compile thành file PHP, handler phải là giá trị mà
`var_export()` tái tạo được — string hoặc array của scalar. Dưới đây là một
script hoàn chỉnh, không cần container:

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

// Handler là dữ liệu: tên class + method, không bao giờ là closure.
$router->get('/posts/{year:\d{4}}/{slug}', [PostController::class, 'show']);

// Tên route cũng được; callable thật nằm ngoài router.
$router->get('/health', 'health');

$handlers = [
    'health' => static fn (array $vars): string => 'ok',
];

// Trong app thật: $method = $_SERVER['REQUEST_METHOD'];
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

        // Không có container: tự resolve giá trị được trả về.
        if (is_string($handler)) {
            $handler = $handlers[$handler];       // 'health' -> closure ở trên
        } elseif (is_array($handler) && is_string($handler[0])) {
            [$class, $method] = $handler;         // [PostController::class, 'show']
            $handler = [new $class(), $method];
        }

        echo $handler($vars), "\n";               // post 2024/hello-world
        break;
}
```

Nếu có container, bước resolve rút gọn còn một lời gọi:
`$response = $container->call($handler, $vars);`.

Hai giá trị bị từ chối — lúc dispatch hoặc lúc compile, vì cả hai đều compile
bảng route:

```php
$router->get('/x', function (array $vars): string {
    return 'x';
});
// CacheException: Cannot export route data to a compiled route cache:
// found an object of class Closure. Use scalar or array handlers when caching.

$router->get('/y', [new PostController(), 'show']);   // object trong array -> cùng lỗi
```

**Vì sao đánh đổi.** Dispatcher đã compile chỉ là một `require()` cộng mã
`switch` native — đó là lý do nó nhanh hơn `cachedDispatcher()` của FastRoute
khoảng 9×. Closure phá vỡ mô hình đó: chúng giữ biến `use`, `$this` được bind và
static state, những thứ `var_export()` không ghi được ra file. Các phương án
khác đều tệ hơn với một routing core:

- nhúng source của closure (Reflection hoặc thư viện như
  `laravel/serializable-closure`) thêm dependency và vẫn hỏng khi biến capture
  là object/resource;
- giữ runtime matcher riêng cho closure đưa việc match trở lại userland ở mọi
  request — chậm hơn khoảng 1,5–4× mỗi dispatch trên bộ route benchmark, và tệ
  hơn nữa khi miss nhiều và phải quét tuần tự.

Vì vậy handler là dữ liệu, không phải code. Nếu muốn dùng closure cho tiện khi
test, giữ chúng ngoài router đúng như map `$handlers` ở trên: router chỉ lưu
`'health'`, closure thuộc về test của bạn.

### Đầu vào là path, không phải URL

`dispatch()` là matcher, không phải HTTP request handler. Nó yêu cầu:

- HTTP method **upper-case** chuẩn (`GET`, không phải `get`);
- **pathname sạch**, bắt đầu bằng `/`, không chứa query string hay fragment.

```php
$router->dispatch('GET', '/users/42');        // ✅
$router->dispatch('get', '/users/42');        // ❌ 405 (method không chuẩn)
$router->dispatch('GET', 'users/42');         // ❌ NOT_FOUND (thiếu / đầu)
$router->dispatch('GET', '/users/42?x=1');    // ❌ query bị coi là một phần path
$router->dispatch('GET', '/users/a%20b');     // ❌ %20 không được decode
```

Việc parse `REQUEST_URI`, cắt query và decode percent-encoding là của caller —
giống FastRoute, matcher của Symfony và mọi router khác trong benchmark. `$vars`
được trả về đúng như bytes trong path.

---

## Cache cho production

### Build một lần (bước deploy)

```php
// bin/build-router.php hoặc task deploy
$router = new Router();
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/posts/{year:\d{4}}/{slug}', 'show_post');

$router->cacheTo(__DIR__ . '/cache/routes.php');
// sinh ra:
//   cache/routes.php                 bảng đã compile (static, trees, names)
//   cache/routes.php.dispatcher.php  dispatcher native đã sinh
```

`cacheTo()` kiểm tra khả năng export, ghi cả hai file atomic (file tạm + rename),
và gọi OPcache invalidate nếu có. Với 201 route, compile + ghi mất khoảng **4 ms**
trên máy benchmark.

### Mỗi request

```php
$router = Router::fromCache(__DIR__ . '/cache/routes.php');

$result = $router->dispatch('GET', '/users/42');
```

`fromCache()` khôi phục bảng đã compile nhưng **không** khôi phục danh sách route
gốc, nên router nạp từ cache là chỉ-đọc: thêm route sẽ ném `LogicException`.
Hãy khai báo đủ route trước khi compile.

Hoặc để thư viện tự build cache ở lần chạy đầu:

```php
$router = Router::cached(__DIR__ . '/cache/routes.php', function (Router $router): void {
    $router->get('/users/{id:\d+}', 'show_user');
});
```

`cached()` nạp file có sẵn và chỉ gọi callback đăng ký khi file chưa tồn tại
(hoặc khi `$refresh = true`).

### Nhanh nhất: dùng class đã sinh

`Router::fromCache()` cộng thêm một lớp object nhỏ quanh dispatcher đã sinh
(khoảng 20 ns trong các lần đo). Nếu đã có path sạch, đường ngắn nhất là:

```php
$class = $router->codegenTo(__DIR__ . '/cache/CompiledRouter.php');
require __DIR__ . '/cache/CompiledRouter.php';

$compiled = new $class();
$result = $compiled->dispatch('GET', '/users/42');
```

Đây là dòng `ryu-router` trong bảng benchmark bên dưới.

### Export handler

Handler được lưu trong PHP sinh ra nên phải export được: string (tên route)
hoặc array của scalar như `[PostController::class, 'show']`. Closure, object và
resource ném `CacheException` trước khi ghi file. Router không bao giờ gọi
handler; nó chỉ trả handler về. Xem
[Handler: string hoặc array, không phải closure](#handler-string-hoặc-array-không-phải-closure).

---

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

Constraint có thể khớp `/` (`.+`, `.*`, `[\s\S]+`, ...) tự động thành catch-all.

Kiểm tra lúc compile sẽ từ chối:

- placeholder không chiếm trọn một segment (`/user-{id}.html`);
- catch-all không nằm cuối;
- trùng tên placeholder trong một pattern (`/x/{id}/{id}`);
- trùng method + pattern;
- cùng hình dạng tham số nhưng khác tên ở một vị trí (`/d/{id}` vs `/d/{name}`);
  khác constraint ở cùng vị trí thì được phép;
- constraint rỗng/không hợp lệ, optional part rỗng, path quá 256 segment.

Segment tĩnh thắng tham số, tham số thắng catch-all. Matcher có backtracking, nên
`/a/{y}/c` vẫn khớp khi `/a/b/{x:\d+}` từ chối `b`.

---

## API

### Đăng ký route

| Method | Mục đích |
|---|---|
| `get()`, `post()`, `put()`, `patch()`, `delete()`, `options()`, `head()` | một HTTP method |
| `any()` | mọi method (`*`) |
| `match(array $methods, $pattern, $handler)` | nhiều method |
| `addRoute($methods, $pattern, $handler)` | dạng cấp thấp |

### Dispatch

| Method | Trả về |
|---|---|
| `dispatch($method, $uri)` | array tương thích FastRoute |

### Biên dịch và cache

| Method | Mục đích |
|---|---|
| `getData()` | bảng đã compile (`static`, `trees`, `names`) |
| `getDispatcher()` | facade `Dispatcher` trên mã đã sinh |
| `cacheTo($file)` | ghi bảng + dispatcher, kích hoạt luôn |
| `fromCache($file)` | nạp bảng (+ dispatcher nếu có) |
| `cached($file, $register, $refresh = false)` | nạp hoặc build |
| `codegenTo($file)` | ghi class dispatcher, trả FQCN |
| `useCodegen($file)` | sinh + kích hoạt dispatcher |

---

## Benchmark

**Workload.** Chỉ đo dispatch — không HTTP stack, không network, không gọi handler.
100 route tĩnh, 100 route động `/api/v1/resource{i}/{id:\d+}`, 1 route 3 tham số,
2.000.000 lookup mỗi scenario sau warm-up. Mọi router nhận pathname sạch, chạy ở
chế độ production mạnh nhất; build/nạp cache nằm ngoài phép đo. Đơn vị `ns/op`,
càng thấp càng tốt.

**Môi trường.** PHP 8.3.30 NTS với OPcache CLI, PCRE2 10.49, macOS trên Apple
Silicon; Node 22.14.0, Bun 1.4.5, Go 1.27.4, Rust 1.85.0, Java 22.0.2. Kết quả
dao động ±10–20% giữa các lần chạy.

### Router PHP

| Thư viện | Chế độ | static | dynamic | miss | dynamic ops/s | so với FastRoute |
|---|---|---:|---:|---:|---:|---:|
| **ryu-router** | cache đã compile | **62.01** | **215.83** | **128.43** | **4,633,342** | **9.04×** |
| FastRoute | `cachedDispatcher()` | 73.27 | 1.951,93 | 529.90 | 512,313 | 1.00× |
| Symfony Routing | compiled matcher | 202.60 | 561.97 | 519.27 | 1.779,458 | 3.47× |
| Phroute | dispatcher dựng lúc khởi động | 242.46 | 1.989,62 | 836.48 | 502,608 | 0.98× |
| wilaak/radix-router* | radix trie | 83.34 | 347.61 | 175.13 | 2.876,809 | 5.62× |
| piko/router* | radix trie | 120.36 | 802.12 | 351.19 | 1.246,692 | 2.43× |

`ryu-router` được đo bằng class đã sinh nạp từ cache, tương đương
`cachedDispatcher()` của FastRoute và compiled matcher của Symfony.
`Router::fromCache()` cộng thêm một lớp object (~20 ns); vẫn là lựa chọn PHP nhanh
nhất ở route động.

\* `wilaak/radix-router` và `piko/router` là radix trie: dùng `:id` (không regex)
và không có chế độ compile ra file, nên trie được dựng một lần rồi đo
`lookup()` / `resolve()`. Gencode vẫn nhanh hơn: ~1,3× static và ~1,6× dynamic so
với wilaak, ~1,9× / 3,7× so với piko — dù radix bỏ luôn bước kiểm tra chữ số.
Radix thắng trên JS/Go vì runtime JIT/compile vòng walk; trong PHP userland chi
phí pointer-chasing của interpreter lớn hơn `switch` đã sinh.

Với route 3 tham số, phần codegen của `composer bench` cho:

| static | dynamic | 3 params | miss |
|---:|---:|---:|---:|
| 61.67 | 223.33 | 248.53 | 126.21 |

Chi phí compile: **2.118 dòng / 84.7 KB**, compile + ghi **~4.5 ms**.

PHP JIT: với `opcache.jit=tracing` và buffer 128 MB, cùng dispatcher đo được
**48.62 / 205.93 / 228.62 / 109.45 ns** (static / dynamic / 3 params / miss).
JIT mặc định tắt; nên bật ở production nếu host cho phép.

### So sánh đa ngôn ngữ

Cùng workload, mỗi thư viện ở chế độ mạnh nhất. Runtime và mô hình bộ nhớ khác
nhau, nên xem đây là bối cảnh tham khảo.

| Scenario | Thư viện | Ngôn ngữ | ns/op | ops/sec |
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

Đọc số:

- ryu-router là router **PHP** nhanh nhất ở static, dynamic và miss.
- Ở route động, ryu chậm hơn chi khoảng 1.4× và chậm hơn find-my-way trên Bun/Node
  khoảng 1.5×; nhanh hơn Hono trên Node, Symfony, Spring, FastRoute, Phroute và
  actix-router như đang đo.
- Hono trên Bun thắng static/miss vì các path đó rút gọn thành tra hash nội tuyến;
  runtime JIT có lợi thế cấu trúc ở đó.
- Dòng dynamic của actix-router gồm dựng `Url`/`Path` mỗi lookup, giống actix-web
  mỗi request; chỉ riêng matcher sẽ nhanh hơn con số này.
- Spring quét tuần tự 201 pattern đã parse, đúng như cách Spring MVC match khi
  không có index.

### Chạy lại

```bash
composer install
composer bench            # PHP, radix, codegen, Node/Bun/Go/Rust/Java
```

---

## Test và CI

```bash
composer test             # PHPUnit: 74 test, 300 assertion
```

CI chạy `composer validate --strict` và bộ test trên PHP 8.1, 8.2, 8.3 và 8.4
(xem `.github/workflows/ci.yml`).

---

## Cấu trúc project

```
src/
  Router.php                    đăng ký route + dispatch + cache
  RouteParser.php               parser pattern tương thích FastRoute
  DataGenerator/RouteTable.php  bảng route lúc compile (hash map + cây segment)
  CodeGenerator.php             sinh dispatcher PHP native
  Dispatcher/Dispatcher.php     facade trên dispatcher đã sinh
  Cache.php                     ghi/nạp file PHP atomic, kiểm tra export
  Exception/                    BadRouteException, CacheException
tests/                          bộ test PHPUnit
benchmarks/                     benchmark PHP, đa ngôn ngữ và compile
```

---

## FAQ

**Thay thế FastRoute trực tiếp được không?**
Cú pháp route, các hằng `FOUND` / `NOT_FOUND` / `METHOD_NOT_ALLOWED` và hình dạng
kết quả giống nhau. Dispatcher được sinh sẵn thay vì dựng lúc chạy.

**Có tách query string không?**
Không. Hãy truyền pathname. `?query` và `#fragment` không thuộc route và không
bao giờ được matcher diễn giải.

**Có decode `%20` / `%2F` không?**
Không. `$vars` chứa đúng bytes trong path; nếu cần giá trị đã decode thì decode
trước khi dispatch.

**Dấu `/` cuối có phân biệt không?**
Có. `/dir` và `/dir/` là hai route khác nhau.

**Dùng closure làm handler được không?**
Không. Handler được lưu trong PHP sinh ra nên phải export được: string
(`'user.show'`) hoặc array của scalar (`[PostController::class, 'show']`).
Closure, object invokable và mọi array chứa object đều ném `CacheException` —
kể cả khi chỉ gọi `dispatch()`, vì dispatch cũng compile bảng route. Router chỉ
trả handler về; hãy resolve nó trong container của bạn. Xem
[Handler](#handler-string-hoặc-array-không-phải-closure).

**Thêm route sau `fromCache()` được không?**
Không. Cache lưu bảng đã compile, không lưu danh sách route gốc. Router nạp từ
cache là chỉ-đọc và ném `LogicException` nếu bạn thử thêm route.

**Có hỗ trợ PSR-7 / PSR-15 không?**
Router trả array; adapter PSR-7/PSR-15 nhỏ nhưng không đóng gói kèm.

---

## Giấy phép

MIT. Xem [LICENSE](LICENSE).
