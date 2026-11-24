<?php
declare(strict_types=1);

namespace Admincenter\Core;

final class View
{
    /** @param array<string, mixed> $vars */
    public static function render(string $template, array $vars = [], string $title = ''): void
    {
        $content = self::partial($template, $vars);
        echo self::partial('layout', [
            'title' => $title,
            'content' => $content,
            'flash' => Session::takeFlash(),
            'menu' => Modules::menu(),
            'user' => Auth::user(),
            'current' => Http::path(),
        ]);
    }

    /** @param array<string, mixed> $vars */
    public static function partial(string $template, array $vars = []): string
    {
        $file = AC_ROOT . '/app/Views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Vorlage fehlt: $template");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }
}
