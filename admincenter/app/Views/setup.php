<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Einrichtung · WEITBLICK Admincenter</title>
<link rel="stylesheet" href="<?= e(asset('/assets/app.css')) ?>">
</head>
<body class="center">
<div class="card narrow">
  <h1>Einrichtung</h1>
  <p>Die Datenbank wird angelegt und der erste Administrator erstellt.</p>
  <?php if ($pending): ?><p class="muted small">Wird eingespielt: <?= e(implode(', ', $pending)) ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('/einrichtung')) ?>">
    <?= csrf() ?>
    <label>Einrichtungs-Code (setup_token aus config.php)<input name="setup_token" required autocomplete="off"></label>
    <label>Name<input name="name" required></label>
    <label>E-Mail<input type="email" name="email" required autocomplete="username"></label>
    <label>Passwort (mind. 12 Zeichen)<input type="password" name="password" minlength="12" required autocomplete="new-password"></label>
    <button class="primary">Einrichten</button>
  </form>
</div>
</body>
</html>
