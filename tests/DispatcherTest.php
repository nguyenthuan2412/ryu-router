<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use PHPUnit\Framework\TestCase;
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\CacheException;
use Ryu\Route\Router;

final class DispatcherTest extends TestCase
{
    public function testDirectDispatcherUsesCompiledTables(): void
    {
        $router = (new Router())->get('/d/{id}', 'h');
        $data = $router->getData();

        $dispatcher = new Dispatcher($data['static'], $data['trees'], $data['names']);

        $result = $dispatcher->dispatch('GET', '/d/5');

        self::assertSame(Dispatcher::FOUND, $result[0]);
        self::assertSame('h', $result[1]);
        self::assertSame(['id' => '5'], $result[2]);
        self::assertSame(Dispatcher::NOT_FOUND, $dispatcher->dispatch('GET', '/missing')[0]);
    }

    public function testDispatcherRejectsClosures(): void
    {
        // Registration accepts string|array only, so this can only happen when
        // tables are built by hand.
        $trees = [
            'GET' => ['s' => [], 'p' => null, 'w' => null, 'h' => static fn (): string => 'x'],
        ];

        $this->expectException(CacheException::class);

        new Dispatcher([], $trees);
    }
}
