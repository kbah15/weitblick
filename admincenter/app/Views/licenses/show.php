<?php
use Admincenter\Core\Auth;
use Admincenter\Licensing\LicenseService;
use Admincenter\Licensing\ProductModules;
$catalog = ProductModules::parse($pkg['product_modules'] ?? null);
$pkgModules = ProductModules::decode($pkg['modules'] ?? null);
$staff = Auth::can('staff');
$free = (int) $pkg['seats'] - $used;
?>
<div class="head">
  <h1><?= e($pkg['product_name']) ?> · <?= e($pkg['customer_name']) ?></h1>
  <a class="button" href="<?= e(url('/kunden/' . $pkg['customer_id'])) ?>">Zum Kunden</a>
</div>

<section class="card">
  <dl class="facts">
    <dt>Paket</dt><dd>#<?= e($pkg['id']) ?> · Produktcode <code><?= e($pkg['product_code']) ?></code></dd>
    <dt>Lizenzen</dt><dd><?= e($used) ?> von <?= e($pkg['seats']) ?> vergeben<?= $free > 0 ? ' · ' . e($free) . ' frei' : '' ?></dd>
    <dt>Edition</dt><dd><?= e($pkg['edition']) ?></dd>
    <dt>Geräte je Lizenz</dt><dd><?= e($pkg['max_activations']) ?></dd>
    <?php if ($catalog): ?>
    <dt>Module</dt><dd data-paket-module><?php $names = array_map(static fn ($c) => $catalog[$c] ?? $c, array_intersect($pkgModules, array_keys($catalog))); ?><?= $names ? e(implode(', ', $names)) : '<span class="muted">nur Basis</span>' ?></dd>
    <dt>Benutzerkonten</dt><dd><?= e($pkg['max_users'] !== null ? $pkg['max_users'] : 'unbegrenzt') ?></dd>
    <?php endif; ?>
    <dt>Gültig</dt><dd><?= e(date_de($pkg['valid_from'])) ?> bis <?= e($pkg['valid_until'] ? date_de($pkg['valid_until']) : 'unbefristet') ?></dd>
    <dt>Status</dt><dd><span class="badge <?= e($pkg['status']) ?>"><?= e(LicenseService::PACKAGE_STATUS[$pkg['status']] ?? $pkg['status']) ?></span></dd>
    <?php if ($pkg['note']): ?><dt>Notiz</dt><dd><?= e($pkg['note']) ?></dd><?php endif; ?>
  </dl>
</section>

<section class="card">
  <h2>Lizenzen</h2>
  <?php if (!$licenses): ?><p class="muted">Noch keine Lizenz vergeben.</p><?php endif; ?>
  <?php foreach ($licenses as $l): $acts = $activations[(int) $l['id']] ?? []; ?>
  <div class="license <?= e($l['status']) ?>">
    <div class="license-head">
      <strong><?= e($l['email']) ?></strong>
      <code><?= e($l['key_hint']) ?></code>
      <span class="badge <?= e($l['status']) ?>"><?= e(LicenseService::LICENSE_STATUS[$l['status']] ?? $l['status']) ?></span>
      <span class="muted small">versendet: <?= e(date_de($l['sent_at'], true)) ?> · zuletzt geprüft: <?= e(date_de($l['last_check_at'], true)) ?> · Geräte: <?= count($acts) ?>/<?= e($pkg['max_activations']) ?></span>
    </div>
    <?php if ($acts): ?>
    <table class="compact">
      <?php foreach ($acts as $a): ?>
      <tr>
        <td><?= e($a['label'] ?: $a['installation_id']) ?></td>
        <td class="muted small">seit <?= e(date_de($a['first_seen_at'])) ?>, zuletzt <?= e(date_de($a['last_seen_at'], true)) ?></td>
        <?php if ($staff): ?><td><form method="post" action="<?= e(url('/aktivierung/' . $a['id'] . '/entfernen')) ?>"><?= csrf() ?><button class="link">Gerät entfernen</button></form></td><?php endif; ?>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
    <?php if ($staff && $l['status'] !== 'revoked'): ?>
    <div class="license-actions">
      <form method="post" action="<?= e(url('/lizenz/' . $l['id'] . '/neu-ausstellen')) ?>" data-confirm="Neuen Schlüssel ausstellen? Der bisherige Schlüssel wird sofort ungültig."><?= csrf() ?><input type="hidden" name="send" value="1"><button>Neu ausstellen und senden</button></form>
      <?php if ($l['status'] === 'active'): ?>
        <form method="post" action="<?= e(url('/lizenz/' . $l['id'] . '/status')) ?>"><?= csrf() ?><input type="hidden" name="status" value="suspended"><button>Sperren</button></form>
      <?php else: ?>
        <form method="post" action="<?= e(url('/lizenz/' . $l['id'] . '/status')) ?>"><?= csrf() ?><input type="hidden" name="status" value="active"><button>Entsperren</button></form>
      <?php endif; ?>
      <form method="post" action="<?= e(url('/lizenz/' . $l['id'] . '/status')) ?>" data-confirm="Lizenz für <?= e($l['email']) ?> endgültig widerrufen? Das lässt sich nicht rückgängig machen."><?= csrf() ?><input type="hidden" name="status" value="revoked"><button class="danger">Widerrufen</button></form>
      <form class="inline" method="post" action="<?= e(url('/lizenz/' . $l['id'] . '/uebertragen')) ?>" data-confirm="Lizenz auf die neue E-Mail übertragen? Der bisherige Schlüssel wird ungültig."><?= csrf() ?><input type="hidden" name="send" value="1"><input type="email" name="email" placeholder="neue E-Mail" required><button>Übertragen</button></form>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</section>

<?php if ($staff): ?>
<?php if ($free > 0): ?>
<form class="card form" method="post" action="<?= e(url('/lizenzen/' . $pkg['id'] . '/vergeben')) ?>">
  <h2>Freie Lizenzen vergeben (<?= e($free) ?> frei)</h2>
  <?= csrf() ?>
  <label>E-Mail-Adressen<textarea name="emails" rows="3" placeholder="eine Adresse pro Zeile" required></textarea></label>
  <label class="check"><input type="checkbox" name="send" value="1" checked> Schlüssel sofort per E-Mail senden</label>
  <div class="actions"><button class="primary">Vergeben</button></div>
</form>
<?php endif; ?>

<form class="card form" method="post" action="<?= e(url('/lizenzen/' . $pkg['id'] . '/bearbeiten')) ?>">
  <h2>Paket ändern</h2>
  <?= csrf() ?>
  <div class="row">
    <label>Anzahl Lizenzen<input type="number" name="seats" min="<?= e(max(1, $used)) ?>" max="10000" value="<?= e($pkg['seats']) ?>"><span class="hint">aufstocken, z. B. 5 → 10</span></label>
    <label>Geräte je Lizenz<input type="number" name="max_activations" min="1" max="100" value="<?= e($pkg['max_activations']) ?>"></label>
  </div>
  <div class="row">
    <label>Gültig bis<input type="date" name="valid_until" value="<?= e($pkg['valid_until']) ?>"><span class="hint">leer = unbefristet</span></label>
    <label>Status
      <select name="status">
        <?php foreach (LicenseService::PACKAGE_STATUS as $k => $label): ?>
          <option value="<?= e($k) ?>"<?= $pkg['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>
  <?php if ($catalog): ?>
  <fieldset class="plain modules">
    <legend>Module <span class="hint">Änderung gilt ohne neuen Schlüssel ab der nächsten Prüfung durch das Produkt</span></legend>
    <?php foreach ($catalog as $code => $name): ?>
      <label class="check"><input type="checkbox" name="modules[<?= e($pkg['product_id']) ?>][]" value="<?= e($code) ?>"<?= in_array($code, $pkgModules, true) ? ' checked' : '' ?>> <?= e($name) ?> <code><?= e($code) ?></code></label>
    <?php endforeach; ?>
  </fieldset>
  <label>Benutzerkonten je Installation<input type="number" name="max_users" min="1" max="100000" value="<?= e($pkg['max_users'] ?? '') ?>" placeholder="leer = unbegrenzt"></label>
  <?php endif; ?>
  <label>Notiz<input name="note" value="<?= e($pkg['note']) ?>"></label>
  <div class="actions"><button class="primary">Speichern</button></div>
</form>
<?php endif; ?>
