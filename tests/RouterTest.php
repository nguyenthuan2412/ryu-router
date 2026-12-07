<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\BadRouteException;
use Ryu\Route\Exception\MethodNotAllowedException;
use Ryu\Route\Exception\MissingParameterException;
use Ryu\Route\Exception\UnknownRouteException;
use Ryu\Route\Router;
use Ryu\Route\Tests\Fixtures\Handlers;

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
        $file = tempnam(sys_get_temp_dir(), 'ryu_route_test_');

        try {
            $router = new Router();
            $router->get('/cached/{id:\d+}', 'handler')->name('cached');
            $router->cacheTo($file);

            $loaded = Router::fromCache($file);
            $loaded->setHandlerResolver(
                static fn (string $id): \Closure => static fn (array $vars): string => $id . ':' . ($vars['id'] ?? ''),
            );

            self::assertSame(Dispatcher::FOUND, $loaded->dispatch('GET', '/cached/7')[0]);
            self::assertSame(['id' => '7'], $loaded->dispatch('GET', '/cached/7')[2]);
            self::assertSame('/cached/7', $loaded->url('cached', ['id' => 7]));
            self::assertSame('handler:7', $loaded->run('GET', '/cached/7'));
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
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

    public function testAllHttpVerbHelpers(): void
    {
        $router = (new Router())
            ->get('/r', 'get')
            ->post('/r', 'post')
            ->put('/r', 'put')
            ->patch('/r', 'patch')
            ->delete('/r', 'delete')
            ->options('/r', 'options');

        self::assertSame('get', $router->dispatch('GET', '/r')[1]);
        self::assertSame('post', $router->dispatch('POST', '/r')[1]);
        self::assertSame('put', $router->dispatch('PUT', '/r')[1]);
        self::assertSame('patch', $router->dispatch('PATCH', '/r')[1]);
        self::assertSame('delete', $router->dispatch('DELETE', '/r')[1]);
        self::assertSame('options', $router->dispatch('OPTIONS', '/r')[1]);
    }

    public function testMatchRegistersMultipleMethods(): void
    {
        $router = (new Router())->match(['GET', 'POST'], '/m', 'm');

        self::assertSame('m', $router->dispatch('GET', '/m')[1]);
        self::assertSame('m', $router->dispatch('POST', '/m')[1]);
        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $router->dispatch('PUT', '/m')[0]);
    }

    public function testEmptyUriAndMissingLeadingSlashAreNormalized(): void
    {
        $router = (new Router())->get('', 'root');
        self::assertSame('root', $router->dispatch('GET', '')[1]);

        $router = (new Router())->get('users', 'users');
        self::assertSame('users', $router->dispatch('GET', 'users')[1]);
        self::assertSame('users', $router->dispatch('GET', '/users')[1]);
    }

    public function testDecodeUriCanBeDisabled(): void
    {
        $decoded = (new Router())->get('/u/{name}', 'h');
        self::assertSame(['name' => 'a b'], $decoded->dispatch('GET', '/u/a%20b')[2]);

        $raw = (new Router())->setDecodeUri(false)->get('/u/{name}', 'h');
        self::assertSame(['name' => 'a%20b'], $raw->dispatch('GET', '/u/a%20b')[2]);
    }

    public function testEncodedSlashIsDecodedBeforeMatching(): void
    {
        $router = (new Router())->get('/files/{path:.+}', 'files');

        self::assertSame(['path' => 'a/b'], $router->dispatch('GET', '/files/a%2Fb')[2]);
    }

    public function testQueryStringIsStrippedFromUri(): void
    {
        $router = (new Router())->get('/q', 'q');

        self::assertSame('q', $router->dispatch('GET', '/q?a=1#frag')[1]);
    }

    public function testHeadFallsBackToDynamicGetRoute(): void
    {
        $router = (new Router())->get('/d/{id:\d+}', 'show');

        $result = $router->dispatch('HEAD', '/d/5');

        self::assertSame(Dispatcher::FOUND, $result[0]);
        self::assertSame('show', $result[1]);
        self::assertSame(['id' => '5'], $result[2]);
    }

    public function testHeadOnlyRouteReportsHeadAsAllowed(): void
    {
        $router = (new Router())->head('/h', 'head');

        $result = $router->dispatch('GET', '/h');

        self::assertSame(Dispatcher::METHOD_NOT_ALLOWED, $result[0]);
        self::assertSame(['HEAD'], $result[1]);
    }

    public function testUrlIgnoresUnusedParameters(): void
    {
        $router = (new Router())
            ->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive')
            ->name('archive');

        self::assertSame(
            '/archive/2024',
            $router->url('archive', ['year' => '2024', 'unused' => 'x']),
        );
    }

    public function testUrlFallsBackToShortestVariantWhenOuterOptionalIsMissing(): void
    {
        $router = (new Router())
            ->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive')
            ->name('archive');

        self::assertSame('/archive', $router->url('archive', ['month' => '07']));
    }

    public function testNamingBeforeRegisteringRouteThrows(): void
    {
        $this->expectException(LogicException::class);

        (new Router())->name('orphan');
    }

    public function testRunThrowsWhenHandlerIsNotCallable(): void
    {
        $router = (new Router())->get('/x', 'unresolved_handler_id');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not callable');

        $router->run('GET', '/x');
    }

    public function testRunThrowsWhenMiddlewareIsNotCallable(): void
    {
        $router = new Router();
        $router->setHandlerResolver(static fn (string $id): mixed => $id === 'bad_mw'
            ? 'still-a-string'
            : static fn (array $vars): string => 'ok');
        $router->middleware('bad_mw');
        $router->get('/x', 'good_handler');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Middleware must be callable');

        $router->run('GET', '/x');
    }

    public function testRunReadsRequestFromServerGlobals(): void
    {
        $previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $previousUri = $_SERVER['REQUEST_URI'] ?? null;

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/g?ignored=1';

        try {
            $router = new Router();
            $router->setHandlerResolver(
                static fn (string $id): mixed => static fn (array $vars): string => 'globals',
            );

            self::assertSame('globals', $router->get('/g', 'h')->run());
        } finally {
            if ($previousMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $previousMethod;
            }

            if ($previousUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $previousUri;
            }
        }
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
        $router = (new Router())
            ->get('/files[/{path:.+}]', 'files')
            ->name('files');

        self::assertSame('files', $router->dispatch('GET', '/files')[1]);
        self::assertSame(['path' => 'a/b'], $router->dispatch('GET', '/files/a/b')[2]);
        self::assertSame('/files', $router->url('files'));
        self::assertSame('/files/a/b', $router->url('files', ['path' => 'a/b']));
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

    public function testAtAndScopeResolutionWithoutResolver(): void
    {
        $router = (new Router())
            ->get('/at', Handlers::class . '@ping')
            ->get('/scope', Handlers::class . '::staticPing');

        self::assertSame('ping:', $router->run('GET', '/at'));
        self::assertSame('static-ping', $router->run('GET', '/scope'));
    }

    public function testMethodLookupIsCaseInsensitive(): void
    {
        $router = (new Router())->get('/users', 'users');

        self::assertSame('users', $router->dispatch('get', '/users')[1]);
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

    public function testGroupMiddlewareOrderAndNestedPrefixes(): void
    {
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
                'v1_user' => static function (array $vars) use (&$log): string {
                    $log[] = 'handler';

                    return 'v1-user-' . $vars['id'];
                },
                default => $name,
            };
        });

        $router->middleware('global_mw');
        $router->group('/v1', static function (Router $group): void {
            $group->group('/users', static function (Router $nested): void {
                $nested->get('/{id}', 'v1_user');
            });
        }, ['group_mw']);

        self::assertSame('v1-user-7', $router->run('GET', '/v1/users/7'));
        self::assertSame(['global', 'group', 'handler'], $log);
    }

    public function testUrlEncodesCatchAllSegmentsAndSegments(): void
    {
        $router = (new Router())
            ->get('/files/{*path}', 'files')->name('files')
            ->get('/u/{name}', 'u')->name('u');

        self::assertSame('/files/a/b%20c', $router->url('files', ['path' => 'a/b c']));
        self::assertSame('/u/a%20b', $router->url('u', ['name' => 'a b']));
    }

    public function testUrlMissingParameterThrows(): void
    {
        $router = (new Router())->get('/user/{id}', 'user')->name('user');

        $this->expectException(MissingParameterException::class);

        $router->url('user');
    }

    public function testUrlUnknownRouteThrows(): void
    {
        $router = (new Router())->get('/x', 'h')->name('x');

        $this->expectException(UnknownRouteException::class);

        $router->url('nope');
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

    public function testDuplicateRouteNameIsRejected(): void
    {
        $router = new Router();
        $router->get('/a', 'h')->name('n');
        $router->get('/b', 'h')->name('n');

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

    public function testUnicodeAndTrailingSlashUris(): void
    {
        $router = (new Router())
            ->get('/café/{name}', 'cafe')
            ->get('/dir/', 'slash')
            ->get('/dir', 'noslash')
            ->get('/w/{x}/', 'wslash');

        self::assertSame(['name' => 'ông'], $router->dispatch('GET', '/caf%C3%A9/%C3%B4ng?x=1')[2]);
        self::assertSame('noslash', $router->dispatch('GET', '/dir')[1]);
        self::assertSame('slash', $router->dispatch('GET', '/dir/')[1]);
        self::assertSame(['x' => 'v'], $router->dispatch('GET', '/w/v/')[2]);
    }

    public function testCustomNotFoundHandler(): void
    {
        $router = (new Router())->get('/exists', 'h');
        $router->onNotFound(static fn (string $method, string $uri): string => 'nf:' . $method . ':' . $uri);

        self::assertSame('nf:GET:/nope', $router->run('GET', '/nope'));
    }

    public function testCustomMethodNotAllowedHandler(): void
    {
        $router = (new Router())->get('/exists', 'h');
        $router->onMethodNotAllowed(
            static fn (string $method, string $uri, array $allowed): string => '405:' . implode(',', $allowed),
        );

        self::assertSame('405:GET,HEAD', $router->run('POST', '/exists'));
    }
}
