<?php
use Admincenter\Core\Auth;
use Admincenter\Inquiries\InquiryService as S;
$tabs = ['offen' => 'Offen', 'new' => 'Neu', 'waiting' => 'Wartet auf Kunden', 'done' => 'Erledigt', 'spam' => 'Spam', 'alle' => 'Alle'];
$openCount = ($counts['new'] ?? 0) + ($counts['open'] ?? 0) + ($counts['waiting'] ?? 0);
?>
<div class="head">
  <h1>Anfragen</h1>
  <div class="actions">
    <?php if (Auth::can('staff') && $mailbox): ?>
      <form method="post" action="<?= e(url('/anfragen/abrufen')) ?>"><?= csrf() ?><button>Postfach abrufen</button></form>
    <?php endif; ?>
    <?php if (Auth::can('admin')): ?><a class="button" href="<?= e(url('/anfragen/einstellungen')) ?>">Einstellungen</a><?php endif; ?>
    <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/anfragen/neu')) ?>">+ Anfrage erfassen</a><?php endif; ?>
  </div>
</div>

<nav class="tabs">
  <?php foreach ($tabs as $k => $label):
      $n = $k === 'offen' ? $openCount : ($k === 'alle' ? null : ($counts[$k] ?? 0)); ?>
    <a href="<?= e(url('/anfragen?status=' . $k)) ?>"<?= $status === $k ? ' class="active"' : '' ?>><?= e($label) ?><?= $n !== null ? ' <span>' . e($n) . '</span>' : '' ?></a>
  <?php endforeach; ?>
</nav>

<form class="filter" method="get" action="<?= e(url('/anfragen')) ?>">
  <?= route_field('/anfragen') ?>
  <input type="hidden" name="status" value="<?= e($status) ?>">
  <input name="q" value="<?= e($q) ?>" placeholder="Suche nach Nummer, Name, Firma, E-Mail, Text">
  <button>Suchen</button>
</form>

<?php if (!$rows): ?>
  <p class="muted">Keine Anfragen<?= $q !== '' ? ' zu dieser Suche' : ' in dieser Ansicht' ?>.</p>
<?php else: ?>
<table>
  <tr><th>Eingang</th><th>Nummer</th><th>Von</th><th>Betreff</th><th>Status</th><th>Zuständig</th></tr>
  <?php foreach ($rows as $r): ?>
  <tr<?= $r['status'] === 'new' ? ' class="unread"' : '' ?>>
    <td class="nowrap"><?= e(date_de($r['received_at'], true)) ?><br><span class="muted small"><?= e(S::SOURCES[$r['source']] ?? $r['source']) ?></span></td>
    <td class="nowrap"><a href="<?= e(url('/anfragen/' . $r['id'])) ?>"><?= e($r['number']) ?></a></td>
    <td><?= e($r['name'] ?: $r['email']) ?><?php if ($r['company'] || $r['customer_name']): ?><br><span class="muted small"><?= e($r['customer_name'] ?: $r['company']) ?></span><?php endif; ?></td>
    <td><a href="<?= e(url('/anfragen/' . $r['id'])) ?>"><?= e($r['subject']) ?></a></td>
    <td><span class="badge <?= e($r['status']) ?>"><?= e(S::STATUS[$r['status']] ?? $r['status']) ?></span></td>
    <td><?= e($r['assigned_name'] ?? '–') ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<?php if ($mailbox && $lastFetch): ?>
  <p class="muted small">Postfach zuletzt abgerufen: <?= e(date_de($lastFetch['at'] ?? null, true)) ?><?= !empty($lastFetch['error']) ? ' · Fehler: ' . e($lastFetch['error']) : '' ?>. Beim Öffnen dieser Seite wird höchstens alle 5 Minuten automatisch abgerufen.</p>
<?php elseif (!$mailbox && Auth::can('admin')): ?>
  <p class="muted small">Postfach und Website-Formular richten Sie unter <a href="<?= e(url('/anfragen/einstellungen')) ?>">Einstellungen</a> ein.</p>
<?php endif; ?>
