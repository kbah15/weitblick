<h1>Cockpit</h1>
<?php use Admincenter\Inquiries\InquiryService; ?>
<div class="tiles">
  <a class="tile<?= $newInquiries ? ' hot' : '' ?>" href="<?= e(url('/anfragen?status=new')) ?>"><strong><?= e($newInquiries) ?></strong>neue Anfragen</a>
  <a class="tile" href="<?= e(url('/kunden')) ?>"><strong><?= e($counts['customers']) ?></strong>Kunden</a>
  <a class="tile" href="<?= e(url('/lizenzen')) ?>"><strong><?= e($counts['packages']) ?></strong>aktive Lizenzpakete</a>
  <a class="tile" href="<?= e(url('/lizenzen')) ?>"><strong><?= e($counts['licenses']) ?></strong>aktive Lizenzen</a>
  <div class="tile"><strong><?= e($counts['activations']) ?></strong>aktivierte Geräte</div>
</div>

<section class="card">
  <div class="head"><h2>Termine heute und morgen</h2><a href="<?= e(url('/kalender')) ?>">Kalender</a></div>
  <div class="agenda">
  <?php $labels = ['Heute', 'Morgen']; $n = 0; foreach ($agenda as $date => $events): ?>
    <div>
      <h3><?= e($labels[$n++] ?? '') ?> · <?= e(date_de($date)) ?></h3>
      <?php if (!$events): ?><p class="muted small">Keine Termine.</p><?php endif; ?>
      <?php foreach ($events as $ev): ?>
        <a class="ev <?= $ev['feed_id'] ? 'feed' : 'own' ?><?= (int) $ev['all_day'] ? ' allday' : '' ?>"<?= $ev['feed_color'] ? ' data-color="' . e($ev['feed_color']) . '"' : '' ?> href="<?= e(url('/kalender/' . $ev['id'])) ?>">
          <?php if ($ev['time'] !== '' && !$ev['continued']): ?><span class="t"><?= e($ev['time']) ?>–<?= e($ev['time_end']) ?></span> <?php endif; ?><?= e($ev['title']) ?><?php if ($ev['location']): ?><span class="m"> · <?= e($ev['location']) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<script src="<?= e(asset('/assets/calendar.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>

<section class="card">
  <div class="head"><h2>Anfragen</h2><a href="<?= e(url('/anfragen')) ?>">Alle Anfragen</a></div>
  <?php if (!$inquiries): ?>
    <p class="muted">Keine neuen oder offenen Anfragen.</p>
  <?php else: ?>
  <table>
    <?php foreach ($inquiries as $q): ?>
    <tr<?= $q['status'] === 'new' ? ' class="unread"' : '' ?>>
      <td class="nowrap"><?= e(date_de($q['received_at'], true)) ?></td>
      <td><a href="<?= e(url('/anfragen/' . $q['id'])) ?>"><?= e($q['subject']) ?></a><br><span class="muted small"><?= e($q['number']) ?> · <?= e($q['name'] ?: $q['email']) ?><?= $q['company'] ? ', ' . e($q['company']) : '' ?></span></td>
      <td><span class="badge <?= e($q['status']) ?>"><?= e(InquiryService::STATUS[$q['status']] ?? $q['status']) ?></span></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Jetzt erledigen</h2>
  <?php if (!$expiring && !$unsent): ?>
    <p class="muted">Nichts Dringendes. Alle Lizenzen sind versendet und keine läuft in den nächsten 30 Tagen ab.</p>
  <?php endif; ?>
  <?php if ($unsent): ?>
    <p><?= e($unsent) ?> aktive Lizenz(en) wurden noch nicht per E-Mail versendet. Zum Versenden in der Lizenz „Neu ausstellen und senden“ wählen.</p>
  <?php endif; ?>
  <?php if ($expiring): ?>
    <p>Diese Lizenzpakete laufen in den nächsten 30 Tagen ab:</p>
    <table>
      <tr><th>Kunde</th><th>Produkt</th><th>Lizenzen</th><th>Gültig bis</th><th></th></tr>
      <?php foreach ($expiring as $p): ?>
      <tr>
        <td><?= e($p['customer_name']) ?></td><td><?= e($p['product_name']) ?></td><td><?= e($p['seats']) ?></td>
        <td><?= e(date_de($p['valid_until'])) ?></td>
        <td><a href="<?= e(url('/lizenzen/' . $p['id'])) ?>">Öffnen</a></td>
      </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</section>

<section class="card">
  <h2>Demnächst im Cockpit</h2>
  <p class="muted">Angebote &amp; Aufträge (1.4.0) und JARVIS (1.5.0) kommen als eigene Module dazu.</p>
</section>

<section class="card">
  <h2>Letzte Vorgänge</h2>
  <?php if (!$recent): ?><p class="muted">Noch keine Vorgänge.</p><?php else: ?>
  <table>
    <?php foreach ($recent as $r): ?>
    <tr><td class="nowrap"><?= e(date_de($r['created_at'], true)) ?></td><td><?= e($r['user_name'] ?? 'System') ?></td><td><?= e($r['action']) ?></td><td><?= e($r['details']) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
