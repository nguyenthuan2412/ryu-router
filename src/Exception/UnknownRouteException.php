<?php

declare(strict_types=1);

namespace Ryra\Route\Exception;

use InvalidArgumentException;

/**
 * Thrown by {@see \Ryra\Route\Router::url()} when the requested route name
 * has not been registered.
 */
final class UnknownRouteException extends InvalidArgumentException
{
    public function __construct(public readonly string $routeName)
    {
        parent::__construct(sprintf('Unknown route name "%s".', $routeName));
    }
}
