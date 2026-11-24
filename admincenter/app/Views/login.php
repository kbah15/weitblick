<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Anmelden · WEITBLICK Admincenter</title>
<link rel="stylesheet" href="<?= e(asset('/assets/app.css')) ?>?v=<?= e(AC_VERSION) ?>">
</head>
<body class="center">
<div class="card narrow">
  <h1>WEITBLICK Admincenter</h1>
  <?php foreach ($flash as $f): ?><div class="flash <?= e($f['type']) ?>"><?= e($f['message']) ?></div><?php endforeach; ?>
  <?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
  <?php if ($step === 'password'): ?>
    <form method="post" action="<?= e(url('/anmelden')) ?>">
      <?= csrf() ?>
      <label>E-Mail<input type="email" name="email" required autofocus autocomplete="username"></label>
      <label>Passwort<input type="password" name="password" required autocomplete="current-password"></label>
      <button class="primary">Anmelden</button>
    </form>
  <?php else: ?>
    <p>Bitte den 6-stelligen Code aus der Authenticator-App eingeben.</p>
    <form method="post" action="<?= e(url('/anmelden/code')) ?>">
      <?= csrf() ?>
      <label>Code<input name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" required autofocus autocomplete="one-time-code"></label>
      <button class="primary">Bestätigen</button>
    </form>
  <?php endif; ?>
  <p class="muted small">Version <?= e(AC_VERSION) ?></p>
</div>
</body>
</html>
