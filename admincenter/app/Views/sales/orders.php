<?php
use Admincenter\Core\Auth;
use Admincenter\Sales\SalesService as S;
$tabs = ['offen' => 'Offen', 'open' => 'Noch nicht begonnen', 'in_progress' => 'In Arbeit', 'done' => 'Erledigt', 'cancelled' => 'Storniert', 'alle' => 'Alle'];
?>
<div class="head">
  <h1>Aufträge</h1>
  <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/auftraege/neu')) ?>">+ Auftrag ohne Angebot</a><?php endif; ?>
</div>
<nav class="tabs">
  <?php foreach ($tabs as $k => $label): ?><a href="<?= e(url('/auftraege?status=' . $k)) ?>"<?= $status === $k ? ' class="active"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
</nav>
<?php if (!$rows): ?><p class="muted">Keine Aufträge in dieser Ansicht. Aufträge entstehen, wenn ein Angebot angenommen wird.</p><?php else: ?>
<table>
  <tr><th>Nummer</th><th>Kunde / Titel</th><th>Fällig</th><th>Zuständig</th><th class="num">Netto</th><th>Status</th></tr>
  <?php foreach ($rows as $r): $late = $r['due_date'] && $r['due_date'] < date('Y-m-d') && in_array($r['status'], ['open', 'in_progress'], true); ?>
  <tr>
    <td class="nowrap"><a href="<?= e(url('/auftraege/' . $r['id'])) ?>"><?= e($r['number']) ?></a><?php if ($r['quote_number']): ?><br><span class="muted small"><?= e($r['quote_number']) ?></span><?php endif; ?></td>
    <td><?= e($r['customer_name'] ?: '–') ?><br><span class="muted small"><?= e($r['title']) ?></span></td>
    <td class="nowrap<?= $late ? ' warn' : '' ?>"><?= e($r['due_date'] ? date_de($r['due_date']) : '–') ?></td>
    <td><?= e($r['assigned_name'] ?? '–') ?></td>
    <td class="num nowrap"><?= e(S::money($r['net_total'])) ?></td>
    <td><span class="badge o-<?= e($r['status']) ?>"><?= e(S::ORDER_STATUS[$r['status']]) ?></span></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
