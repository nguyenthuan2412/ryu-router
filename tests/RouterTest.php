<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\BadRouteException;
use Ryu\Route\Router;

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

    public function testManyStaticSiblingsDispatchCorrectly(): void
    {
        $router = new Router();

        for ($i = 0; $i < 40; ++$i) {
            $router->get('/api/v1/resource' . $i . '/{id:\d+}', 'r' . $i);
        }

        for ($i = 0; $i < 40; ++$i) {
            $result = $router->dispatch('GET', '/api/v1/resource' . $i . '/' . (100 + $i));

            self::assertSame(Dispatcher::FOUND, $result[0]);
            self::assertSame('r' . $i, $result[1]);
            self::assertSame(['id' => (string) (100 + $i)], $result[2]);
        }

        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/api/v1/resource404/1')[0]);
    }

    public function testStaticBranchFallsBackToParameterAndEmptySegment(): void
    {
        $router = new Router();

        for ($i = 0; $i < 20; ++$i) {
            $router->get('/a/static' . $i . '/{x:\d+}', 's' . $i);
        }

        $router->get('/a/b/{x:\d+}', 'digits');
        $router->get('/a/{y}/c', 'letters');
        $router->get('/a//{x:\d+}', 'empty-segment');

        self::assertSame('digits', $router->dispatch('GET', '/a/b/5')[1]);

        // A static hit whose subtree rejects the constraint must fall through
        // to the parameter branch, preserving backtracking.
        $result = $router->dispatch('GET', '/a/b/c');
        self::assertSame('letters', $result[1]);
        self::assertSame(['y' => 'b'], $result[2]);

        self::assertSame('empty-segment', $router->dispatch('GET', '/a//7')[1]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/a')[0]);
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

    public function testAllHttpVerbHelpers(): void
    {
        $router = (new Router())
            ->get('/r', 'get')
            ->post('/r', 'post')
            ->put('/r', 'put')
            ->patch('/r', 'patch')
            ->delete('/r', 'delete')
            ->options('/r', 'options')
            ->head('/r', 'head');

        self::assertSame('get', $router->dispatch('GET', '/r')[1]);
        self::assertSame('post', $router->dispatch('POST', '/r')[1]);
        self::assertSame('put', $router->dispatch('PUT', '/r')[1]);
        self::assertSame('patch', $router->dispatch('PATCH', '/r')[1]);
        self::assertSame('delete', $router->dispatch('DELETE', '/r')[1]);
        self::assertSame('options', $router->dispatch('OPTIONS', '/r')[1]);
        self::assertSame('head', $router->dispatch('HEAD', '/r')[1]);
    }

    public function testMatchRegistersMultipleMethods(): void
    {
        $router = (new Router())->match(['GET', 'POST'], '/m', 'm');

        self::assertSame('m', $router->dispatch('GET', '/m')[1]);
        self::assertSame('m', $router->dispatch('POST', '/m')[1]);
        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $router->dispatch('PUT', '/m')[0]);
    }

    public function testDispatchUsesThePathAsGiven(): void
    {
        $router = (new Router())->get('/u/{name}', 'h');

        // No query stripping.
        self::assertSame(['name' => '42?x=1'], $router->dispatch('GET', '/u/42?x=1')[2]);

        // No percent-decoding.
        self::assertSame(['name' => 'a%20b'], $router->dispatch('GET', '/u/a%20b')[2]);

        // No leading-slash fix.
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', 'u/42')[0]);

        // No method casing.
        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $router->dispatch('get', '/u/42')[0]);
    }

    public function testEmptyPathIsNotTheRootRoute(): void
    {
        $router = (new Router())->get('/', 'root');

        self::assertSame(Dispatcher::FOUND, $router->dispatch('GET', '/')[0]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '')[0]);
    }

    public function testUnicodeAndTrailingSlashPaths(): void
    {
        $router = (new Router())
            ->get('/café/{name}', 'cafe')
            ->get('/dir/', 'slash')
            ->get('/dir', 'noslash')
            ->get('/w/{x}/', 'wslash');

        self::assertSame(['name' => 'ông'], $router->dispatch('GET', '/café/ông')[2]);
        self::assertSame('noslash', $router->dispatch('GET', '/dir')[1]);
        self::assertSame('slash', $router->dispatch('GET', '/dir/')[1]);
        self::assertSame(['x' => 'v'], $router->dispatch('GET', '/w/v/')[2]);
    }

    public function testCompiledCacheRoundTrip(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ryu_route_test_');

        try {
            $router = new Router();
            $router->get('/cached/{id:\d+}', 'handler');
            $router->cacheTo($file);

            $loaded = Router::fromCache($file);

            self::assertSame(Dispatcher::FOUND, $loaded->dispatch('GET', '/cached/7')[0]);
            self::assertSame(['id' => '7'], $loaded->dispatch('GET', '/cached/7')[2]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testDuplicateRoutesAreRejected(): void
    {
        $router = new Router();
        $router->get('/dup', 'a');
        $router->get('/dup', 'b');

        $this->expectException(BadRouteException::class);

        $router->getData();
    }

    public function testGetDispatcherIsMemoised(): void
    {
        $router = (new Router())->get('/x', 'h');

        self::assertSame($router->getDispatcher(), $router->getDispatcher());
    }

    public function testDuplicatePlaceholderNameIsRejected(): void
    {
        $router = (new Router())->get('/x/{id}/{id}', 'h');

        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('more than once');

        $router->getData();
    }

    public function testEmptyConstraintIsRejected(): void
    {
        $router = (new Router())->get('/x/{id:}', 'h');

        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('empty matching regex');

        $router->getData();
    }

    public function testInvalidConstraintMessageMentionsReason(): void
    {
        $router = (new Router())->get('/x/{id:[}', 'h');

        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('Invalid parameter constraint');

        $router->getData();
    }

    public function testConstraintSpanningSlashesBecomesCatchAll(): void
    {
        $router = (new Router())->get('/g/{p:[\s\S]+}', 'g');

        self::assertSame(Dispatcher::FOUND, $router->dispatch('GET', '/g/a/b')[0]);
        self::assertSame(['p' => 'a/b'], $router->dispatch('GET', '/g/a/b')[2]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/g')[0]);
    }

    public function testDigitStarConstraintAllowsEmptySegment(): void
    {
        $router = (new Router())->get('/s/{id:\d*}', 's');

        self::assertSame(['id' => '42'], $router->dispatch('GET', '/s/42')[2]);
        self::assertSame(['id' => ''], $router->dispatch('GET', '/s/')[2]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/s/abc')[0]);
    }

    public function testLengthChecksForFixedDigitConstraints(): void
    {
        $router = (new Router())
            ->get('/b/{id:[0-9]{2}}', 'b')
            ->get('/c/{id:\d{2,3}}', 'c');

        self::assertSame(Dispatcher::FOUND, $router->dispatch('GET', '/b/42')[0]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/b/4')[0]);
        self::assertSame(Dispatcher::FOUND, $router->dispatch('GET', '/c/123')[0]);
        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/c/1234')[0]);
    }

    public function testOptionalCatchAll(): void
    {
        $router = (new Router())->get('/files[/{path:.+}]', 'files');

        self::assertSame('files', $router->dispatch('GET', '/files')[1]);
        self::assertSame(['path' => 'a/b'], $router->dispatch('GET', '/files/a/b')[2]);
    }

    public function testStarCatchAllCapturesEmptyString(): void
    {
        $router = (new Router())->get('/w/{p:.*}', 'w');

        self::assertSame(['p' => ''], $router->dispatch('GET', '/w/')[2]);
        self::assertSame(['p' => ''], $router->dispatch('GET', '/w')[2]);
    }

    public function testDeepTrieRouteIsRejected(): void
    {
        $router = (new Router())
            ->get('/' . implode('/', array_fill(0, 260, 'x')) . '/{id}', 'h');

        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('too many path segments');

        $router->getData();
    }

    public function testNestedConstraintVariables(): void
    {
        $router = (new Router())->get('/posts/{year:\d{4}}/{slug}', 'post');

        self::assertSame(
            ['year' => '2024', 'slug' => 'hello'],
            $router->dispatch('GET', '/posts/2024/hello')[2],
        );
    }

    public function testOptionalSegmentRejectsConstraintMismatch(): void
    {
        $router = (new Router())->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive');

        self::assertSame(Dispatcher::NOT_FOUND, $router->dispatch('GET', '/archive/24')[0]);
    }

    public function testDeeperParameterisedRouteMatchesItsOwnPath(): void
    {
        $router = (new Router())
            ->get('/users/{id}', 'show')
            ->get('/users/{id:\d+}/edit', 'edit');

        self::assertSame('edit', $router->dispatch('GET', '/users/42/edit')[1]);
        self::assertSame('show', $router->dispatch('GET', '/users/42')[1]);
    }

    public function testWildcardShorthandCatchAll(): void
    {
        $router = (new Router())->get('/assets/{*path}', 'assets');

        self::assertSame(['path' => 'x/y'], $router->dispatch('GET', '/assets/x/y')[2]);
    }

    public function testExplicitHeadRouteBeatsGetFallback(): void
    {
        $router = (new Router())
            ->get('/thing', 'get')
            ->head('/thing', 'head');

        self::assertSame('head', $router->dispatch('HEAD', '/thing')[1]);
    }

    public function testSpecificMethodBeatsAnyMethod(): void
    {
        $router = (new Router())
            ->any('/p', 'any-p')
            ->post('/p', 'post-p');

        self::assertSame('post-p', $router->dispatch('POST', '/p')[1]);
        self::assertSame('any-p', $router->dispatch('DELETE', '/p')[1]);
    }

    public function testUrlEncodingIsNotDecoded(): void
    {
        $router = (new Router())->get('/files/{path:.+}', 'files');

        // Encoded slashes are not treated as path separators: the value is kept
        // exactly as given and the caller is responsible for decoding.
        self::assertSame(['path' => 'a%2Fb'], $router->dispatch('GET', '/files/a%2Fb')[2]);
    }

    public function testConflictingParameterShapeIsRejected(): void
    {
        $router = (new Router())
            ->get('/d/{id}', 'a')
            ->get('/d/{name}', 'b');

        $this->expectException(BadRouteException::class);

        $router->getData();
    }

    public function testMixedSegmentPlaceholderIsRejected(): void
    {
        $router = (new Router())->get('/user-{id}.html', 'h');

        $this->expectException(BadRouteException::class);

        $router->getData();
    }

    public function testCatchAllMustBeFinalSegment(): void
    {
        $router = (new Router())->get('/a/{path:.+}/b', 'h');

        $this->expectException(BadRouteException::class);

        $router->getData();
    }

    public function testMultipleConstraintsAtSamePosition(): void
    {
        $router = (new Router())
            ->get('/multi/{id:\d+}', 'digits')
            ->get('/multi/{slug:[a-z]+}', 'letters');

        self::assertSame('digits', $router->dispatch('GET', '/multi/42')[1]);
        self::assertSame('letters', $router->dispatch('GET', '/multi/abc')[1]);
    }

    public function testRoutesRegisteredAfterFirstDispatchAreStillMatched(): void
    {
        $router = (new Router())->get('/a', 'a');

        self::assertSame('a', $router->dispatch('GET', '/a')[1]);

        $router->get('/b', 'b');

        self::assertSame('b', $router->dispatch('GET', '/b')[1]);
    }

    public function testCacheWrittenAfterLateRegistrationContainsEveryRoute(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ryu_late_cache_');

        try {
            $router = (new Router())->get('/first', 'first');
            $router->dispatch('GET', '/first');
            $router->get('/second', 'second');
            $router->cacheTo($file);

            $loaded = Router::fromCache($file);

            self::assertSame('first', $loaded->dispatch('GET', '/first')[1]);
            self::assertSame('second', $loaded->dispatch('GET', '/second')[1]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testRegisteringRoutesOnCacheLoadedRouterThrows(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ryu_from_cache_mutate_');

        try {
            (new Router())->get('/cached', 'h')->cacheTo($file);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('loaded from cache');

            Router::fromCache($file)->get('/extra', 'h');
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testAnyMethodStringIsNormalized(): void
    {
        $router = (new Router())->match(['ANY'], '/alias', 'h');

        self::assertSame('h', $router->dispatch('PATCH', '/alias')[1]);
    }

    public function testEmptyMethodListIsRejected(): void
    {
        $this->expectException(BadRouteException::class);
        $this->expectExceptionMessage('no HTTP method');

        (new Router())->match([], '/x', 'h')->getData();
    }
}
