<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Exception;

use InvalidArgumentException;

/**
 * Thrown by {@see \Ryra\Core\Route\Router::url()} when required route parameters
 * are missing.
 */
final class MissingParameterException extends InvalidArgumentException
{
    /**
     * @param list<string> $missing
     */
    public function __construct(public readonly array $missing)
    {
        parent::__construct(sprintf(
            'Missing required route parameter%s: %s.',
            count($missing) === 1 ? '' : 's',
            implode(', ', $missing),
        ));
    }
}
