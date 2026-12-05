<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Exception\BadRouteException;
use Ryra\Core\Route\Exception\MethodNotAllowedException;
use Ryra\Core\Route\Router;

final class RouterTest extends TestCase
{
    public function testStaticRoute(): void
    {
        $router = (new Router())->get('/users', 'users');

        $result = $router->dispatch('GET', '/users');

        self::assertSame(Dispatcher::FOUND, $result[0]);
        self::assertSame('users', $result[1]);
        self::assertSame([], $result[2]);
    }

    public function testParameterisedRouteAndConstraint(): void
    {
        $router = (new Router())->get('/user/{id:\d+}', 'user');

        $result = $router->dispatch('GET', '/user/42');

        self::assertSame(Dispatcher::FOUND, $result[0]);
        self::assertSame(['id' => '42'], $result[2]);

        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/user/abc')[0]);
    }

    public function testOptionalSegments(): void
    {
        $router = (new Router())->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive');

        self::assertSame([], $router->dispatch('GET', '/archive')[2]);
        self::assertSame(['year' => '2024'], $router->dispatch('GET', '/archive/2024')[2]);
        self::assertSame(
            ['year' => '2024', 'month' => '07'],
            $router->dispatch('GET', '/archive/2024/07')[2],
        );
    }

    public function testStaticSegmentBeatsParameter(): void
    {
        $router = (new Router())
            ->get('/users/new', 'new')
            ->get('/users/{id}', 'show');

        self::assertSame('new', $router->dispatch('GET', '/users/new')[1]);
        self::assertSame('show', $router->dispatch('GET', '/users/42')[1]);
    }

    public function testBacktracksWhenConstraintRejects(): void
    {
        $router = (new Router())
            ->get('/a/b/{x:\d+}', 'digits')
            ->get('/a/{y}/c', 'letters');

        $result = $router->dispatch('GET', '/a/b/c');

        self::assertSame(Dispatcher::FOUND, $result[0]);
        self::assertSame('letters', $result[1]);
        self::assertSame(['y' => 'b'], $result[2]);
    }

    public function testCatchAll(): void
    {
        $router = (new Router())
            ->get('/files/{path:.+}', 'catch')
            ->get('/files/special', 'special');

        self::assertSame(['path' => 'a/b/c.txt'], $router->dispatch('GET', '/files/a/b/c.txt')[2]);
        self::assertSame('special', $router->dispatch('GET', '/files/special')[1]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/files')[0]);
    }

    public function testHeadFallsBackToGet(): void
    {
        $router = (new Router())->get('/thing', 'get');

        self::assertSame('get', $router->dispatch('HEAD', '/thing')[1]);
    }

    public function testMethodNotAllowedListsAllowedMethods(): void
    {
        $router = (new Router())
            ->get('/thing', 'get')
            ->post('/thing', 'post');

        $result = $router->dispatch('DELETE', '/thing');

        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $result[0]);
        self::assertSame(['GET', 'POST', 'HEAD'], $result[1]);
    }

    public function testAnyMethod(): void
    {
        $router = (new Router())->any('/any', 'any');

        self::assertSame('any', $router->dispatch('DELETE', '/any')[1]);
    }

    public function testUrlGeneration(): void
    {
        $router = (new Router())
            ->get('/user/{id:\d+}', 'user')->name('user')
            ->get('/archive[/{year:\d{4}}]', 'archive')->name('archive');

        self::assertSame('/user/42', $router->url('user', ['id' => 42]));
        self::assertSame('/archive', $router->url('archive'));
        self::assertSame('/archive/2024', $router->url('archive', ['year' => '2024']));
    }

    public function testMiddlewareRunsInOrder(): void
    {
        $log = [];
        $router = new Router();

        $router->setHandlerResolver(static function (string $name) use (&$log): mixed {
            return match ($name) {
                'global_mw' => static function (array $vars, callable $next) use (&$log): mixed {
                    $log[] = 'global';

                    return $next($vars);
                },
                'handler' => static function (array $vars) use (&$log): string {
                    $log[] = 'handler';

                    return 'pong';
                },
                default => $name,
            };
        });

        $router->middleware('global_mw');
        $router->get('/ping', 'handler');

        self::assertSame('pong', $router->run('GET', '/ping'));
        self::assertSame(['global', 'handler'], $log);
    }

    public function testCompiledCacheRoundTrip(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ryra_route_test_');

        try {
            $router = new Router();
            $router->get('/cached/{id:\d+}', 'handler')->name('cached');
            $router->cacheTo($file);

            $loaded = Router::fromCache($file);

            self::assertSame(Dispatcher::FOUND, $loaded->dispatch('GET', '/cached/7')[0]);
            self::assertSame(['id' => '7'], $loaded->dispatch('GET', '/cached/7')[2]);
            self::assertSame('/cached/7', $loaded->url('cached', ['id' => 7]));
        } finally {
            @unlink($file);
        }
    }

    public function testDuplicateRoutesAreRejected(): void
    {
        $router = new Router();
        $router->get('/dup', 'a');

        $this->expectException(BadRouteException::class);

        $router->get('/dup', 'b');
        $router->getData();
    }

    public function testRunThrowsMethodNotAllowed(): void
    {
        $router = (new Router())->get('/y', 'h');

        $this->expectException(MethodNotAllowedException::class);

        $router->run('POST', '/y');
    }
}
