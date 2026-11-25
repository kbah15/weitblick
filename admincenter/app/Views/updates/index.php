<?php use Admincenter\Core\Auth; use Admincenter\Updates\UpdateService as U; ?>
<div class="head">
  <h1>Updates</h1>
  <?php if (Auth::can('admin')): ?><a class="button primary" href="<?= e(url('/updates/neu')) ?>">Neues Update</a><?php endif; ?>
</div>
<p class="muted">Neue Versionen der Produkte hier hochladen, ankündigen und freigeben. Jede installierte Version fragt regelmäßig nach (mit ihrer Lizenz), zeigt die Ankündigung an und kann das Update nach der Freigabe selbst herunterladen und installieren. Testversionen (<code>-test.1</code>) gehen nur an Pakete mit Edition TEST oder INTERN.</p>

<h2>Installationen je Produkt</h2>
<table>
  <tr><th>Produkt</th><th>Installationen</th><th>Neueste freigegeben</th><th>Verteilung der Versionen</th></tr>
  <?php foreach ($products as $p): $s = $spread[(int) $p['id']] ?? []; $total = array_sum($s); if ($total === 0 && !isset($latest[(int) $p['id']])) { continue; } $cur = $latest[(int) $p['id']] ?? null; ?>
  <tr>
    <td><?= e($p['name']) ?></td>
    <td><?= e($total) ?></td>
    <td><?= $cur ? e($cur) : '<span class="muted">–</span>' ?></td>
    <td class="small"><?php $parts = []; foreach ($s as $ver => $n) { $parts[] = '<span class="' . ($cur && $ver === $cur ? 'ver-current' : ($ver === '' ? 'muted' : '')) . '">' . e($ver === '' ? 'unbekannt' : $ver) . ': ' . e($n) . '</span>'; } echo $parts ? implode(' · ', $parts) : '<span class="muted">noch keine Installation</span>'; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<p class="hint">„unbekannt“: Die Installation hat ihre Version noch nicht gemeldet (Produkt noch ohne Update-Client).</p>

<h2>Versionen</h2>
<?php if (!$releases): ?>
  <p class="muted">Noch kein Update angelegt.</p>
<?php else: ?>
<table>
  <tr><th>Produkt</th><th>Version</th><th>Titel</th><th>Art</th><th>Status</th><th>Installiert</th><th>Angelegt</th></tr>
  <?php foreach ($releases as $r): $st = U::effectiveStatus($r); $c = U::counts((int) $r['id']); ?>
  <tr>
    <td><?= e($r['product_name']) ?></td>
    <td><a href="<?= e(url('/updates/' . $r['id'])) ?>"><strong><?= e($r['version']) ?></strong></a></td>
    <td><?= e($r['title']) ?><?php if ($r['priority'] !== 'normal'): ?> <span class="badge pr-<?= e($r['priority']) ?>"><?= e(U::PRIORITIES[$r['priority']]) ?></span><?php endif; ?></td>
    <td class="small"><?= e(U::KINDS[$r['kind']] ?? $r['kind']) ?></td>
    <td><span class="badge rel-<?= e($st) ?>"><?= e(U::STATUS[$st] ?? $st) ?></span><?php if ($st === 'announced' && $r['available_at']): ?><span class="muted small"> ab <?= e(date_de($r['available_at'], true)) ?></span><?php endif; ?></td>
    <td class="small"><?= e($c['installed']) ?><?= $c['failed'] ? ' · <span class="err">' . e($c['failed']) . ' Fehler</span>' : '' ?></td>
    <td class="small"><?= e(date_de($r['created_at'])) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
