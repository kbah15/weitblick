<div class="head">
  <h1>Kunden</h1>
  <a class="button primary" href="<?= e(url('/kunden/neu')) ?>">+ Neuer Kunde</a>
</div>
<form class="filter" method="get" action="<?= e(url('/kunden')) ?>">
  <?= route_field('/kunden') ?>
  <input name="q" value="<?= e($q) ?>" placeholder="Suche nach Name, E-Mail, Ansprechpartner">
  <button>Suchen</button>
</form>
<?php if (!$rows): ?>
  <p class="muted">Noch keine Kunden<?= $q !== '' ? ' zu dieser Suche' : '' ?>.</p>
<?php else: ?>
<table>
  <tr><th>Name</th><th>Ansprechpartner</th><th>E-Mail</th><th>Lizenzpakete</th></tr>
  <?php foreach ($rows as $c): ?>
  <tr>
    <td><a href="<?= e(url('/kunden/' . $c['id'])) ?>"><?= e($c['name']) ?></a></td>
    <td><?= e($c['contact_person']) ?></td><td><?= e($c['email']) ?></td><td><?= e($c['packages']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
