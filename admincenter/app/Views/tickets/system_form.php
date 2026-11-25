<?php $v = static fn (string $k): string => (string) ($s[$k] ?? ''); ?>
<form class="form" method="post" action="<?= e(url($action)) ?>">
  <?= csrf() ?>
  <div class="row">
    <label>Name<input name="name" value="<?= e($v('name')) ?>" maxlength="120" required placeholder="z. B. ELINA"></label>
    <label>Kürzel<input name="code" value="<?= e($v('code')) ?>" maxlength="30" required pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}" placeholder="z. B. ELINA"></label>
    <label>Farbe<input type="color" name="color" value="<?= e($v('color') ?: '#0f6cbd') ?>"></label>
  </div>
  <label>Beschreibung<input name="description" value="<?= e($v('description')) ?>" maxlength="255"></label>
  <div class="row">
    <label>Produkt (für Tickets ohne Angabe)
      <select name="product_id">
        <option value="">– keines –</option>
        <?php foreach ($products as $p): ?><option value="<?= e($p['id']) ?>"<?= $v('product_id') === (string) $p['id'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Standard-Zuständig
      <select name="default_assignee">
        <option value="">– niemand –</option>
        <?php foreach ($users as $u): ?><option value="<?= e($u['id']) ?>"<?= $v('default_assignee') === (string) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
  </div>
  <label>Benachrichtigung an (optional, mehrere mit Komma)<input name="notify_email" value="<?= e($v('notify_email')) ?>" placeholder="leer = allgemeine Einstellung unten"></label>
  <label class="check"><input type="checkbox" name="active" value="1"<?= (int) ($s['active'] ?? 1) ? ' checked' : '' ?>> Aktiv (deaktivierte Systeme können nichts melden)</label>
  <label class="check"><input type="checkbox" name="jarvis_visible" value="1"<?= (int) ($s['jarvis_visible'] ?? 1) ? ' checked' : '' ?>> Für JARVIS sichtbar (Briefing und Suche über die JARVIS-Schnittstelle)</label>
  <div class="actions"><button class="primary">Speichern</button></div>
</form>
