<?php

declare(strict_types=1);

namespace Ryu\Route;

use LogicException;
use Ryu\Route\DataGenerator\RouteTable;
use Ryu\Route\Dispatcher\Dispatcher;

/**
 * Minimal route registrar and dispatcher.
 *
 * Register routes, dispatch a method + path, and optionally compile the tables
 * into a PHP file for production. Route syntax is FastRoute-compatible.
 *
 *     $router = new Router();
 *     $router->get('/users/{id:\d+}', 'show_user');
 *     $result = $router->dispatch('GET', '/users/42');
 *
 * `dispatch()` expects a canonical upper-case method and a clean pathname that
 * starts with "/". Query strings, fragments and percent-decoding are the
 * caller's responsibility; no middleware, handler resolution or request
 * pipeline is involved.
 */
final class Router
{
    private RouteParser $parser;

    /** @var list<array{0: list<string>, 1: string, 2: string|array}> */
    private array $routes = [];

    /** True when the router was built by fromCache() and holds no route list. */
    private bool $loadedFromCache = false;

    /** @var array{static: array, trees: array, names: array}|null */
    private ?array $compiled = null;

    private ?Dispatcher $dispatcher = null;

    /** @var object|null Active codegen dispatcher, when compiled. */
    private ?object $optimizedDispatcher = null;

    public function __construct(?RouteParser $parser = null)
    {
        $this->parser = $parser ?? new RouteParser();
    }

    /**
     * @param string|list<string> $methods
     * @param string|array $handler Exportable handler: a route name, a function
     *                             name, or an array such as [Controller::class, 'method'].
     */
    public function addRoute(string|array $methods, string $pattern, string|array $handler): self
    {
        if ($this->loadedFromCache) {
            throw new LogicException(
                'Cannot register routes on a router loaded from cache: the route list is not stored in the '
                . 'compiled file. Register routes on a fresh Router and compile it again.',
            );
        }

        $this->invalidateCompiled();

        $normalizedMethods = [];

        foreach ((array) $methods as $method) {
            $method = strtoupper((string) $method);
            $normalizedMethods[] = $method === 'ANY' ? '*' : $method;
        }

        $this->routes[] = [
            $normalizedMethods,
            RouteParser::normalize($pattern),
            $handler,
        ];

        return $this;
    }

    /**
     * @param list<string> $methods
     */
    public function match(array $methods, string $pattern, string|array $handler): self
    {
        return $this->addRoute($methods, $pattern, $handler);
    }

    public function get(string $pattern, string|array $handler): self
    {
        return $this->addRoute('GET', $pattern, $handler);
    }

    public function post(string $pattern, string|array $handler): self
    {
        return $this->addRoute('POST', $pattern, $handler);
    }

    public function put(string $pattern, string|array $handler): self
    {
        return $this->addRoute('PUT', $pattern, $handler);
    }

    public function patch(string $pattern, string|array $handler): self
    {
        return $this->addRoute('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, string|array $handler): self
    {
        return $this->addRoute('DELETE', $pattern, $handler);
    }

    public function options(string $pattern, string|array $handler): self
    {
        return $this->addRoute('OPTIONS', $pattern, $handler);
    }

    public function head(string $pattern, string|array $handler): self
    {
        return $this->addRoute('HEAD', $pattern, $handler);
    }

    /**
     * Matches every HTTP method.
     */
    public function any(string $pattern, string|array $handler): self
    {
        return $this->addRoute('*', $pattern, $handler);
    }

    /**
     * Dispatches a canonical upper-case method and a clean pathname.
     *
     * @return array{0: int, 1?: mixed, 2?: array<string, string>, 3?: array}
     */
    public function dispatch(string $method, string $uri): array
    {
        return $this->activeDispatcher()->dispatch($method, $uri);
    }

    /**
     * Returns the compiled tables: ['static' => ..., 'trees' => ..., 'names' => ...].
     *
     * @return array{static: array, trees: array, names: array<string, string>}
     */
    public function getData(): array
    {
        if ($this->compiled !== null) {
            return $this->compiled;
        }

        $generator = new RouteTable($this->parser);

        foreach ($this->routes as [$methods, $pattern, $handler]) {
            $generator->addRoute($methods, $pattern, $handler);
        }

        return $this->compiled = $generator->getData();
    }

    public function getDispatcher(): Dispatcher
    {
        if ($this->dispatcher === null) {
            $data = $this->getData();
            $this->dispatcher = new Dispatcher($data['static'], $data['trees']);
        }

        return $this->dispatcher;
    }

    /**
     * Compiles the route tables into a PHP file for production use. Handlers
     * must be exportable (scalars or arrays of scalars).
     *
     * The codegen dispatcher is generated next to it as
     * "<file>.dispatcher.php" and activated immediately.
     */
    public function cacheTo(string $file): void
    {
        $data = $this->getData();
        Cache::write($data, $file);

        $this->loadCodegen($file . '.dispatcher.php', $data, true);
    }

    /**
     * Generates a native PHP dispatcher class (if/switch code) and writes it
     * to $file. Returns the fully-qualified class name.
     *
     * @return class-string
     */
    public function codegenTo(string $file): string
    {
        return (new CodeGenerator($this->getData()))->write($file);
    }

    /**
     * Generates (or loads) the codegen dispatcher from $file and makes it the
     * active dispatcher for this router.
     */
    public function useCodegen(string $file): self
    {
        $this->loadCodegen($file, $this->getData(), true);

        return $this;
    }

    /**
     * Loads previously compiled route tables without parsing any pattern.
     * When "<file>.dispatcher.php" exists, its codegen dispatcher is used
     * automatically.
     */
    public static function fromCache(string $file): self
    {
        $router = new self();
        $router->loadedFromCache = true;
        $router->compiled = Cache::read($file);

        $codeFile = $file . '.dispatcher.php';

        if (is_file($codeFile)) {
            $router->loadCodegen($codeFile, $router->compiled);
        }

        return $router;
    }

    /**
     * Drops every memoised compilation artefact so route additions made after
     * the first dispatch/cache write are not silently ignored.
     */
    private function invalidateCompiled(): void
    {
        $this->compiled = null;
        $this->dispatcher = null;
        $this->optimizedDispatcher = null;
    }

    private function loadCodegen(string $file, array $data, bool $regenerate = false): void
    {
        if ($regenerate || !is_file($file)) {
            (new CodeGenerator($data))->write($file);
        }

        /** @var class-string $class */
        $class = require $file;

        $this->optimizedDispatcher = new $class();
    }

    private function activeDispatcher(): object
    {
        return $this->optimizedDispatcher ?? $this->getDispatcher();
    }

    /**
     * Loads the compiled cache when present, otherwise runs $register and
     * writes the cache.
     */
    public static function cached(string $file, callable $register, bool $refresh = false): self
    {
        if (!$refresh && is_file($file)) {
            return self::fromCache($file);
        }

        $router = new self();
        $register($router);
        $router->cacheTo($file);

        return $router;
    }
}
