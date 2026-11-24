<?php use Admincenter\Core\Auth; ?>
<div class="head">
  <h1><?= e($c['name']) ?></h1>
  <?php if (Auth::can('staff')): ?>
  <div>
    <a class="button" href="<?= e(url('/kunden/' . $c['id'] . '/bearbeiten')) ?>">Bearbeiten</a>
    <a class="button primary" href="<?= e(url('/lizenzen/neu?kunde=' . $c['id'])) ?>">+ Lizenzpaket</a>
  </div>
  <?php endif; ?>
</div>
<section class="card">
  <dl class="facts">
    <dt>Ansprechpartner</dt><dd><?= e($c['contact_person'] ?: '–') ?></dd>
    <dt>E-Mail</dt><dd><?= e($c['email'] ?: '–') ?></dd>
    <dt>Telefon</dt><dd><?= e($c['phone'] ?: '–') ?></dd>
    <dt>Adresse</dt><dd class="pre"><?= e($c['address'] ?: '–') ?></dd>
    <dt>Notizen</dt><dd class="pre"><?= e($c['notes'] ?: '–') ?></dd>
  </dl>
</section>
<section class="card">
  <h2>Lizenzpakete</h2>
  <?php if (!$packages): ?><p class="muted">Noch keine Lizenzen.</p><?php else: ?>
  <table>
    <tr><th>Paket</th><th>Produkt</th><th>Edition</th><th>Vergeben</th><th>Gültig bis</th><th>Status</th></tr>
    <?php foreach ($packages as $p): ?>
    <tr>
      <td><a href="<?= e(url('/lizenzen/' . $p['id'])) ?>">#<?= e($p['id']) ?></a></td>
      <td><?= e($p['product_name']) ?></td><td><?= e($p['edition']) ?></td>
      <td><?= e($p['used']) ?> / <?= e($p['seats']) ?></td>
      <td><?= e($p['valid_until'] ? date_de($p['valid_until']) : 'unbefristet') ?></td>
      <td><span class="badge <?= e($p['status']) ?>"><?= e($p['status'] === 'active' ? 'Aktiv' : 'Gesperrt') ?></span></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
