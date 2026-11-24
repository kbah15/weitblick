<?php
declare(strict_types=1);

namespace Admincenter\Core;

/** Protokoll aller Vorgänge. Niemals Schlüssel, Passwörter oder Tokens hineinschreiben. */
final class Audit
{
    public static function log(string $action, ?string $entity = null, ?int $entityId = null, string $details = ''): void
    {
        Db::insert('audit_log', [
            'user_id' => Auth::id(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'details' => $details === '' ? null : mb_substr($details, 0, 2000),
            'ip' => PHP_SAPI === 'cli' ? null : Http::ip(),
            'created_at' => Db::now(),
        ]);
    }
}
