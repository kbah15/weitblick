<?php
use Admincenter\Tickets\TicketService as T;
$v = static fn (string $k): string => (string) ($t[$k] ?? '');
?>
<h1>Ticket erfassen</h1>
<p class="muted">Für Meldungen per Telefon, im Gespräch oder per E-Mail. Systeme melden ihre Tickets selbst über die Schnittstelle.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" action="<?= e(url('/tickets/neu')) ?>">
  <?= csrf() ?>
  <label>Titel<input name="title" value="<?= e($v('title')) ?>" maxlength="255" required></label>
  <div class="row">
    <label>System
      <select name="system_id">
        <option value="">– manuell –</option>
        <?php foreach ($systems as $s): ?><option value="<?= e($s['id']) ?>"<?= $v('system_id') === (string) $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Art
      <select name="type"><?php foreach (T::TYPES as $k => $label): ?><option value="<?= e($k) ?>"<?= ($v('type') ?: 'other') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    </label>
    <label>Priorität
      <select name="priority"><?php foreach (T::PRIORITY as $k => $label): ?><option value="<?= e($k) ?>"<?= ($v('priority') ?: 'normal') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    </label>
  </div>
  <div class="row">
    <label>Gemeldet von<input name="reporter_name" value="<?= e($v('reporter_name')) ?>" maxlength="190"></label>
    <label>E-Mail<input type="email" name="reporter_email" value="<?= e($v('reporter_email')) ?>" maxlength="190"></label>
  </div>
  <div class="row">
    <label>Kunde
      <select name="customer_id">
        <option value="">– automatisch über die E-Mail –</option>
        <?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= $v('customer_id') === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Produkt
      <select name="product">
        <option value="">– vom System –</option>
        <?php foreach ($products as $p): ?><option value="<?= e($p['code']) ?>"<?= $v('product') === $p['code'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Kategorie<input name="category" value="<?= e($v('category')) ?>" maxlength="60" placeholder="optional, z. B. Export"></label>
  </div>
  <label>Beschreibung<textarea name="description" rows="8" required><?= e($v('description')) ?></textarea></label>
  <label class="check"><input type="checkbox" name="take" value="1" checked> Ich übernehme das Ticket</label>
  <div class="actions"><button class="primary">Speichern</button><a href="<?= e(url('/tickets')) ?>">Abbrechen</a></div>
</form>
