<?php
// Wird dieser Ordner direkt aufgerufen (Document Root nicht auf public/ gesetzt),
// geht es hier zum eigentlichen Admincenter in public/.
$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
header('Location: ' . $dir . '/public/index.php', true, 302);
exit;
