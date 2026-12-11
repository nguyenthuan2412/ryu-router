<?php

declare(strict_types=1);

namespace Ryu\Route\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ryu\Route\Cache;
use Ryu\Route\Dispatcher\Dispatcher;
use Ryu\Route\Exception\CacheException;
use Ryu\Route\Router;
use Ryu\Route\Tests\Fixtures\Handlers;

final class CacheTest extends TestCase
{
    public function testFromCacheWithMissingFileThrows(): void
    {
        $this->expectException(CacheException::class);

        Router::fromCache($this->tempPath('missing') . '.php');
    }

    public function testFromCacheWithNonArrayThrows(): void
    {
        $file = $this->tempPath('non-array') . '.php';
        file_put_contents($file, "<?php\nreturn 42;\n");

        try {
            $this->expectException(CacheException::class);

            Router::fromCache($file);
        } finally {
            @unlink($file);
        }
    }

    public function testFromCacheWithMissingTableThrows(): void
    {
        $file = $this->tempPath('missing-table') . '.php';
        file_put_contents($file, "<?php\nreturn ['static' => []];\n");

        try {
            $this->expectException(CacheException::class);
            $this->expectExceptionMessage('"trees" table');

            Router::fromCache($file);
        } finally {
            @unlink($file);
        }
    }

    public function testCacheToCreatesMissingDirectories(): void
    {
        $directory = $this->tempPath('nested');
        $file = $directory . '/a/b/routes.php';

        try {
            $router = (new Router())->get('/n', 'h');
            $router->cacheTo($file);

            self::assertFileExists($file);
            self::assertFileExists($file . '.dispatcher.php');
            self::assertSame('h', $router->dispatch('GET', '/n')[1]);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testCachedLoadsExistingFileWithoutRegistering(): void
    {
        $file = $this->tempPath('cached') . '.php';

        try {
            Router::cached($file, static function (Router $router): void {
                $router->get('/c', 'h');
            });

            $loaded = Router::cached($file, static function (Router $router): void {
                throw new RuntimeException('register callback must not run when the cache exists');
            });

            self::assertSame('h', $loaded->dispatch('GET', '/c')[1]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testCachedRefreshRegeneratesCache(): void
    {
        $file = $this->tempPath('refresh') . '.php';

        try {
            Router::cached($file, static function (Router $router): void {
                $router->get('/first', 'first');
            });

            $refreshed = Router::cached($file, static function (Router $router): void {
                $router->get('/second', 'second');
            }, true);

            self::assertSame('second', $refreshed->dispatch('GET', '/second')[1]);
            self::assertSame(Dispatcher::NOT_FOUND, $refreshed->dispatch('GET', '/first')[0]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testCodegenToAndUseCodegen(): void
    {
        $file = $this->tempPath('codegen') . '.php';

        try {
            $router = (new Router())->get('/c/{id:\d+}', 'h');

            $class = $router->codegenTo($file);

            self::assertIsString($class);
            self::assertFileExists($file);

            require $file;

            self::assertTrue(class_exists($class));
            self::assertSame('h', $router->useCodegen($file)->dispatch('GET', '/c/7')[1]);
        } finally {
            @unlink($file);
        }
    }

    public function testArrayHandlerSurvivesCacheRoundTrip(): void
    {
        $file = $this->tempPath('array-handler') . '.php';

        try {
            $router = (new Router())->get('/a', [Handlers::class, 'staticPing']);
            $router->cacheTo($file);

            $loaded = Router::fromCache($file);

            self::assertSame([Handlers::class, 'staticPing'], $loaded->dispatch('GET', '/a')[1]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    public function testObjectHandlerIsRejectedWhenCaching(): void
    {
        $router = (new Router())->get('/o', [new Handlers(), 'ping']);

        $this->expectException(CacheException::class);
        $this->expectExceptionMessage('found an object of class');

        $router->cacheTo($this->tempPath('object-handler') . '.php');
    }

    public function testResourceIsNotExportable(): void
    {
        $handle = fopen('php://memory', 'rb');

        try {
            $this->expectException(CacheException::class);
            $this->expectExceptionMessage('resources are not exportable');

            Cache::assertExportable(['middleware' => [$handle]]);
        } finally {
            fclose($handle);
        }
    }

    public function testFromCacheWithoutGeneratedDispatcherFallsBackToClassicDispatcher(): void
    {
        $file = $this->tempPath('classic') . '.php';

        try {
            (new Router())->get('/legacy/{id:\d+}', 'h')->cacheTo($file);

            self::assertFileExists($file . '.dispatcher.php');
            unlink($file . '.dispatcher.php');

            $loaded = Router::fromCache($file);

            self::assertSame('h', $loaded->dispatch('GET', '/legacy/9')[1]);
            self::assertSame(['id' => '9'], $loaded->dispatch('GET', '/legacy/9')[2]);
        } finally {
            @unlink($file);
            @unlink($file . '.dispatcher.php');
        }
    }

    private function tempPath(string $suffix): string
    {
        return sys_get_temp_dir() . '/ryu_test_' . $suffix . '_' . bin2hex(random_bytes(4));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
