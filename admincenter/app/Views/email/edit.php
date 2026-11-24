<?php use Admincenter\Mail\MailTemplates; ?>
<div class="head">
  <h1>Vorlage: <?= e($def['name']) ?></h1>
  <a class="button" href="<?= e(url('/emails')) ?>">Zurück zum Designer</a>
</div>
<p class="muted"><?= e($def['description']) ?></p>

<div class="split">
<form class="card form" method="post" action="<?= e(url('/emails/vorlage?k=' . $key)) ?>">
  <?= csrf() ?>
  <input type="hidden" name="k" value="<?= e($key) ?>">
  <label>Betreff<input name="subject" value="<?= e($tpl['subject']) ?>" required maxlength="255"></label>
  <label>Text<textarea name="body" rows="18" class="mono" required><?= e($tpl['body']) ?></textarea></label>
  <div class="actions">
    <button class="primary">Speichern</button>
    <button formaction="<?= e(url('/emails/vorschau?k=' . $key)) ?>" formtarget="vorschau">Vorschau aktualisieren</button>
  </div>
</form>

<section class="card">
  <h2>Vorschau (mit Beispieldaten)</h2>
  <iframe class="mail-preview tall" name="vorschau" src="<?= e(url('/emails/vorschau?k=' . $key)) ?>" title="Vorschau"></iframe>
  <div class="actions">
    <form method="post" action="<?= e(url('/emails/test')) ?>"><?= csrf() ?><input type="hidden" name="k" value="<?= e($key) ?>"><button>Testmail an mich senden</button></form>
    <?php if ($tpl['custom']): ?>
    <form method="post" action="<?= e(url('/emails/zuruecksetzen')) ?>" data-confirm="Eigenen Text verwerfen und Standardtext wiederherstellen?"><?= csrf() ?><input type="hidden" name="k" value="<?= e($key) ?>"><button class="danger">Auf Standard zurücksetzen</button></form>
    <?php endif; ?>
  </div>
</section>
</div>

<section class="card">
  <h2>Platzhalter und Gestaltung</h2>
  <table class="compact">
    <?php foreach ($def['placeholders'] + MailTemplates::GLOBAL_PLACEHOLDERS as $ph => $desc): ?>
      <tr><td><code>{{<?= e($ph) ?>}}</code></td><td><?= e($desc) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <table class="compact">
    <tr><td><code>**fett**</code></td><td>fetter Text</td></tr>
    <tr><td>Leerzeile</td><td>neuer Absatz</td></tr>
    <tr><td><code>[[box]] … [[/box]]</code></td><td>hervorgehobener Kasten; Zeilen „Bezeichnung: Wert“ werden zur Tabelle</td></tr>
    <tr><td><code>[[button Text | https://…]]</code></td><td>Schaltfläche mit Link</td></tr>
  </table>
</section>
