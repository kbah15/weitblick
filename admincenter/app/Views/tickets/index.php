<?php
use Admincenter\Core\Auth;
use Admincenter\Tickets\TicketService as T;
$tabs = ['offen' => 'Offen', 'new' => 'Neu', 'open' => 'In Bearbeitung', 'waiting' => 'Wartet', 'resolved' => 'Gelöst', 'closed' => 'Geschlossen', 'alle' => 'Alle'];
$openCount = ($counts['new'] ?? 0) + ($counts['open'] ?? 0) + ($counts['waiting'] ?? 0);
$link = static function (array $over) use ($status, $system, $priority, $mine, $q): string {
    $p = array_merge(['status' => $status, 'system' => $system, 'prioritaet' => $priority, 'meine' => $mine ? '1' : '', 'q' => $q], $over);
    return url('/tickets?' . http_build_query(array_filter($p, static fn ($v) => $v !== '' && $v !== null)));
};
?>
<div class="head">
  <h1>Tickets</h1>
  <div class="actions">
    <?php if (Auth::can('admin')): ?><a class="button" href="<?= e(url('/tickets/systeme')) ?>">Systeme &amp; Schlüssel</a><?php endif; ?>
    <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/tickets/neu')) ?>">+ Ticket erfassen</a><?php endif; ?>
  </div>
</div>

<?php if ($urgent): ?>
  <div class="flash error"><strong><?= e($urgent) ?> dringende<?= $urgent === 1 ? 's' : '' ?> Ticket<?= $urgent === 1 ? '' : 's' ?> offen.</strong> <a href="<?= e($link(['status' => 'offen', 'prioritaet' => 'urgent'])) ?>">Anzeigen</a></div>
<?php endif; ?>

<div class="systems-bar">
  <a class="sys<?= $system === '' ? ' active' : '' ?>" href="<?= e($link(['system' => ''])) ?>">Alle Systeme</a>
  <?php foreach ($systems as $s): ?>
    <a class="sys<?= $system === (string) $s['id'] ? ' active' : '' ?>" href="<?= e($link(['system' => (string) $s['id']])) ?>"><span class="dot" data-dot="<?= e($s['color']) ?>"></span><?= e($s['name']) ?><?= (int) $s['open_count'] ? ' <b>' . e($s['open_count']) . '</b>' : '' ?></a>
  <?php endforeach; ?>
  <a class="sys<?= $system === 'manuell' ? ' active' : '' ?>" href="<?= e($link(['system' => 'manuell'])) ?>">Manuell</a>
</div>

<nav class="tabs">
  <?php foreach ($tabs as $k => $label):
      $n = $k === 'offen' ? $openCount : ($k === 'alle' ? null : ($counts[$k] ?? 0)); ?>
    <a href="<?= e($link(['status' => $k])) ?>"<?= $status === $k ? ' class="active"' : '' ?>><?= e($label) ?><?= $n !== null ? ' <span>' . e($n) . '</span>' : '' ?></a>
  <?php endforeach; ?>
</nav>

<form class="filter" method="get" action="<?= e(url('/tickets')) ?>">
  <?= route_field('/tickets') ?>
  <input type="hidden" name="status" value="<?= e($status) ?>">
  <input type="hidden" name="system" value="<?= e($system) ?>">
  <select name="prioritaet" aria-label="Priorität">
    <option value="">Jede Priorität</option>
    <?php foreach (T::PRIORITY as $k => $label): ?><option value="<?= e($k) ?>"<?= $priority === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select>
  <label class="check"><input type="checkbox" name="meine" value="1"<?= $mine ? ' checked' : '' ?>> nur meine</label>
  <input name="q" value="<?= e($q) ?>" placeholder="Nummer, Titel, Text, Melder, Referenz">
  <button>Filtern</button>
</form>

<?php if (!$rows): ?>
  <p class="muted">Keine Tickets<?= $q !== '' ? ' zu dieser Suche' : ' in dieser Ansicht' ?>.</p>
<?php else: ?>
<table class="tickets">
  <tr><th>Eingang</th><th>Nummer</th><th>System</th><th>Titel</th><th>Priorität</th><th>Status</th><th>Zuständig</th></tr>
  <?php foreach ($rows as $r): ?>
  <tr<?= $r['status'] === 'new' ? ' class="unread"' : '' ?>>
    <td class="nowrap"><?= e(date_de($r['created_at'], true)) ?></td>
    <td class="nowrap"><a href="<?= e(url('/tickets/' . $r['id'])) ?>"><?= e($r['number']) ?></a></td>
    <td class="nowrap"><?php if ($r['system_name']): ?><span class="dot" data-dot="<?= e($r['system_color']) ?>"></span><?= e($r['system_name']) ?><?php else: ?><span class="muted">Manuell</span><?php endif; ?></td>
    <td><a href="<?= e(url('/tickets/' . $r['id'])) ?>"><?= e($r['title']) ?></a><br><span class="muted small"><?= e(T::TYPES[$r['type']] ?? $r['type']) ?><?= ($r['reporter_name'] || $r['reporter_email']) ? ' · ' . e($r['reporter_name'] ?: $r['reporter_email']) : '' ?><?= $r['customer_name'] ? ' · ' . e($r['customer_name']) : '' ?></span></td>
    <td><span class="badge p-<?= e($r['priority']) ?>"><?= e(T::PRIORITY[$r['priority']] ?? $r['priority']) ?></span></td>
    <td><span class="badge t-<?= e($r['status']) ?>"><?= e(T::STATUS[$r['status']] ?? $r['status']) ?></span></td>
    <td><?= e($r['assigned_name'] ?? '–') ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<script src="<?= e(asset('/assets/tickets.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
