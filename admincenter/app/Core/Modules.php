<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class Modules
{
    /** @var list<Module>|null */
    private static ?array $modules = null;

    /** @return list<Module> */
    public static function all(): array
    {
        if (self::$modules === null) {
            /** @var list<class-string<Module>> $classes */
            $classes = require AC_ROOT . '/app/modules.php';
            self::$modules = array_map(static fn (string $c) => new $c(), $classes);
        }
        return self::$modules;
    }

    /** @return list<array{label: string, path: string, order: int, role: string}> */
    public static function menu(): array
    {
        $items = [];
        foreach (self::all() as $m) {
            foreach ($m->menu() as $item) {
                if (Auth::can($item['role'])) {
                    $items[] = $item;
                }
            }
        }
        usort($items, static fn ($a, $b) => $a['order'] <=> $b['order']);
        return $items;
    }

    public static function register(Router $router): void
    {
        foreach (self::all() as $m) {
            $m->routes($router);
        }
    }
}
