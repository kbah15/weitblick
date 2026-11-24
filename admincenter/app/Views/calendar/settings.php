<?php use Admincenter\Calendar\CalendarService as C; ?>
<div class="head">
  <h1>Kalender · Outlook &amp; Google</h1>
  <a class="button" href="<?= e(url('/kalender')) ?>">Zum Kalender</a>
</div>

<section class="card">
  <h2>Verbundene Kalender</h2>
  <p class="muted small">Termine aus Outlook und Google werden alle 15 Minuten übernommen (beim Öffnen von Kalender oder Cockpit, oder per Cronjob) und hier nur angezeigt. Geändert werden sie weiter in Outlook bzw. Google.</p>
  <?php if (!$feeds): ?><p class="muted">Noch kein Kalender verbunden.</p><?php else: ?>
  <table>
    <tr><th>Name</th><th>Art</th><th>Stand</th><th></th></tr>
    <?php foreach ($feeds as $f): ?>
    <tr>
      <td><span class="ev feed" data-color="<?= e($f['color']) ?>"><?= e($f['name']) ?></span><?= (int) $f['active'] ? '' : ' <span class="muted small">(ausgeblendet)</span>' ?></td>
      <td><?= e(C::PROVIDERS[$f['provider']] ?? $f['provider']) ?></td>
      <td class="small"><?= e(date_de($f['last_sync_at'], true)) ?> · <?= e($f['event_count']) ?> Termine<?php if ($f['last_error']): ?><br><span class="warn"><?= e($f['last_error']) ?></span><?php endif; ?></td>
      <td>
        <div class="license-actions">
          <form method="post" action="<?= e(url('/kalender/abo/' . $f['id'] . '/abgleichen')) ?>"><?= csrf() ?><button>Jetzt abgleichen</button></form>
          <form method="post" action="<?= e(url('/kalender/abo/' . $f['id'] . '/umschalten')) ?>"><?= csrf() ?><button><?= (int) $f['active'] ? 'Ausblenden' : 'Einblenden' ?></button></form>
          <form method="post" action="<?= e(url('/kalender/abo/' . $f['id'] . '/loeschen')) ?>" data-confirm="Kalender „<?= e($f['name']) ?>“ trennen?"><?= csrf() ?><button class="danger">Trennen</button></form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>

<form class="card form" method="post" action="<?= e(url('/kalender/abo/neu')) ?>">
  <?= csrf() ?>
  <h2>Kalender verbinden</h2>
  <div class="row">
    <label>Name<input name="name" required placeholder="z. B. Andreas Outlook"></label>
    <label>Art
      <select name="provider"><?php foreach (C::PROVIDERS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select>
    </label>
    <label>Farbe<input type="color" name="color" value="#1b6ca8"></label>
  </div>
  <label>ICS-Adresse des Kalenders<input name="url" required placeholder="https://outlook.office365.com/owa/calendar/…/calendar.ics" autocomplete="off">
    <span class="hint">Die Adresse wird verschlüsselt gespeichert – wer sie kennt, kann den Kalender lesen.</span></label>
  <button class="primary">Verbinden</button>
  <details class="spaced-top">
    <summary>So finden Sie die ICS-Adresse</summary>
    <p><strong>Outlook / Microsoft 365:</strong> outlook.office.com → Zahnrad (Einstellungen) → Kalender → Freigegebene Kalender → „Kalender veröffentlichen“: Kalender wählen, „Kann alle Details anzeigen“, Veröffentlichen. Den <em>ICS</em>-Link kopieren.</p>
    <p><strong>Google Kalender:</strong> calendar.google.com → bei „Meine Kalender“ ⋮ neben dem Kalender → Einstellungen und Freigabe → ganz unten „Privatadresse im iCal-Format“ kopieren.</p>
  </details>
</form>

<section class="card">
  <h2>Admincenter-Termine in Outlook und Google sehen</h2>
  <p class="muted small">Diese Adresse in Outlook („Kalender hinzufügen“ → „Aus dem Internet abonnieren“) oder Google („Weitere Kalender“ + → „Per URL“) eintragen. Dann erscheinen die hier angelegten Termine dort automatisch. Outlook und Google aktualisieren Abos je nach Anbieter alle paar Stunden.</p>
  <pre class="snippet"><?= e($exportUrl) ?></pre>
  <form method="post" action="<?= e(url('/kalender/export-neu')) ?>" data-confirm="Neue Abo-Adresse erzeugen? Bestehende Abos in Outlook/Google hören auf zu funktionieren."><?= csrf() ?><button class="link">Neue Abo-Adresse erzeugen</button></form>
</section>
