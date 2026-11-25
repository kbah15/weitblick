<div class="head">
  <h1>Tickets · Systeme &amp; Schlüssel</h1>
  <a class="button" href="<?= e(url('/tickets')) ?>">Zu den Tickets</a>
</div>

<p class="muted">Jedes System, das Tickets meldet, bekommt einen eigenen Schlüssel. Gespeichert wird nur der Hash, der Schlüssel ist nur direkt nach dem Erzeugen sichtbar. Ein System sieht über die Schnittstelle nur seine eigenen Tickets und nie interne Notizen. Details und Beispiele: <code>docs/TICKETS.md</code>.</p>
<p class="small">Schnittstelle: <code><?= e($apiBase) ?></code> mit Kopfzeile <code>Authorization: Bearer tk_…</code> (oder <code>X-Ticket-Key: tk_…</code>, falls der Hoster den Authorization-Header verwirft).</p>

<?php foreach ($systems as $s): $id = (int) $s['id']; ?>
<section class="card system-card" id="system-<?= e($id) ?>">
  <div class="head">
    <h2><span class="dot" data-dot="<?= e($s['color']) ?>"></span><?= e($s['name']) ?> <span class="muted small"><?= e($s['code']) ?></span></h2>
    <span>
      <?php if (!(int) $s['active']): ?><span class="badge revoked">deaktiviert</span>
      <?php elseif ($s['key_hash']): ?><span class="badge active">Schlüssel aktiv</span>
      <?php else: ?><span class="badge suspended">Kein Schlüssel</span><?php endif; ?>
    </span>
  </div>
  <?php if ($keyFor === $id && $newKey): ?>
    <div class="flash ok">
      <strong>Neuer Schlüssel für <?= e($s['name']) ?> – nur jetzt sichtbar:</strong>
      <pre class="snippet" id="newkey"><?= e($newKey) ?></pre>
      <button type="button" data-copy="newkey">Kopieren</button>
      Im System als Zugangsschlüssel für das Admincenter hinterlegen (nicht in Git, nicht in Notion). Ein früherer Schlüssel gilt nicht mehr.
    </div>
  <?php endif; ?>
  <p class="small"><?= e($s['description'] ?? '') ?></p>
  <p class="small muted">
    <?= e($s['open_count']) ?> offene Tickets
    <?php if ($s['key_hash']): ?> · Schlüssel <?= e($s['key_hint']) ?>, erzeugt <?= e(date_de($s['key_created_at'], true)) ?><?php endif; ?>
    · letzter Zugriff <?= e($s['last_used_at'] ? date_de($s['last_used_at'], true) : 'noch keiner') ?>
    <?php if ($s['assignee_name']): ?> · zuständig: <?= e($s['assignee_name']) ?><?php endif; ?>
    <?= (int) $s['jarvis_visible'] ? '' : ' · <strong>nicht an JARVIS</strong>' ?>
  </p>
  <div class="license-actions">
    <form method="post" action="<?= e(url('/tickets/systeme/' . $id . '/schluessel')) ?>"<?= $s['key_hash'] ? ' data-confirm="Neuen Schlüssel für ' . e($s['name']) . ' erzeugen? Der bisherige funktioniert dann nicht mehr."' : '' ?>><?= csrf() ?><button class="primary"><?= $s['key_hash'] ? 'Neuen Schlüssel erzeugen' : 'Schlüssel erzeugen' ?></button></form>
    <?php if ($s['key_hash']): ?>
      <form method="post" action="<?= e(url('/tickets/systeme/' . $id . '/widerrufen')) ?>" data-confirm="Schlüssel widerrufen? <?= e($s['name']) ?> kann dann keine Tickets mehr melden."><?= csrf() ?><button class="danger">Widerrufen</button></form>
    <?php endif; ?>
    <a class="button" href="<?= e(url('/tickets?system=' . $id)) ?>">Tickets ansehen</a>
  </div>
  <details>
    <summary>Bearbeiten</summary>
    <?= \Admincenter\Core\View::partial('tickets/system_form', ['s' => $s, 'action' => '/tickets/systeme/' . $id, 'users' => $users, 'products' => $products]) ?>
  </details>
</section>
<?php endforeach; ?>

<section class="card" id="neu">
  <h2>Weiteres System anlegen</h2>
  <?= \Admincenter\Core\View::partial('tickets/system_form', ['s' => ['active' => 1, 'color' => '#0f6cbd'], 'action' => '/tickets/systeme/neu', 'users' => $users, 'products' => $products]) ?>
</section>

<form class="card form" method="post" action="<?= e(url('/tickets/einstellungen')) ?>">
  <?= csrf() ?>
  <h2>Benachrichtigung bei neuen Tickets</h2>
  <label>An diese Adressen (wenn beim System nichts eingetragen ist)<input name="notify_email" value="<?= e($notify) ?>" placeholder="leer = alle Administratoren"></label>
  <p class="hint">Derzeit: <?= e($notifyDefault ? implode(', ', $notifyDefault) : 'niemand') ?>. Der Standard-Zuständige eines Systems bekommt die Mail immer zusätzlich. Text und Aussehen: Vorlage „Ticket: Benachrichtigung ans Team“ im E-Mail-Designer.</p>
  <div class="actions"><button class="primary">Speichern</button></div>
</form>
<script src="<?= e(asset('/assets/tickets.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
