<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Route\CodeGenerator;
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Exception\CacheException;
use Ryra\Core\Route\Router;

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

        $file = sys_get_temp_dir() . '/ryra_codegen_test_' . getmypid() . '.php';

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

    public function testCacheFileRejectsClosures(): void
    {
        $router = (new Router())->get('/x', static fn (): string => 'x');
        $file = sys_get_temp_dir() . '/ryra_codegen_closure_' . getmypid() . '.php';

        try {
            $this->expectException(CacheException::class);

            $router->cacheTo($file);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }
}
