<?php

declare(strict_types=1);

namespace Ryu\Route\Tests\Fixtures;

/**
 * Callable targets used by handler-resolution and cache round-trip tests.
 */
final class Handlers
{
    public function ping(array $vars): string
    {
        return 'ping:' . ($vars['id'] ?? '');
    }

    public static function staticPing(array $vars): string
    {
        return 'static-ping';
    }

    public static function passthrough(array $vars, callable $next): mixed
    {
        return $next($vars);
    }

    public function __invoke(array $vars): string
    {
        return 'invoked';
    }
}
