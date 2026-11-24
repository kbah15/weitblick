<?php $v = static fn (string $k): string => (string) ($i[$k] ?? ''); ?>
<h1>Anfrage erfassen</h1>
<p class="muted">Für Anfragen per Telefon oder im Gespräch. Es geht keine Eingangsbestätigung an den Kunden.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" action="<?= e(url('/anfragen/neu')) ?>">
  <?= csrf() ?>
  <div class="row">
    <label>Name<input name="name" value="<?= e($v('name')) ?>" maxlength="190"></label>
    <label>Unternehmen<input name="company" value="<?= e($v('company')) ?>" maxlength="190"></label>
  </div>
  <div class="row">
    <label>E-Mail<input type="email" name="email" value="<?= e($v('email')) ?>" maxlength="190"></label>
    <label>Telefon<input name="phone" value="<?= e($v('phone')) ?>" maxlength="60"></label>
  </div>
  <div class="row">
    <label>Betreff<input name="subject" value="<?= e($v('subject')) ?>" maxlength="255"></label>
    <label>Produkt
      <select name="product">
        <option value="">– keines –</option>
        <?php foreach ($products as $p): ?>
          <option value="<?= e($p['code']) ?>"<?= $v('product') === $p['code'] ? ' selected' : '' ?>><?= e($p['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </div>
  <label>Nachricht / Gesprächsnotiz<textarea name="message" rows="8" required><?= e($v('message')) ?></textarea></label>
  <div class="actions"><button class="primary">Speichern</button><a href="<?= e(url('/anfragen')) ?>">Abbrechen</a></div>
</form>
