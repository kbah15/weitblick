<?php use Admincenter\Licensing\LicenseService; use Admincenter\Licensing\ProductModules; ?>
<h1>Neues Lizenzpaket</h1>
<?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<?php if (!$customers): ?>
  <div class="flash error">Zuerst einen <a href="<?= e(url('/kunden/neu')) ?>">Kunden anlegen</a>.</div>
<?php else:
    $seats = (int) ($v['seats'] ?? 1);
    $preset = in_array($seats, LicenseService::SEAT_PRESETS, true); ?>
<form class="card form" method="post" action="<?= e(url('/lizenzen/neu')) ?>">
  <?= csrf() ?>
  <div class="row">
    <label>Kunde *
      <select name="customer_id" required>
        <option value="">– wählen –</option>
        <?php foreach ($customers as $c): ?>
          <option value="<?= e($c['id']) ?>"<?= (int) ($v['customer_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Produkt *
      <select name="product_id" required>
        <option value="">– wählen –</option>
        <?php foreach ($products as $p): ?>
          <option value="<?= e($p['id']) ?>"<?= (int) ($v['product_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>><?= e($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>
  <div class="row">
    <label>Anzahl Lizenzen *
      <select name="seats">
        <?php foreach (LicenseService::SEAT_PRESETS as $n): ?>
          <option value="<?= $n ?>"<?= $preset && $seats === $n ? ' selected' : '' ?>><?= $n ?> <?= $n === 1 ? 'Lizenz' : 'Lizenzen' ?></option>
        <?php endforeach; ?>
        <option value="frei"<?= $preset ? '' : ' selected' ?>>Andere Anzahl …</option>
      </select>
    </label>
    <label>Andere Anzahl<input type="number" name="seats_custom" min="1" max="10000" value="<?= $preset ? '' : e($seats) ?>" placeholder="nur bei „Andere Anzahl“"></label>
  </div>
  <label>E-Mail-Adressen der Lizenznehmer
    <textarea name="emails" rows="5" placeholder="eine Adresse pro Zeile"><?= e($v['emails'] ?? '') ?></textarea>
    <span class="hint">Jede Adresse bekommt einen eigenen Schlüssel. Weniger Adressen als Lizenzen sind erlaubt, der Rest kann später vergeben werden.</span>
  </label>
  <div class="row">
    <label>Edition
      <select name="edition">
        <?php foreach (LicenseService::EDITIONS as $ed): ?>
          <option<?= ($v['edition'] ?? 'STANDARD') === $ed ? ' selected' : '' ?>><?= e($ed) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Geräte je Lizenz<input type="number" name="max_activations" min="1" max="100" value="<?= e($v['max_activations'] ?? 3) ?>"></label>
  </div>
  <div class="row">
    <label>Gültig ab<input type="date" name="valid_from" value="<?= e($v['valid_from'] ?? date('Y-m-d')) ?>"></label>
    <label>Gültig bis<input type="date" name="valid_until" value="<?= e($v['valid_until'] ?? '') ?>"><span class="hint">leer = unbefristet</span></label>
  </div>
  <?php $chosen = is_array($v['modules'] ?? null) ? $v['modules'] : []; $withModules = array_filter($products, static fn ($p) => ProductModules::parse($p['modules'] ?? null) !== []); ?>
  <?php foreach ($withModules as $p): $cat = ProductModules::parse($p['modules']); $isSel = (int) ($v['product_id'] ?? 0) === (int) $p['id']; ?>
  <fieldset class="plain modules" data-modules-for="<?= e($p['id']) ?>">
    <legend>Module für <?= e($p['name']) ?> <span class="hint">(gilt nur, wenn oben <?= e($p['name']) ?> gewählt ist; nicht angehakt = nur Basis)</span></legend>
    <?php foreach ($cat as $code => $name): ?>
      <label class="check"><input type="checkbox" name="modules[<?= e($p['id']) ?>][]" value="<?= e($code) ?>"<?= $isSel && in_array($code, $chosen, true) ? ' checked' : '' ?>> <?= e($name) ?> <code><?= e($code) ?></code></label>
    <?php endforeach; ?>
  </fieldset>
  <?php endforeach; ?>
  <?php if ($withModules): ?>
  <label>Benutzerkonten je Installation<input type="number" name="max_users" min="1" max="100000" value="<?= e($v['max_users'] ?? '') ?>" placeholder="leer = unbegrenzt"><span class="hint">Nur bei Produkten mit Modulen (z. B. SafetyHub): so viele aktive Benutzerkonten erlaubt das Produkt. Für eine Firmenlizenz: 1 Lizenz, Module und Benutzerzahl hier einstellen.</span></label>
  <?php endif; ?>
  <label>Notiz<input name="note" value="<?= e($v['note'] ?? '') ?>" placeholder="z. B. Angebot 2026-14"></label>
  <label class="check"><input type="checkbox" name="send" value="1" checked> Schlüssel sofort per E-Mail an die Lizenznehmer senden</label>
  <div class="actions"><button class="primary">Paket anlegen und Schlüssel erzeugen</button><a href="<?= e(url('/lizenzen')) ?>">Abbrechen</a></div>
</form>
<?php endif; ?>
