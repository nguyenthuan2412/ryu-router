<?php

declare(strict_types=1);

namespace Ryra\Route\Exception;

use RuntimeException;

/**
 * Thrown by {@see \Ryra\Route\Router::run()} when no route matches the URI.
 */
final class NotFoundException extends RuntimeException
{
    public function __construct(
        public readonly string $method,
        public readonly string $uri,
    ) {
        parent::__construct(sprintf('No route matches "%s %s".', $method, $uri));
    }
}
