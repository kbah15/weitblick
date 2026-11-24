<?php use Admincenter\Core\Auth; use Admincenter\Sales\PriceList; ?>
<h1>Produkte</h1>
<p class="muted">Für diese WEITBLICK-Produkte können Lizenzen vergeben werden. Der Produktcode ist das, was das Produkt bei der Lizenzprüfung mitschickt. A.R.I.S. ist bewusst ausgenommen.</p>
<table>
  <tr><th>Code</th><th>Name</th><th>Beschreibung</th><th>Preise</th><th>Pakete</th><th>Aktive Lizenzen</th><th>Status</th><?php if (Auth::can('admin')): ?><th></th><?php endif; ?></tr>
  <?php foreach ($rows as $p): ?>
  <tr>
    <td><code><?= e($p['code']) ?></code></td><td><?= e($p['name']) ?></td><td><?= e($p['description']) ?></td>
    <td class="nowrap"><?php $sum = PriceList::summary((int) $p['id']); ?><a href="<?= e(url('/produkte/' . $p['id'] . '/preise')) ?>"><?= e($sum ?: (Auth::can('admin') ? 'Preise eintragen' : '–')) ?></a></td>
    <td><?= e($p['packages']) ?></td><td><?= e($p['licenses']) ?></td>
    <td><span class="badge <?= $p['active'] ? 'active' : 'suspended' ?>"><?= $p['active'] ? 'Aktiv' : 'Inaktiv' ?></span></td>
    <?php if (Auth::can('admin')): ?>
    <td><form method="post" action="<?= e(url('/produkte/' . $p['id'] . '/aktiv')) ?>"><?= csrf() ?><button class="link"><?= $p['active'] ? 'Deaktivieren' : 'Aktivieren' ?></button></form></td>
    <?php endif; ?>
  </tr>
  <?php endforeach; ?>
</table>
<?php if (Auth::can('admin')): ?>
<form class="card form" method="post" action="<?= e(url('/produkte')) ?>">
  <h2>Neues Produkt</h2>
  <?= csrf() ?>
  <div class="row">
    <label>Produktcode *<input name="code" required pattern="[A-Za-z0-9_-]+" placeholder="z. B. PERSONA"></label>
    <label>Name *<input name="name" required></label>
  </div>
  <label>Beschreibung<input name="description"></label>
  <div class="actions"><button class="primary">Anlegen</button></div>
</form>
<?php endif; ?>
