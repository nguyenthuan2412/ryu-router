<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Exception;

use RuntimeException;

/**
 * Thrown by {@see \Ryra\Core\Route\Router::run()} when no route matches the URI.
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
