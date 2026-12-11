<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use PHPUnit\Framework\TestCase;
use Ryu\Route\Cache;
use Ryu\Route\CodeGenerator;
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\CacheException;
use Ryu\Route\Router;
use TypeError;

final class CodeGeneratorTest extends TestCase
{
    public function testGeneratedDispatcherMatchesFacade(): void
    {
        $router = (new Router())
            ->get('/', 'home')
            ->get('/users/new', 'new_user')
            ->get('/users/{id:\d+}', 'show_user')
            ->get('/users/{id:\d+}/edit', 'edit_user')
            ->get('/archive[/{year:\d{4}}[/{month:\d{2}}]]', 'archive')
            ->get('/files/{path:.+}', 'files')
            ->get('/a/b/{x:\d+}', 'digits')
            ->get('/a/{y}/c', 'letters')
            ->get('/multi/{id:\d+}', 'multi_digits')
            ->get('/multi/{slug:[a-z]+}', 'multi_letters')
            ->post('/users/{id:\d+}', 'update_user')
            ->any('/any', 'any_handler');

        $data = $router->getData();
        $classic = new Dispatcher($data['static'], $data['trees']);

        $file = sys_get_temp_dir() . '/ryu_codegen_test_' . getmypid() . '.php';

        try {
            $class = (new CodeGenerator($data))->write($file);
            require $file;

            /** @var object $compiled */
            $compiled = new $class();

            $cases = [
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

            foreach ($cases as [$method, $uri]) {
                self::assertSame(
                    $classic->dispatch($method, $uri),
                    $compiled->dispatch($method, $uri),
                    sprintf('Mismatch for %s %s', $method, $uri),
                );
            }
        } finally {
            @unlink($file);
        }
    }

    public function testGeneratedDispatcherMatchesFacadeForParameterizedRoute(): void
    {
        $router = (new Router())->get('/posts/{year:\d{4}}/{slug}', 'show_post');

        $data = $router->getData();
        $classic = new Dispatcher($data['static'], $data['trees']);

        $generated = (new CodeGenerator($data))->generate();

        // \d{4} compiles to the fixed-length digit checker and the default
        // {slug} constraint to a non-empty check: no PCRE in the hot path.
        self::assertStringNotContainsString('preg_match(', $generated['code']);

        $file = sys_get_temp_dir() . '/ryu_codegen_param_' . getmypid() . '.php';

        try {
            file_put_contents($file, $generated['code']);

            /** @var class-string $class */
            $class = require $file;
            $compiled = new $class();

            $cases = [
                ['GET', '/posts/2024/hello-world'],
                ['GET', '/posts/1999/x'],
                ['GET', '/posts/24/hello'],
                ['GET', '/posts/20245/hello'],
                ['GET', '/posts/2024'],
                ['GET', '/posts/2024/'],
                ['GET', '/posts//hello'],
                ['GET', '/posts/2024/a/b'],
                ['HEAD', '/posts/2024/hello'],
                ['POST', '/posts/2024/hello'],
            ];

            foreach ($cases as [$method, $uri]) {
                self::assertSame(
                    $classic->dispatch($method, $uri),
                    $compiled->dispatch($method, $uri),
                    sprintf('Mismatch for %s %s', $method, $uri),
                );
            }

            self::assertSame(
                [Dispatcher::FOUND, 'show_post', ['year' => '2024', 'slug' => 'hello-world']],
                $compiled->dispatch('GET', '/posts/2024/hello-world'),
            );
        } finally {
            @unlink($file);
        }
    }

    public function testRouterRejectsClosureAtRegistration(): void
    {
        $this->expectException(TypeError::class);
        $this->expectExceptionMessageMatches('~array\|string~');

        (new Router())->get('/posts/{year:\d{4}}/{slug}', static fn (array $vars): string => 'post');
    }

    public function testCodeGeneratorRejectsClosurePlantedInTables(): void
    {
        $data = [
            'static' => [],
            'trees' => [
                'GET' => ['s' => [], 'p' => null, 'w' => null, 'h' => static fn (): string => 'post'],
            ],
            'names' => [],
        ];

        $this->expectException(CacheException::class);
        $this->expectExceptionMessageMatches('~found an object of class Closure~');

        (new CodeGenerator($data))->generate();
    }

    public function testCacheWriteRejectsClosurePlantedInTables(): void
    {
        $data = [
            'static' => [],
            'trees' => [
                'GET' => ['s' => [], 'p' => null, 'w' => null, 'h' => static fn (): string => 'post'],
            ],
            'names' => [],
        ];

        $file = sys_get_temp_dir() . '/ryu_codegen_closure_' . getmypid() . '.php';

        try {
            $this->expectException(CacheException::class);

            Cache::write($data, $file);
        } finally {
            @unlink($file);
        }
    }

    public function testArrayHandlerSurvivesCodegenOnParameterizedRoute(): void
    {
        $handler = ['App\\Controller\\PostController', 'show'];
        $router = (new Router())->get('/posts/{year:\d{4}}/{slug}', $handler);

        $file = sys_get_temp_dir() . '/ryu_codegen_array_' . getmypid() . '.php';

        try {
            (new CodeGenerator($router->getData()))->write($file);

            /** @var class-string $class */
            $class = require $file;
            $compiled = new $class();

            self::assertSame(
                [Dispatcher::FOUND, $handler, ['year' => '2024', 'slug' => 'hello']],
                $compiled->dispatch('GET', '/posts/2024/hello'),
            );
        } finally {
            @unlink($file);
        }
    }

    public function testArrayHandlerWithObjectIsRejectedOnParameterizedRoute(): void
    {
        $router = (new Router())->get('/posts/{year:\d{4}}/{slug}', [new \stdClass(), 'show']);

        $this->expectException(CacheException::class);
        $this->expectExceptionMessageMatches('~found an object of class stdClass~');

        (new CodeGenerator($router->getData()))->generate();
    }

}
