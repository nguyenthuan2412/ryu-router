<?php

declare(strict_types=1);

namespace Ryra\Route\Exception;

use RuntimeException;

/**
 * Thrown by {@see \Ryra\Route\Router::run()} when the URI matches a route
 * registered for a different HTTP method.
 */
final class MethodNotAllowedException extends RuntimeException
{
    /**
     * @param list<string> $allowedMethods
     */
    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly array $allowedMethods,
    ) {
        parent::__construct(sprintf(
            'Method "%s" is not allowed for URI "%s". Allowed methods: %s.',
            $method,
            $uri,
            implode(', ', $allowedMethods),
        ));
    }
}
