<?php
// WEITBLICK Admincenter – Konfiguration.
// Nach config.php kopieren und ausfüllen. config.php gehört NICHT ins Repository und wird bei Updates nicht überschrieben.
return [
    // Leer lassen: Pfad wird automatisch erkannt. Nur bei Problemen setzen, z. B. '/admincenter/public'
    'base_path' => '',
    // false (Standard): Adressen wie index.php?r=/lizenzen – läuft auf jedem Webhosting.
    // true: schöne Adressen wie /lizenzen – braucht funktionierendes mod_rewrite und Document Root auf public/.
    'pretty_urls' => false,
    'timezone' => 'Europe/Vienna',
    'debug' => false,

    // World4You-Datenbank "2026 Weitblick Admincenter"
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => '5352684db33',
        'user' => '',
        'pass' => '',
    ],

    // Einmal-Code für die Ersteinrichtung (mind. 16 Zeichen). Wird nur bei /einrichtung abgefragt.
    'setup_token' => '',

    'license' => [
        // Werte erzeugt das Admincenter beim ersten Aufruf ohne config.php. NIE mehr ändern!
        'key_pepper' => '',        // 64 Hex-Zeichen, für den Schlüssel-Hash
        'signing_secret' => '',    // Ed25519, Base64, signiert die Lizenzbescheinigungen
        'token_ttl_hours' => 168,  // Bescheinigung gilt 7 Tage, danach prüft das Produkt neu
        'grace_days' => 7,         // Kulanz, wenn das Admincenter nicht erreichbar ist
    ],

    'mail' => [
        'driver' => 'mail',        // 'mail' (PHP mail), 'log' (nur Protokoll, zum Testen)
        'from' => 'lizenz@weitblick.at',
        'from_name' => 'WEITBLICK',
    ],
];
