<div class="head">
  <h1>JARVIS · Einstellungen</h1>
  <a class="button" href="<?= e(url('/jarvis')) ?>">Zu JARVIS</a>
</div>

<section class="card">
  <h2>Zugang für den JARVIS-Dienst</h2>
  <p class="muted small">JARVIS läuft als eigener Dienst und holt sich mit diesem Schlüssel das Briefing, sucht im Admincenter und legt Vorschläge ab. JARVIS kann damit nichts senden, ändern oder löschen – jeder Vorschlag wartet auf deine Entscheidung. Geliefert werden nur WEITBLICK-Daten.</p>
  <?php if ($newToken): ?>
    <div class="flash ok">
      <strong>Neuer Schlüssel – nur jetzt sichtbar:</strong>
      <pre class="snippet"><?= e($newToken) ?></pre>
      Im JARVIS-Dienst als Zugangsschlüssel für das Admincenter hinterlegen (nicht in Git, nicht in Notion). Ein früherer Schlüssel gilt nicht mehr.
    </div>
  <?php endif; ?>
  <p>Status: <?php if ($hasToken): ?><span class="badge active">Schlüssel aktiv</span> <span class="small muted">erzeugt <?= e(date_de($tokenCreated, true)) ?> · letzter Zugriff <?= e($lastAccess !== '' ? date_de($lastAccess, true) : 'noch keiner') ?></span><?php else: ?><span class="badge suspended">Kein Schlüssel</span><?php endif; ?></p>
  <p class="small">Schnittstelle: <code><?= e($apiBase) ?>…</code> mit Kopfzeile <code>Authorization: Bearer jv_…</code> – Details in <code>docs/JARVIS.md</code>.</p>
  <div class="license-actions">
    <form method="post" action="<?= e(url('/jarvis/schluessel')) ?>"<?= $hasToken ? ' data-confirm="Neuen Schlüssel erzeugen? Der bisherige funktioniert dann nicht mehr."' : '' ?>><?= csrf() ?><button class="primary"><?= $hasToken ? 'Neuen Schlüssel erzeugen' : 'Schlüssel erzeugen' ?></button></form>
    <?php if ($hasToken): ?>
    <form method="post" action="<?= e(url('/jarvis/schluessel/widerrufen')) ?>" data-confirm="Schlüssel widerrufen? JARVIS hat dann keinen Zugriff mehr."><?= csrf() ?><button class="danger">Widerrufen</button></form>
    <?php endif; ?>
  </div>
</section>

<form class="card form" method="post" action="<?= e(url('/jarvis/einstellungen')) ?>">
  <?= csrf() ?>
  <h2>Tagesbriefing per E-Mail und Verknüpfung</h2>
  <label class="check"><input type="checkbox" name="briefing_enabled" value="1"<?= $s['briefing_enabled'] === '1' ? ' checked' : '' ?>> Briefing jeden Tag per E-Mail senden</label>
  <div class="row">
    <label>An E-Mail-Adresse<input type="email" name="briefing_email" value="<?= e($s['briefing_email']) ?>" placeholder="z. B. andreas@weitblick.at"></label>
    <label>Ab Uhrzeit
      <select name="briefing_hour"><?php for ($h = 5; $h <= 12; $h++): ?><option value="<?= $h ?>"<?= (int) $s['briefing_hour'] === $h ? ' selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?></select>
    </label>
  </div>
  <p class="hint">Gesendet wird einmal am Tag, sobald nach dieser Uhrzeit der Cronjob läuft (siehe Anfragen → Einstellungen) oder jemand das Cockpit öffnet. Text und Aussehen: Vorlage „JARVIS: Tagesbriefing“ im E-Mail-Designer.<?= $s['briefing_last'] !== '' ? ' Zuletzt gesendet am ' . e(date_de($s['briefing_last'])) . '.' : '' ?></p>
  <label>Adresse der JARVIS-Oberfläche (optional)<input name="url" value="<?= e($s['url']) ?>" placeholder="z. B. https://jarvis.weitblick.at"></label>
  <p class="hint">Nur für den Knopf „JARVIS öffnen“. Das Admincenter verbindet sich nicht selbst mit JARVIS.</p>
  <div class="actions"><button class="primary">Speichern</button></div>
</form>

<form class="card" method="post" action="<?= e(url('/jarvis/briefing-test')) ?>">
  <?= csrf() ?>
  <h2>Briefing testen</h2>
  <p class="muted small">Schickt das heutige Briefing sofort an die Adresse oben (oder an dich, wenn keine eingetragen ist).</p>
  <button>Briefing jetzt senden</button>
</form>
