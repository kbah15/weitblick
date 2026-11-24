<?php
declare(strict_types=1);

// Globale Hilfsfunktionen für die Vorlagen.

use Admincenter\Core\Http;
use Admincenter\Core\Session;

/** HTML-Ausgabe immer maskieren. */
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path): string
{
    return Http::url($path);
}

function csrf(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Session::csrfToken()) . '">';
}

function date_de(?string $value, bool $withTime = false): string
{
    if ($value === null || $value === '') {
        return '–';
    }
    try {
        $tz = new \DateTimeZone(date_default_timezone_get());
        // DATETIME-Spalten sind UTC, DATE-Spalten reine Kalenderdaten
        if (strlen($value) > 10) {
            $d = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            $d = $d->setTimezone($tz);
        } else {
            $d = new \DateTimeImmutable($value, $tz);
        }
        return $d->format($withTime ? 'd.m.Y H:i' : 'd.m.Y');
    } catch (\Exception) {
        return (string) $value;
    }
}

function asset(string $file): string
{
    return Http::asset($file);
}

function route_field(string $route): string
{
    return Http::routeField($route);
}
