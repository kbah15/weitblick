<h1>Mein Konto</h1>
<section class="card">
  <dl class="facts"><dt>Name</dt><dd><?= e($user['name']) ?></dd><dt>E-Mail</dt><dd><?= e($user['email']) ?></dd></dl>
</section>
<section class="card form">
  <h2>Zwei-Faktor-Anmeldung</h2>
  <?php if ($user['totp_secret']): ?>
    <p>Eingeschaltet. Bei jeder Anmeldung wird zusätzlich ein Code aus der Authenticator-App abgefragt.</p>
    <form method="post" action="<?= e(url('/konto/2fa/aus')) ?>"><?= csrf() ?>
      <label>Passwort zur Bestätigung<input type="password" name="current" required></label>
      <button class="danger">Ausschalten</button>
    </form>
  <?php elseif ($setupSecret): ?>
    <p>In der Authenticator-App (Microsoft Authenticator, Google Authenticator …) ein neues Konto hinzufügen und diesen Schlüssel eingeben:</p>
    <pre class="key"><?= e(trim(chunk_split($setupSecret, 4, ' '))) ?></pre>
    <p class="muted small">Oder als Link: <code><?= e($setupUri) ?></code></p>
    <form method="post" action="<?= e(url('/konto/2fa/bestaetigen')) ?>"><?= csrf() ?>
      <label>Code aus der App<input name="code" inputmode="numeric" required autocomplete="one-time-code"></label>
      <button class="primary">Einschalten</button>
    </form>
  <?php else: ?>
    <p class="warn">Ausgeschaltet. Für das Admincenter wird die Zwei-Faktor-Anmeldung dringend empfohlen.</p>
    <form method="post" action="<?= e(url('/konto/2fa/start')) ?>"><?= csrf() ?><button class="primary">Einrichten</button></form>
  <?php endif; ?>
</section>
<form class="card form" method="post" action="<?= e(url('/konto/passwort')) ?>">
  <h2>Passwort ändern</h2>
  <?= csrf() ?>
  <label>Aktuelles Passwort<input type="password" name="current" required autocomplete="current-password"></label>
  <label>Neues Passwort (mind. 12 Zeichen)<input type="password" name="new" minlength="12" required autocomplete="new-password"></label>
  <div class="actions"><button class="primary">Ändern</button></div>
</form>
