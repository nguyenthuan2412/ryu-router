<?php

declare(strict_types=1);

namespace Ryra\Core\Route\Exception;

use LogicException;

/**
 * Thrown when a route pattern cannot be parsed or compiled.
 */
final class BadRouteException extends LogicException
{
}
