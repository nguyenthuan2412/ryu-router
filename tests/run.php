<?php

declare(strict_types=1);

error_reporting(E_ALL);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ryra\\Core\\Route\\';

    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require $file;
    }
});

use Ryra\Core\Route\CodeGenerator;
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Exception\BadRouteException;
use Ryra\Core\Route\Exception\CacheException;
use Ryra\Core\Route\Exception\MethodNotAllowedException;
use Ryra\Core\Route\Exception\MissingParameterException;
use Ryra\Core\Route\Exception\NotFoundException;
use Ryra\Core\Route\Exception\UnknownRouteException;
use Ryra\Core\Route\Router;

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, mixed $actual, mixed $expected): void
{
    global $passed, $failed, $failures;

    if ($actual === $expected) {
        ++$passed;

        return;
    }

    ++$failed;
    $failures[] = sprintf(
        "%s\n    expected: %s\n    actual:   %s",
        $name,
        var_export($expected, true),
        var_export($actual, true),
    );
}

function checkThrows(string $name, string $class, callable $callback): void
{
    global $failed, $failures;

    try {
        $callback();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }

        ++$failed;
        $failures[] = sprintf('%s: threw %s instead of %s (%s)', $name, $exception::class, $class, $exception->getMessage());

        return;
    }

    ++$failed;
    $failures[] = $name . ': nothing thrown';
}

// ---------------------------------------------------------------- static routes

$router = new Router();
$router->get('/', 'root');
$router->get('/users', 'users');
$router->post('/users', 'create');

$result = $router->dispatch('GET', '/');
check('static: status', $result[0], Dispatcher::FOUND);
check('static: handler', $result[1], 'root');
check('static: vars', $result[2], []);

check('static: post', $router->dispatch('POST', '/users')[1], 'create');
check('static: method is case-insensitive', $router->dispatch('get', '/users')[1], 'users');

// ---------------------------------------------------------------- params

$router = new Router();
$router->get('/user/{id:\d+}', 'user');
$router->get('/posts/{year:\d{4}}/{slug}', 'post');

$result = $router->dispatch('GET', '/user/42');
check('param: status', $result[0], Dispatcher::FOUND);
check('param: vars', $result[2], ['id' => '42']);
check('param: handler', $result[1], 'user');
check('param: constraint rejected', $router->dispatch('GET', '/user/abc')[0], Dispatcher::NOT_FOUND);

check(
    'param: nested constraint',
    $router->dispatch('GET', '/posts/2024/hello')[2],
    ['year' => '2024', 'slug' => 'hello'],
);

// ---------------------------------------------------------------- optional segments

$router = new Router();
$router->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive');

check('optional: none', $router->dispatch('GET', '/archive')[2], []);
check('optional: year', $router->dispatch('GET', '/archive/2024')[2], ['year' => '2024']);
check('optional: month', $router->dispatch('GET', '/archive/2024/07')[2], ['year' => '2024', 'month' => '07']);
check('optional: rejects bad year', $router->dispatch('GET', '/archive/24')[0], Dispatcher::NOT_FOUND);

// ---------------------------------------------------------------- precedence / backtracking

$router = new Router();
$router->get('/users/new', 'new');
$router->get('/users/{id}', 'show');
$router->get('/users/{id:\d+}/edit', 'edit');

check('precedence: static wins', $router->dispatch('GET', '/users/new')[1], 'new');
check('precedence: param', $router->dispatch('GET', '/users/newish')[1], 'show');
check('precedence: edit', $router->dispatch('GET', '/users/42/edit')[1], 'edit');

$router = new Router();
$router->get('/a/b/{x:\d+}', 'digits');
$router->get('/a/{y}/c', 'letters');

$result = $router->dispatch('GET', '/a/b/c');
check('backtracking: status', $result[0], Dispatcher::FOUND);
check('backtracking: handler', $result[1], 'letters');
check('backtracking: vars', $result[2], ['y' => 'b']);

// ---------------------------------------------------------------- catch-all

$router = new Router();
$router->get('/files/{path:.+}', 'files');
$router->get('/assets/{*path}', 'assets');
$router->get('/files/special', 'special');

check('catch-all: vars', $router->dispatch('GET', '/files/a/b/c.txt')[2], ['path' => 'a/b/c.txt']);
check('catch-all: rejects empty with .+', $router->dispatch('GET', '/files')[0], Dispatcher::NOT_FOUND);
check('catch-all: {*path} shorthand', $router->dispatch('GET', '/assets/x/y')[2], ['path' => 'x/y']);
check('catch-all: static beats catch-all', $router->dispatch('GET', '/files/special')[1], 'special');

// ---------------------------------------------------------------- HEAD / 405 / ANY

$router = new Router();
$router->get('/thing', 'get');
$router->post('/thing', 'post');
$router->any('/any', 'any');
$router->any('/p', 'any-p');
$router->post('/p', 'post-p');
$router->get('/explicit-head', 'get-head');
$router->head('/explicit-head', 'head-head');

check('HEAD falls back to GET', $router->dispatch('HEAD', '/thing')[1], 'get');
check('HEAD explicit route wins', $router->dispatch('HEAD', '/explicit-head')[1], 'head-head');

$result = $router->dispatch('DELETE', '/thing');
check('405: status', $result[0], Dispatcher::METHOD_NOT_ALLOWED);
check('405: allowed methods', $result[1], ['GET', 'POST', 'HEAD']);

check('ANY: other method', $router->dispatch('DELETE', '/any')[1], 'any');
check('specific method beats ANY', $router->dispatch('POST', '/p')[1], 'post-p');

// ---------------------------------------------------------------- middleware & groups

$log = [];
$router = new Router();

$router->setHandlerResolver(static function (string $name) use (&$log): mixed {
    return match ($name) {
        'global_mw' => static function (array $vars, callable $next) use (&$log): mixed {
            $log[] = 'global';

            return $next($vars);
        },
        'group_mw' => static function (array $vars, callable $next) use (&$log): mixed {
            $log[] = 'group';

            return $next($vars);
        },
        'ping_handler' => static function (array $vars) use (&$log): string {
            $log[] = 'handler';

            return 'pong';
        },
        'v1_user' => static fn (array $vars): string => 'v1-user-' . $vars['id'],
        default => $name,
    };
});

$router->middleware('global_mw');

$router->group('/api', static function (Router $group): void {
    $group->get('/ping', 'ping_handler');
}, ['group_mw']);

$router->group('/v1', static function (Router $group): void {
    $group->group('/users', static function (Router $nested): void {
        $nested->get('/{id}', 'v1_user');
    });
});

check('middleware: result', $router->run('GET', '/api/ping'), 'pong');
check('middleware: order', $log, ['global', 'group', 'handler']);
check('groups: nested prefixes', $router->run('GET', '/v1/users/7'), 'v1-user-7');

// ---------------------------------------------------------------- URL generation

$router = new Router();
$router->get('/user/{id:\d+}', 'h')->name('user');
$router->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'h')->name('archive');
$router->get('/files/{*path}', 'h')->name('files');
$router->get('/u/{name}', 'h')->name('u');

check('url: simple', $router->url('user', ['id' => 42]), '/user/42');
check('url: optional none', $router->url('archive'), '/archive');
check('url: optional year', $router->url('archive', ['year' => '2024']), '/archive/2024');
check('url: optional month', $router->url('archive', ['year' => '2024', 'month' => '07']), '/archive/2024/07');
check('url: catch-all keeps slashes', $router->url('files', ['path' => 'a/b c']), '/files/a/b%20c');
check('url: encodes segment', $router->url('u', ['name' => 'a b']), '/u/a%20b');
checkThrows('url: missing parameter', MissingParameterException::class, static fn () => $router->url('user'));
checkThrows('url: unknown name', UnknownRouteException::class, static fn () => $router->url('nope'));

// ---------------------------------------------------------------- direct dispatcher

$router = new Router();
$router->get('/d/{id}', 'h');
$data = $router->getData();
$dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);

check('direct dispatcher: vars', $dispatcher->dispatch('GET', '/d/5')[2], ['id' => '5']);

// ---------------------------------------------------------------- compiled file + cache

$cacheFile = sys_get_temp_dir() . '/ryra_route_test_' . getmypid() . '.php';
@unlink($cacheFile);
@unlink($cacheFile . '.dispatcher.php');

$router = new Router();
$router->get('/cached/static', 'static_handler')->name('cached');
$router->get('/cached/{id:\d+}', 'show_handler');
$router->cacheTo($cacheFile);

check('cache: data file created', is_file($cacheFile), true);
check('cache: dispatcher file created', is_file($cacheFile . '.dispatcher.php'), true);

$loaded = Router::fromCache($cacheFile);
$loaded->setHandlerResolver(static fn (string $id): Closure => static fn (array $vars): string => $id . ':' . ($vars['id'] ?? ''));

check('cache: static status', $loaded->dispatch('GET', '/cached/static')[0], Dispatcher::FOUND);
check('cache: static run', $loaded->run('GET', '/cached/static'), 'static_handler:');
check('cache: dynamic run', $loaded->run('GET', '/cached/9'), 'show_handler:9');
check('cache: url generation', $loaded->url('cached'), '/cached/static');

$manualCodeFile = $cacheFile . '.manual.php';
@unlink($manualCodeFile);
$router->useCodegen($manualCodeFile);
check('useCodegen: file created', is_file($manualCodeFile), true);
check('useCodegen: dispatch works', $router->dispatch('GET', '/cached/9')[0], Dispatcher::FOUND);
@unlink($manualCodeFile);

$closureRouter = new Router();
$closureRouter->get('/x', static fn (): string => 'x');
checkThrows('cache: closures rejected', CacheException::class, static fn () => $closureRouter->cacheTo($cacheFile . '.boom'));
checkThrows('dispatcher: closures rejected', CacheException::class, static function () use ($closureRouter): void {
    new Dispatcher($closureRouter->getData()['static'], $closureRouter->getData()['trees']);
});

@unlink($cacheFile);
@unlink($cacheFile . '.dispatcher.php');
@unlink($cacheFile . '.boom');
@unlink($cacheFile . '.boom.dispatcher.php');

// ---------------------------------------------------------------- duplicates / invalid routes

$router = new Router();
$router->get('/dup', 'a');
checkThrows('duplicate static route', BadRouteException::class, static function () use ($router): void {
    $router->get('/dup', 'b');
    $router->getData();
});

$router = new Router();
$router->get('/d/{id}', 'a');
checkThrows('conflicting parameter shape', BadRouteException::class, static function () use ($router): void {
    $router->get('/d/{name}', 'b');
    $router->getData();
});

checkThrows('mixed segment placeholder rejected', BadRouteException::class, static function (): void {
    $router = new Router();
    $router->get('/user-{id}.html', 'h');
    $router->getData();
});

checkThrows('catch-all must be last', BadRouteException::class, static function (): void {
    $router = new Router();
    $router->get('/a/{path:.+}/b', 'h');
    $router->getData();
});

checkThrows('optional segment not at end', BadRouteException::class, static function (): void {
    $router = new Router();
    $router->get('/a[/b]/c', 'h');
    $router->getData();
});

checkThrows('duplicate route name', BadRouteException::class, static function (): void {
    $router = new Router();
    $router->get('/a', 'h')->name('n');
    $router->get('/b', 'h')->name('n');
    $router->getData();
});

// ---------------------------------------------------------------- multiple constraints

$router = new Router();
$router->get('/multi/{id:\d+}', 'digits');
$router->get('/multi/{slug:[a-z]+}', 'letters');

check('multi constraint: digits', $router->dispatch('GET', '/multi/42')[1], 'digits');
check('multi constraint: letters', $router->dispatch('GET', '/multi/abc')[1], 'letters');

// ---------------------------------------------------------------- URI handling

$router = new Router();
$router->get('/café/{name}', 'cafe');
$router->get('/dir/', 'slash');
$router->get('/dir', 'noslash');
$router->get('/w/{x}/', 'wslash');

check('uri: decode + strip query', $router->dispatch('GET', '/caf%C3%A9/%C3%B4ng?x=1')[2], ['name' => 'ông']);
check('uri: no trailing slash', $router->dispatch('GET', '/dir')[1], 'noslash');
check('uri: trailing slash kept distinct', $router->dispatch('GET', '/dir/')[1], 'slash');
check('uri: param with trailing slash', $router->dispatch('GET', '/w/v/')[2], ['x' => 'v']);

// ---------------------------------------------------------------- error handlers

$router = new Router();
$router->get('/exists', 'h');
$router->onNotFound(static fn (string $method, string $uri): string => 'nf:' . $method . ':' . $uri);
$router->onMethodNotAllowed(static fn (string $method, string $uri, array $allowed): string => '405:' . implode(',', $allowed));

check('not found handler', $router->run('GET', '/nope'), 'nf:GET:/nope');
check('method not allowed handler', $router->run('POST', '/exists'), '405:GET,HEAD');

checkThrows('throws NotFoundException', NotFoundException::class, static function (): void {
    (new Router())->run('GET', '/missing');
});

checkThrows('throws MethodNotAllowedException', MethodNotAllowedException::class, static function (): void {
    $router = new Router();
    $router->get('/y', 'h');
    $router->run('POST', '/y');
});

// ---------------------------------------------------------------- generated dispatcher parity

$router = new Router();
$router->get('/', 'home');
$router->get('/users/new', 'new_user');
$router->get('/users/{id:\d+}', 'show_user');
$router->get('/users/{id:\d+}/edit', 'edit_user');
$router->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive');
$router->get('/files/{path:.+}', 'files');
$router->get('/a/b/{x:\d+}', 'digits');
$router->get('/a/{y}/c', 'letters');
$router->get('/multi/{id:\d+}', 'multi_digits');
$router->get('/multi/{slug:[a-z]+}', 'multi_letters');
$router->post('/users/{id:\d+}', 'update_user');
$router->any('/any', 'any_handler');

$data = $router->getData();
$tempDispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);

$codeFile = sys_get_temp_dir() . '/ryra_route_codegen_' . getmypid() . '.php';
@unlink($codeFile);

$generatedClass = (new CodeGenerator($data))->write($codeFile);
require $codeFile;

/** @var object $compiled */
$compiled = new $generatedClass();

$codegenCases = [
    ['GET', '/'],
    ['GET', '/users/new'],
    ['GET', '/users/42'],
    ['GET', '/users/42/edit'],
    ['GET', '/users/abc'],
    ['GET', '/archive'],
    ['GET', '/archive/2024'],
    ['GET', '/archive/2024/07'],
    ['GET', '/files/a/b/c.txt'],
    ['GET', '/files'],
    ['GET', '/a/b/c'],
    ['GET', '/a/b/42'],
    ['GET', '/multi/42'],
    ['GET', '/multi/abc'],
    ['POST', '/users/42'],
    ['DELETE', '/any'],
    ['HEAD', '/users/42'],
    ['GET', '/missing'],
    ['PATCH', '/users/42'],
];

foreach ($codegenCases as [$method, $uri]) {
    check(
        sprintf('codegen parity: %s %s', $method, $uri),
        json_encode($compiled->dispatch($method, $uri)),
        json_encode($tempDispatcher->dispatch($method, $uri)),
    );
}

@unlink($codeFile);

// ---------------------------------------------------------------- cleanup temp dispatchers

foreach (glob(sys_get_temp_dir() . '/ryra_route_*.php') ?: [] as $tempFile) {
    @unlink($tempFile);
}

// ---------------------------------------------------------------- summary

echo "\n";

foreach ($failures as $failure) {
    echo "FAIL: {$failure}\n\n";
}

printf("Passed: %d, Failed: %d\n", $passed, $failed);

exit($failed === 0 ? 0 : 1);
