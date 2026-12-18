<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Router
{
    /** @var array<int, array{string,string,callable,array}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, array $opts = []): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        $this->routes[] = [$method, $regex, $handler, $opts];
    }

    public function dispatch(Request $req): never
    {
        $pathMatched = false;
        foreach ($this->routes as [$method, $regex, $handler, $opts]) {
            if (!preg_match($regex, $req->path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($method !== $req->method) {
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);

            $role = $opts['role'] ?? null;
            $needsSession = $role !== null || ($opts['session'] ?? false) || !in_array($req->method, ['GET', 'HEAD'], true);
            if ($needsSession) {
                Session::start($req);
            }
            if (!in_array($req->method, ['GET', 'HEAD'], true)) {
                Csrf::verify($req);
            }
            $user = $role !== null ? Auth::require($role) : null;
            $result = $handler($req, $params, $user);
            Response::json($result, $opts['status'] ?? 200);
        }
        if ($pathMatched) {
            throw new HttpException(405, 'Method not allowed.');
        }
        throw new HttpException(404, 'Not found.');
    }
}
