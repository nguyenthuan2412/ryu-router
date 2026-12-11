# Changelog

## [1.1.2] - 2026-12-11

### Fixed

- Handler parameters on `Router` (`addRoute()`, `match()`, every verb helper and
  `any()`) and on `RouteTable::addRoute()` are typed `string|array` instead of
  `mixed`. A closure is now rejected at the call site with `TypeError` instead
  of being stored and failing later with `CacheException`; an array containing
  an object still passes the type and is rejected with `CacheException` when
  the tables are compiled.
- README (EN/VI) documents the handler contract as one runnable `index.php`:
  register `[PostController::class, 'show']`, dispatch, switch on the result and
  resolve the handler without a service container.

## [1.1.1] - 2026-12-11

### Changed

- Benchmarks are consolidated into one entry point, `benchmarks/run.php`
  (`composer bench`), covering PHP routers, radix/trie routers, codegen cost and
  the cross-language comparison.
- `wilaak/radix-router` and `piko/router` are included in the PHP table as
  parameter-only radix routers (`:id`, no regex, no compiled-file mode).
- README benchmark tables refreshed. No runtime or API changes.

## [1.1.0] - 2026-12-11

**Minimal router API — register, dispatch, compile.** This replaces the 1.0.0
API before it had public users, so the breaking changes ship inside the 1.x
line.

### Removed

- `run()`, middleware, `setHandlerResolver()`, `onNotFound()` and
  `onMethodNotAllowed()`.
- `group()`, `name()` and `url()`.
- `setDecodeUri()` and URI normalisation inside `dispatch()`.
- `NotFoundException`, `MethodNotAllowedException`, `MissingParameterException`
  and `UnknownRouteException`.

### Changed

- `dispatch()` expects a canonical upper-case method and a clean pathname: no
  query/fragment stripping, no percent-decoding, no leading-slash fix and no
  method casing.
- `Router` now stores only method(s), pattern and handler.
- The `FOUND` result is now `[FOUND, handler, vars]`; the always-empty
  `middleware` slot was removed.
- Generated code drops from 3,036 lines / 111.3 KB to 2,118 lines / 84.7 KB:
  terminal parameter checks are folded into the depth check, and single-child
  static chains are emitted as one `&&` condition instead of nested switches.
- Compiled cache files from 1.x are incompatible (result shape and generated
  code changed). Rebuild them with `cacheTo()` after upgrading.

### Fixed

- Routes registered after the first `dispatch()`/`cacheTo()` are no longer
  silently ignored: the memoised route tables, dispatcher and codegen dispatcher
  are invalidated whenever a route is added.
- Registering a route on a router created with `Router::fromCache()` throws a
  descriptive `LogicException` instead of silently dropping the route (the route
  list is not part of the compiled cache).

## [1.0.0] - 2026-12-07

First stable release of **ryu-router** (formerly `ryra-router` / `ryra/route`).

### Added

- FastRoute-compatible route syntax: static routes, `{param}`, `{param:regex}`, optional trailing segments (`[/{x}]`), catch-alls (`{path:.+}` and `{*path}`).
- Compile-time route tables: static routes become hash lookups, dynamic routes become a segment tree emitted as native PHP `switch`/`if` code.
- Fast-path checks for common constraints (`\d+`, `[0-9]+`, `\d*`, `\d{N}`, `[0-9]{N}`) that avoid PCRE entirely.
- `Router` facade: verb helpers (`get`/`post`/`put`/`patch`/`delete`/`options`/`head`), `any()`, `match()`, groups with shared middleware, named routes and `url()` generation.
- Handler resolution: `setHandlerResolver()`, plus `Class@method`, `Class::method`, invokable classes and callables.
- Request hooks: `onNotFound()`, `onMethodNotAllowed()`, `setDecodeUri()`, and the FastRoute-compatible result contract (`FOUND` / `NOT_FOUND` / `METHOD_NOT_ALLOWED`).
- Production compilation: `cacheTo()`, `fromCache()`, `cached()`, `codegenTo()`, `useCodegen()`; generated files are written atomically and OPcache-invalidated.
- Compile-time validation: duplicate routes, conflicting parameter shapes, non-final catch-alls, optional segments not at the end, empty/invalid constraints, duplicate placeholder names, and excessive path depth.
- PHPUnit test suite (`composer test`) with a CI matrix for PHP 8.1–8.4.
- English (`README.md`) and Vietnamese (`README.vi.md`) documentation, plus PHP and cross-language benchmarks.

### Fixed

- Duplicate placeholder names in one pattern (e.g. `/x/{id}/{id}`) are now rejected with `BadRouteException`. Previously the last captured value silently overwrote the first.
- Invalid parameter constraints now report the underlying PCRE error instead of `Internal error.`

### Changed

- Package renamed from `ryra/route` to `nguyenthuan2412/ryu-router`; namespace changed from `Ryra\Core\Route` to `Ryu\Route`.
- Repository moved to <https://github.com/nguyenthuan2412/ryu-router> and made public.
