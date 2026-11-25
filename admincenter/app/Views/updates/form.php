<?php use Admincenter\Updates\UpdateService as U; $draft = $r === null || $r['status'] === 'draft'; ?>
<h1><?= $r ? 'Update bearbeiten: ' . e($r['product_name'] . ' ' . $r['version']) : 'Neues Update' ?></h1>
<?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" enctype="multipart/form-data" action="<?= e(url($r ? '/updates/' . $r['id'] . '/bearbeiten' : '/updates/neu')) ?>">
  <?= csrf() ?>
  <div class="row">
    <label>Produkt *
      <?php if ($r): ?>
        <input value="<?= e($r['product_name']) ?>" disabled><input type="hidden" name="product_id" value="<?= e($r['product_id']) ?>">
      <?php else: ?>
      <select name="product_id" required>
        <option value="">– wählen –</option>
        <?php foreach ($products as $p): ?><option value="<?= e($p['id']) ?>"<?= (int) ($v['product_id'] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
      </select>
      <?php endif; ?>
    </label>
    <label>Version *<input name="version" required value="<?= e($v['version'] ?? '') ?>" placeholder="z. B. 1.4.0" pattern="\d+\.\d+\.\d+(-test\.\d+)?"<?= $draft ? '' : ' readonly' ?>><span class="hint">HAUPT.NEBEN.KORREKTUR, Testversion mit -test.1<?= $draft ? '' : ' · nach der Ankündigung fix' ?></span></label>
  </div>
  <label>Titel *<input name="title" required maxlength="190" value="<?= e($v['title'] ?? '') ?>" placeholder="z. B. Neue Funktion: Unterweisungen per QR-Code"></label>
  <label>Was ist neu?
    <textarea name="notes" rows="8" placeholder="Eine Zeile je Änderung. Steht so in der Ankündigung im Produkt und in der E-Mail."><?= e($v['notes'] ?? '') ?></textarea>
  </label>
  <div class="row">
    <label>Art
      <select name="kind"><?php foreach (U::KINDS as $k => $l): ?><option value="<?= e($k) ?>"<?= ($v['kind'] ?? 'funktion') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    </label>
    <label>Dringlichkeit
      <select name="priority"><?php foreach (U::PRIORITIES as $k => $l): ?><option value="<?= e($k) ?>"<?= ($v['priority'] ?? 'normal') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
      <span class="hint">Sicherheitsupdates werden im Produkt deutlich hervorgehoben.</span>
    </label>
  </div>
  <div class="row">
    <label>Verfügbar ab<input type="datetime-local" name="available_at" value="<?= e($v['available_at'] ?? '') ?>"><span class="hint">leer = beim Klick auf „Freigeben“. Mit Datum: ankündigen, die Freigabe passiert dann von selbst.</span></label>
    <label>Mindestversion<input name="min_version" value="<?= e($v['min_version'] ?? '') ?>" placeholder="z. B. 1.2.0"><span class="hint">Ältere Installationen müssen zuerst auf diese Version. Leer = von jeder Version.</span></label>
  </div>
  <div class="row">
    <label>Verteilung<input type="number" name="rollout_percent" min="1" max="100" value="<?= e($v['rollout_percent'] ?? 100) ?>"><span class="hint">% der Installationen. Z. B. erst 20 %, dann auf 100 % erhöhen.</span></label>
    <label class="check"><input type="checkbox" name="auto_install" value="1"<?= !empty($v['auto_install']) ? ' checked' : '' ?>> Automatisch installieren erlaubt<span class="hint">Installationen, die das eingeschaltet haben, spielen das Update ohne Klick ein (z. B. per Cronjob).</span></label>
  </div>
  <?php if ($draft): ?>
  <fieldset class="plain">
    <legend><?= $r ? 'ZIP-Datei tauschen (optional)' : 'ZIP-Datei des Updates *' ?></legend>
    <?php if ($r && $r['file_name']): ?><p class="small muted">Aktuell: <?= e(number_format((int) $r['file_size'] / 1024, 0, ',', '.')) ?> KB · SHA-256 <code><?= e(substr((string) $r['file_sha256'], 0, 16)) ?>…</code></p><?php endif; ?>
    <label>Hochladen<input type="file" name="file" accept=".zip,application/zip"><span class="hint">höchstens <?= e($maxUpload) ?> (Grenze des Servers). Inhalt wie das Produkt-ZIP, z. B. <code>safetyhub/…</code>. <code>config</code>- und <code>storage</code>-Ordner gehören nicht hinein.</span></label>
    <label>oder aus dem Eingang
      <select name="inbox"><option value="">–</option><?php foreach ($inbox as $f): ?><option<?= ($v['inbox'] ?? '') === $f ? ' selected' : '' ?>><?= e($f) ?></option><?php endforeach; ?></select>
      <span class="hint">Große Dateien per FTP nach <code>admincenter/storage/releases/eingang/</code> laden.</span>
    </label>
  </fieldset>
  <?php endif; ?>
  <div class="actions"><button class="primary"><?= $r ? 'Speichern' : 'Als Entwurf anlegen' ?></button><a href="<?= e(url($r ? '/updates/' . $r['id'] : '/updates')) ?>">Abbrechen</a></div>
</form>
