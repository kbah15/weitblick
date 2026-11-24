<?php
declare(strict_types=1);

namespace Admincenter\Core;

/**
 * Jeder Bereich des Admincenters ist ein Modul.
 * Neues Modul: Klasse unter app/Modules/<Name>/ anlegen, Module implementieren
 * und in app/modules.php eintragen. Tabellen kommen als neue Datei in /migrations.
 */
interface Module
{
    /**
     * Menüeinträge: Liste von ['label' => ..., 'path' => ..., 'order' => int, 'role' => 'viewer'|'staff'|'admin'].
     * @return list<array{label: string, path: string, order: int, role: string}>
     */
    public function menu(): array;

    public function routes(Router $router): void;
}
