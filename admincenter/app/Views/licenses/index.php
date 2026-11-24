<?php use Admincenter\Core\Auth; ?>
<div class="head">
  <h1>Lizenzen</h1>
  <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/lizenzen/neu')) ?>">+ Neues Lizenzpaket</a><?php endif; ?>
</div>
<form class="filter" method="get" action="<?= e(url('/lizenzen')) ?>">
  <?= route_field('/lizenzen') ?>
  <select name="produkt">
    <option value="">Alle Produkte</option>
    <?php foreach ($products as $p): ?>
      <option value="<?= e($p['id']) ?>"<?= (int) $p['id'] === $produkt ? ' selected' : '' ?>><?= e($p['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <input name="q" value="<?= e($q) ?>" placeholder="Kunde oder E-Mail">
  <button>Filtern</button>
</form>
<?php if (!$rows): ?>
  <p class="muted">Keine Lizenzpakete gefunden.</p>
<?php else: ?>
<table>
  <tr><th>Paket</th><th>Kunde</th><th>Produkt</th><th>Edition</th><th>Vergeben</th><th>Gültig bis</th><th>Status</th></tr>
  <?php foreach ($rows as $p):
      $expired = $p['valid_until'] !== null && $p['valid_until'] < date('Y-m-d'); ?>
  <tr>
    <td><a href="<?= e(url('/lizenzen/' . $p['id'])) ?>">#<?= e($p['id']) ?></a></td>
    <td><?= e($p['customer_name']) ?></td><td><?= e($p['product_name']) ?></td><td><?= e($p['edition']) ?></td>
    <td><?= e($p['used']) ?> / <?= e($p['seats']) ?></td>
    <td<?= $expired ? ' class="warn"' : '' ?>><?= e($p['valid_until'] ? date_de($p['valid_until']) : 'unbefristet') ?></td>
    <td><span class="badge <?= e($p['status']) ?>"><?= e($p['status'] === 'active' ? 'Aktiv' : 'Gesperrt') ?></span></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
