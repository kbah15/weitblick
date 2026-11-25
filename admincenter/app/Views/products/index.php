<?php use Admincenter\Core\Auth; use Admincenter\Licensing\ProductModules; use Admincenter\Sales\PriceList; ?>
<h1>Produkte</h1>
<p class="muted">Für diese WEITBLICK-Produkte können Lizenzen vergeben werden. Der Produktcode ist das, was das Produkt bei der Lizenzprüfung mitschickt. A.R.I.S. ist bewusst ausgenommen.</p>
<table>
  <tr><th>Code</th><th>Name</th><th>Beschreibung</th><th>Preise</th><th>Module</th><th>Pakete</th><th>Aktive Lizenzen</th><th>Status</th><?php if (Auth::can('admin')): ?><th></th><?php endif; ?></tr>
  <?php foreach ($rows as $p): ?>
  <tr>
    <td><code><?= e($p['code']) ?></code></td><td><?= e($p['name']) ?></td><td><?= e($p['description']) ?></td>
    <td class="nowrap"><?php $sum = PriceList::summary((int) $p['id']); ?><a href="<?= e(url('/produkte/' . $p['id'] . '/preise')) ?>"><?= e($sum ?: (Auth::can('admin') ? 'Preise eintragen' : '–')) ?></a></td>
    <td><?php $mods = ProductModules::parse($p['modules'] ?? null); ?>
      <details><summary><?= $mods ? e(count($mods) . ' Module') : 'keine' ?></summary>
        <?php if ($mods): ?><ul class="small"><?php foreach ($mods as $code => $name): ?><li><code><?= e($code) ?></code> <?= e($name) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if (Auth::can('admin')): ?>
        <form class="form" method="post" action="<?= e(url('/produkte/' . $p['id'] . '/module')) ?>"><?= csrf() ?>
          <label>Modulkatalog<textarea name="modules" rows="6" placeholder="CODE = Name, eine Zeile je Modul"><?= e($p['modules'] ?? '') ?></textarea><span class="hint">Die Codes schickt das Admincenter in der Bescheinigung mit. Bestehende Codes nicht umbenennen.</span></label>
          <div class="actions"><button>Module speichern</button></div>
        </form>
        <?php endif; ?>
      </details>
    </td>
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
