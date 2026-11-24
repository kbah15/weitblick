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
<div class="split">
<section class="card">
  <h2>Anfragen</h2>
  <?php if (!$inquiries): ?><p class="muted small">Keine Anfragen verknüpft.</p><?php endif; ?>
  <?php foreach ($inquiries as $q): ?>
    <p class="small"><a href="<?= e(url('/anfragen/' . $q['id'])) ?>"><?= e($q['number']) ?></a> · <?= e(date_de($q['received_at'])) ?> · <?= e($q['subject']) ?> <span class="badge <?= e($q['status']) ?>"><?= e(Admincenter\Inquiries\InquiryService::STATUS[$q['status']] ?? $q['status']) ?></span></p>
  <?php endforeach; ?>
</section>
<section class="card">
  <h2>Termine</h2>
  <?php if (!$appointments): ?><p class="muted small">Keine Termine.</p><?php endif; ?>
  <?php foreach ($appointments as $a): ?>
    <p class="small"><a href="<?= e(url('/kalender/' . $a['id'])) ?>"><?= e(date_de($a['starts_at'], !(int) $a['all_day'])) ?> · <?= e($a['title']) ?></a></p>
  <?php endforeach; ?>
  <?php if (Admincenter\Core\Auth::can('staff')): ?><a class="button" href="<?= e(url('/kalender/neu?kunde=' . $c['id'])) ?>">+ Termin anlegen</a><?php endif; ?>
</section>
</div>
<div class="split">
<section class="card">
  <h2>Angebote</h2>
  <?php if (!$quotes): ?><p class="muted small">Keine Angebote.</p><?php endif; ?>
  <?php foreach ($quotes as $q): ?>
    <p class="small"><a href="<?= e(url('/angebote/' . $q['id'])) ?>"><?= e($q['number']) ?></a> · <?= e(date_de($q['quote_date'])) ?> · <?= e($q['title']) ?> · <?= e(Admincenter\Sales\SalesService::money($q['gross_total'])) ?> <span class="badge q-<?= e($q['status']) ?>"><?= e(Admincenter\Sales\SalesService::QUOTE_STATUS[$q['status']]) ?></span></p>
  <?php endforeach; ?>
  <?php if (Admincenter\Core\Auth::can('staff')): ?><a class="button" href="<?= e(url('/angebote/neu?kunde=' . $c['id'])) ?>">+ Angebot erstellen</a><?php endif; ?>
</section>
<section class="card">
  <h2>Aufträge</h2>
  <?php if (!$orders): ?><p class="muted small">Keine Aufträge.</p><?php endif; ?>
  <?php foreach ($orders as $o): ?>
    <p class="small"><a href="<?= e(url('/auftraege/' . $o['id'])) ?>"><?= e($o['number']) ?></a> · <?= e($o['title']) ?> · <?= e(Admincenter\Sales\SalesService::money($o['net_total'])) ?> netto <span class="badge o-<?= e($o['status']) ?>"><?= e(Admincenter\Sales\SalesService::ORDER_STATUS[$o['status']]) ?></span></p>
  <?php endforeach; ?>
</section>
</div>
