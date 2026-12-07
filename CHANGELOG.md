# Changelog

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
