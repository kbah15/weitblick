<h1>Protokoll</h1>
<p class="muted">Alle Vorgänge im Admincenter. Lizenzschlüssel und Passwörter stehen hier nie drin.</p>
<table>
  <tr><th>Zeit</th><th>Benutzer</th><th>Vorgang</th><th>Objekt</th><th>Details</th><th>IP</th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td class="nowrap"><?= e(date_de($r['created_at'], true)) ?></td>
    <td><?= e($r['user_name'] ?? 'System/API') ?></td>
    <td><?= e($r['action']) ?></td>
    <td><?= e($r['entity'] ? $r['entity'] . ' #' . $r['entity_id'] : '') ?></td>
    <td><?= e($r['details']) ?></td>
    <td class="muted small"><?= e($r['ip']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<p>
  <?php if ($page > 1): ?><a href="<?= e(url('/protokoll?seite=' . ($page - 1))) ?>">← Neuere</a><?php endif; ?>
  <?php if (count($rows) === 100): ?> <a href="<?= e(url('/protokoll?seite=' . ($page + 1))) ?>">Ältere →</a><?php endif; ?>
</p>
