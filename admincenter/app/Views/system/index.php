<h1>System &amp; Update</h1>
<section class="card">
  <dl class="facts">
    <dt>Version</dt><dd><strong><?= e($version) ?></strong></dd>
    <dt>PHP</dt><dd><?= e($php) ?></dd>
    <dt>Datenbank</dt><dd><?= e($db) ?></dd>
    <dt>Migrationen</dt><dd><?= e(count($applied)) ?> eingespielt<?= $pending ? ', ' . e(count($pending)) . ' offen' : '' ?></dd>
  </dl>
  <?php if ($pending): ?>
  <form method="post" action="<?= e(url('/system/migrieren')) ?>"><?= csrf() ?><button class="primary">Datenbank-Update einspielen</button></form>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Update einspielen</h2>
  <ol>
    <li>Datenbank sichern (Hoster-Backup oder phpMyAdmin-Export).</li>
    <li>Update-ZIP entpacken und alle Dateien hochladen, <strong>außer</strong> <code>config/config.php</code> und <code>storage/</code>.</li>
    <li>Admincenter aufrufen. Neue Datenbank-Tabellen werden beim ersten Aufruf automatisch angelegt.</li>
  </ol>
</section>
<section class="card">
  <h2>Öffentlicher Lizenz-Schlüssel</h2>
  <p class="muted">Diesen Schlüssel bekommen die Produkte (SafetyHub, ELINA …), um die Lizenzbescheinigung zu prüfen. Er ist nicht geheim.</p>
  <pre><?= e($publicKey) ?></pre>
</section>
