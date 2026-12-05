<?php

declare(strict_types=1);

namespace Ryra\Core\Route;

use Closure;
use LogicException;
use RuntimeException;
use Ryra\Core\Route\DataGenerator\RouteTable;
use Ryra\Core\Route\Dispatcher\Dispatcher;
use Ryra\Core\Route\Exception\MethodNotAllowedException;
use Ryra\Core\Route\Exception\MissingParameterException;
use Ryra\Core\Route\Exception\NotFoundException;
use Ryra\Core\Route\Exception\UnknownRouteException;

/**
 * Fluent router facade: collects routes, compiles them once into a static hash
 * tables and generated dispatcher, then dispatches.
 *
 * Route syntax is FastRoute-compatible, see {@see RouteParser}.
 *
 * For the absolute lowest overhead, compile the tables and use the dispatcher
 * directly (or load them from a cached PHP file):
 *
 *     $data = (new Router())->...->getData();
 *     $dispatcher = new Dispatcher($data['static'], $data['trees']);
 *     [$status, $handler, $vars] = $dispatcher->dispatch('GET', '/users/42');
 */
final class Router
{
    private RouteParser $parser;

    /** @var list<array{0: list<string>, 1: string, 2: mixed, 3: array, 4: string|null}> */
    private array $routes = [];

    private string $prefix = '';

    /** @var list<array<string|int, mixed>> */
    private array $groupMiddleware = [];

    private int $lastRoute = -1;

    /** @var array{static: array, trees: array, names: array}|null */
    private ?array $compiled = null;

    private ?Dispatcher $dispatcher = null;

    /** @var object|null Active codegen dispatcher, when compiled. */
    private ?object $optimizedDispatcher = null;

    /** @var list<mixed> */
    private array $middleware = [];

    /** @var callable|null */
    private $handlerResolver = null;

    /** @var callable|null */
    private $notFoundHandler = null;

    /** @var callable|null */
    private $methodNotAllowedHandler = null;

    private bool $decodeUri = true;

    public function __construct(?RouteParser $parser = null)
    {
        $this->parser = $parser ?? new RouteParser();
    }

    /**
     * Decode percent-encoded URIs before dispatching (default: enabled).
     */
    public function setDecodeUri(bool $decode): self
    {
        $this->decodeUri = $decode;

        return $this;
    }

    /**
     * Resolver for string handlers and middleware ("Controller@method",
     * "Controller::method", a container id, ...).
     */
    public function setHandlerResolver(callable $resolver): self
    {
        $this->handlerResolver = $resolver;

        return $this;
    }

    public function onNotFound(callable $handler): self
    {
        $this->notFoundHandler = $handler;

        return $this;
    }

    public function onMethodNotAllowed(callable $handler): self
    {
        $this->methodNotAllowedHandler = $handler;

        return $this;
    }

    /**
     * Global middleware, executed for every matched route in registration
     * order: fn (array $vars, callable $next): mixed.
     */
    public function middleware(mixed ...$middleware): self
    {
        foreach ($middleware as $item) {
            $this->middleware[] = $item;
        }

        return $this;
    }

    /**
     * Groups routes under a prefix, optionally with shared middleware.
     */
    public function group(string $prefix, callable $callback, array $middleware = []): self
    {
        $previous = $this->prefix;
        $normalized = trim($prefix, '/');

        if ($normalized !== '') {
            $this->prefix .= '/' . $normalized;
        }

        $this->groupMiddleware[] = $middleware;

        try {
            $callback($this);
        } finally {
            $this->prefix = $previous;
            array_pop($this->groupMiddleware);
        }

        return $this;
    }

    /**
     * @param string|list<string> $methods
     */
    public function addRoute(string|array $methods, string $pattern, mixed $handler): self
    {
        $normalizedMethods = [];

        foreach ((array) $methods as $method) {
            $method = strtoupper((string) $method);
            $normalizedMethods[] = $method === 'ANY' ? '*' : $method;
        }

        $middleware = [];

        foreach ($this->groupMiddleware as $group) {
            foreach ($group as $item) {
                $middleware[] = $item;
            }
        }

        $this->routes[] = [
            $normalizedMethods,
            $this->prefix . RouteParser::normalize($pattern),
            $handler,
            $middleware,
            null,
        ];

        $this->lastRoute = count($this->routes) - 1;

        return $this;
    }

    /**
     * @param list<string> $methods
     */
    public function match(array $methods, string $pattern, mixed $handler): self
    {
        return $this->addRoute($methods, $pattern, $handler);
    }

    public function get(string $pattern, mixed $handler): self
    {
        return $this->addRoute('GET', $pattern, $handler);
    }

    public function post(string $pattern, mixed $handler): self
    {
        return $this->addRoute('POST', $pattern, $handler);
    }

    public function put(string $pattern, mixed $handler): self
    {
        return $this->addRoute('PUT', $pattern, $handler);
    }

    public function patch(string $pattern, mixed $handler): self
    {
        return $this->addRoute('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, mixed $handler): self
    {
        return $this->addRoute('DELETE', $pattern, $handler);
    }

    public function options(string $pattern, mixed $handler): self
    {
        return $this->addRoute('OPTIONS', $pattern, $handler);
    }

    public function head(string $pattern, mixed $handler): self
    {
        return $this->addRoute('HEAD', $pattern, $handler);
    }

    /**
     * Matches every HTTP method.
     */
    public function any(string $pattern, mixed $handler): self
    {
        return $this->addRoute('*', $pattern, $handler);
    }

    /**
     * Names the most recently registered route (for url()).
     */
    public function name(string $name): self
    {
        if ($this->lastRoute < 0) {
            throw new LogicException('Cannot name a route before registering one.');
        }

        $this->routes[$this->lastRoute][4] = $name;

        return $this;
    }

    /**
     * Dispatches a raw URI and returns the FastRoute-compatible result array.
     *
     * @return array{0: int, 1?: mixed, 2?: array<string, string>, 3?: array}
     */
    public function dispatch(string $method, string $uri): array
    {
        return $this->activeDispatcher()->dispatch(strtoupper($method), $this->normalizeUri($uri));
    }

    /**
     * Dispatches the current PHP request (or the given method/URI), resolving
     * the handler, running middleware and returning its result.
     */
    public function run(?string $method = null, ?string $uri = null): mixed
    {
        $method = strtoupper($method ?? (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = $this->normalizeUri($uri ?? (string) ($_SERVER['REQUEST_URI'] ?? '/'));

        $result = $this->activeDispatcher()->dispatch($method, $uri);

        if ($result[0] === Dispatcher::FOUND) {
            $handler = $this->resolve($result[1]);

            if (!is_callable($handler)) {
                throw new RuntimeException(sprintf(
                    'Handler for "%s %s" is not callable. Configure a handler resolver for string handlers.',
                    $method,
                    $uri,
                ));
            }

            $middleware = $result[3];

            if ($this->middleware !== []) {
                $middleware = array_merge($this->middleware, $middleware);
            }

            return $this->pipeline($this->resolveMiddleware($middleware), $handler)($result[2]);
        }

        if ($result[0] === Dispatcher::METHOD_NOT_ALLOWED) {
            if ($this->methodNotAllowedHandler !== null) {
                return ($this->methodNotAllowedHandler)($method, $uri, $result[1]);
            }

            throw new MethodNotAllowedException($method, $uri, $result[1]);
        }

        if ($this->notFoundHandler !== null) {
            return ($this->notFoundHandler)($method, $uri);
        }

        throw new NotFoundException($method, $uri);
    }

    /**
     * Generates a URI for a named route.
     *
     * @param array<string, string|int|float> $parameters
     */
    public function url(string $name, array $parameters = []): string
    {
        $names = $this->getData()['names'];

        if (!isset($names[$name])) {
            throw new UnknownRouteException($name);
        }

        $variants = $this->parser->parse($names[$name]);

        $best = null;
        $bestVariables = -1;

        foreach ($variants as $variant) {
            $complete = true;
            $variables = 0;

            foreach ($variant as $part) {
                if (!is_array($part)) {
                    continue;
                }

                ++$variables;

                if (!array_key_exists($part[0], $parameters)) {
                    $complete = false;
                    break;
                }
            }

            if ($complete && $variables > $bestVariables) {
                $best = $variant;
                $bestVariables = $variables;
            }
        }

        if ($best === null) {
            throw new MissingParameterException($this->missingParameters($variants, $parameters));
        }

        $url = '';

        foreach ($best as $part) {
            if (is_string($part)) {
                $url .= $part;
                continue;
            }

            [$variable, $requirement] = $part;
            $value = (string) $parameters[$variable];

            $url .= RouteParser::spansSlashes($requirement)
                ? implode('/', array_map('rawurlencode', explode('/', $value)))
                : rawurlencode($value);
        }

        return $url;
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

        foreach ($this->routes as [$methods, $pattern, $handler, $middleware, $name]) {
            $generator->addRoute($methods, $pattern, $handler, $middleware, $name);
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
     * and middleware must be strings or arrays of strings (no closures).
     *
     * The codegen dispatcher is generated next to it as
     * "<file>.dispatcher.php" and activated immediately, so the router uses
     * native if/switch dispatch by default after this call.
     */
    public function cacheTo(string $file): void
    {
        $data = $this->getData();
        Cache::write($data, $file);

        $this->loadCodegen($file . '.dispatcher.php', $data, true);
    }

    /**
     * Generates a native PHP dispatcher class (if/switch code)
     * and writes it to $file. Returns the fully-qualified class name.
     *
     *     $class = $router->codegenTo(__DIR__ . '/cache/CompiledRouter.php');
     *     require __DIR__ . '/cache/CompiledRouter.php';
     *     $compiled = new $class();
     *
     * Handlers and middleware must be exportable (strings or array callables).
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
        // Always regenerate: route data may have changed since the last run.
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
        $router->compiled = Cache::read($file);

        $codeFile = $file . '.dispatcher.php';

        if (is_file($codeFile)) {
            $router->loadCodegen($codeFile, $router->compiled);
        }

        return $router;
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

    private function normalizeUri(string $uri): string
    {
        $length = strcspn($uri, '?#');

        if ($length < strlen($uri)) {
            $uri = substr($uri, 0, $length);
        }

        if ($this->decodeUri) {
            $uri = rawurldecode($uri);
        }

        if ($uri === '') {
            return '/';
        }

        return $uri[0] === '/' ? $uri : '/' . $uri;
    }

    private function resolve(mixed $handler): mixed
    {
        if (!is_string($handler)) {
            return $handler;
        }

        if ($this->handlerResolver !== null) {
            return ($this->handlerResolver)($handler);
        }

        if (str_contains($handler, '@')) {
            [$class, $method] = explode('@', $handler, 2);

            return [new $class(), $method];
        }

        if (str_contains($handler, '::')) {
            return explode('::', $handler, 2);
        }

        if (is_callable($handler)) {
            return $handler;
        }

        if (class_exists($handler)) {
            return new $handler();
        }

        return $handler;
    }

    /**
     * @param list<mixed> $middleware
     * @return list<mixed>
     */
    private function resolveMiddleware(array $middleware): array
    {
        foreach ($middleware as $index => $item) {
            if (is_string($item)) {
                $middleware[$index] = $this->resolve($item);
            }
        }

        return $middleware;
    }

    /**
     * @param list<mixed> $middleware
     */
    private function pipeline(array $middleware, callable $handler): Closure
    {
        $next = static fn (array $vars): mixed => $handler($vars);

        foreach (array_reverse($middleware) as $item) {
            if (!is_callable($item)) {
                throw new RuntimeException('Middleware must be callable.');
            }

            $following = $next;
            $next = static fn (array $vars): mixed => $item($vars, $following);
        }

        return $next;
    }

    /**
     * @param list<list<string|array{0: string, 1: string}>> $variants
     * @param array<string, string|int|float> $parameters
     * @return list<string>
     */
    private function missingParameters(array $variants, array $parameters): array
    {
        $best = null;

        foreach ($variants as $variant) {
            $missing = [];

            foreach ($variant as $part) {
                if (is_array($part) && !array_key_exists($part[0], $parameters)) {
                    $missing[] = $part[0];
                }
            }

            if ($best === null || count($missing) < count($best)) {
                $best = $missing;
            }
        }

        return array_values(array_unique($best ?? []));
    }
}
