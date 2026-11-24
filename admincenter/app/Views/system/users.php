<?php use Admincenter\Core\Auth; ?>
<h1>Benutzer</h1>
<table>
  <tr><th>Name</th><th>E-Mail</th><th>Rolle</th><th>Zwei-Faktor</th><th>Letzte Anmeldung</th><th>Status</th><th></th></tr>
  <?php foreach ($rows as $u): ?>
  <tr>
    <td><?= e($u['name']) ?></td><td><?= e($u['email']) ?></td><td><?= e(Auth::ROLES[$u['role']] ?? $u['role']) ?></td>
    <td><?= $u['totp_secret'] ? 'ein' : '<span class="warn">aus</span>' ?></td>
    <td><?= e(date_de($u['last_login_at'], true)) ?></td>
    <td><span class="badge <?= $u['active'] ? 'active' : 'suspended' ?>"><?= $u['active'] ? 'Aktiv' : 'Gesperrt' ?></span></td>
    <td><?php if ((int) $u['id'] !== Auth::id()): ?><form method="post" action="<?= e(url('/benutzer/' . $u['id'] . '/aktiv')) ?>"><?= csrf() ?><button class="link"><?= $u['active'] ? 'Sperren' : 'Entsperren' ?></button></form><?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<form class="card form" method="post" action="<?= e(url('/benutzer')) ?>">
  <h2>Neuer Benutzer</h2>
  <?= csrf() ?>
  <div class="row">
    <label>Name<input name="name" required></label>
    <label>E-Mail<input type="email" name="email" required></label>
  </div>
  <div class="row">
    <label>Rolle
      <select name="role"><?php foreach (Auth::ROLES as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
    </label>
    <label>Start-Passwort (mind. 12 Zeichen)<input type="password" name="password" minlength="12" required autocomplete="new-password"></label>
  </div>
  <div class="actions"><button class="primary">Anlegen</button></div>
</form>
