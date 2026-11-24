<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Konfiguration fehlt · WEITBLICK Admincenter</title>
<link rel="stylesheet" href="<?= e(asset('/assets/app.css')) ?>">
</head>
<body class="center">
<div class="card">
  <h1>Konfiguration fehlt</h1>
  <p>Bitte <code>config/config.sample.php</code> nach <code>config/config.php</code> kopieren, die Datenbank-Zugangsdaten eintragen und diese frisch erzeugten Werte übernehmen. Die Werte werden bei jedem Neuladen neu erzeugt und nirgends gespeichert.</p>
  <pre>'setup_token' => '<?= e($token) ?>',
'license' => [
    'key_pepper' => '<?= e($pepper) ?>',
    'signing_secret' => '<?= e($signing) ?>',
],</pre>
  <p class="muted small">Wichtig: <code>key_pepper</code> und <code>signing_secret</code> danach nie mehr ändern, sonst werden alle vergebenen Lizenzschlüssel ungültig. In der Datensicherung mit aufbewahren.</p>
</div>
</body>
</html>
