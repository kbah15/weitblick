<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class Router
{
    /** @var list<array{0: string, 1: string, 2: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->routes[] = ['GET', $pattern, $handler];
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->routes[] = ['POST', $pattern, $handler];
    }

    /** Muster wie "/lizenzen/{id}" – {id} trifft nur Ziffern. */
    public function dispatch(string $method, string $path): bool
    {
        foreach ($this->routes as [$m, $pattern, $handler]) {
            if ($m !== $method) {
                continue;
            }
            $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
            if (preg_match($regex, $path, $match)) {
                $args = array_map('intval', array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY));
                $handler(...$args);
                return true;
            }
        }
        return false;
    }
}
