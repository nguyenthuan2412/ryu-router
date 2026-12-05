<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Exception;

use RuntimeException;

/**
 * Thrown when compiled route data cannot be written to or read from disk.
 */
final class CacheException extends RuntimeException
{
}
