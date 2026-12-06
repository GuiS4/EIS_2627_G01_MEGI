<?php
declare(strict_types=1);
namespace CourierFlow\Http;

// Tiny RESTful router: maps "METHOD /path/{id}" to a handler.
final class Router {
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler];
    }

    public function dispatch(Request $request): void {
        $pathMatched = false;
        foreach ($this->routes as [$method, $regex, $handler]) {
            if (!preg_match($regex, $request->path, $m)) continue;
            $pathMatched = true;
            if ($method !== $request->method) continue;
            $request->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            Response::json($handler($request));
            return;
        }
        Response::error($pathMatched ? 'Method not allowed' : 'Endpoint not found', $pathMatched ? 405 : 404);
    }
}
