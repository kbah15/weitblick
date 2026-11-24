<?php $v = static fn (string $k): string => (string) ($c[$k] ?? ''); $f = static fn (string $k): string => str_replace('.', '_', $k); ?>
<div class="head">
  <h1>Angebote · Firmendaten</h1>
  <a class="button" href="<?= e(url('/angebote')) ?>">Zu den Angeboten</a>
</div>
<p class="muted">Diese Angaben stehen im Briefkopf und in der Fußzeile jedes Angebots. Logo und Hauptfarbe kommen aus dem <a href="<?= e(url('/emails')) ?>">E-Mail-Designer</a>.</p>
<form class="form" method="post" action="<?= e(url('/angebote/einstellungen')) ?>">
  <?= csrf() ?>
  <section class="card">
    <h2>Firma</h2>
    <div class="row">
      <label>Firmenname<input name="<?= $f('company.name') ?>" value="<?= e($v('company.name')) ?>"></label>
      <label>Firmenbuch / Rechtsform<input name="<?= $f('company.register') ?>" value="<?= e($v('company.register')) ?>" placeholder="z. B. Einzelunternehmen, FN 123456a"></label>
    </div>
    <label>Adresse<textarea name="<?= $f('company.address') ?>" rows="3" placeholder="Straße&#10;PLZ Ort"><?= e($v('company.address')) ?></textarea></label>
    <div class="row">
      <label>Telefon<input name="<?= $f('company.phone') ?>" value="<?= e($v('company.phone')) ?>"></label>
      <label>E-Mail<input name="<?= $f('company.email') ?>" value="<?= e($v('company.email')) ?>"></label>
      <label>Website<input name="<?= $f('company.web') ?>" value="<?= e($v('company.web')) ?>"></label>
    </div>
    <div class="row">
      <label>UID-Nummer<input name="<?= $f('company.uid') ?>" value="<?= e($v('company.uid')) ?>" placeholder="ATU…"></label>
      <label>Bank<input name="<?= $f('company.bank') ?>" value="<?= e($v('company.bank')) ?>"></label>
      <label>IBAN<input name="<?= $f('company.iban') ?>" value="<?= e($v('company.iban')) ?>"></label>
      <label>BIC<input name="<?= $f('company.bic') ?>" value="<?= e($v('company.bic')) ?>"></label>
    </div>
  </section>
  <section class="card">
    <h2>Steuer und Bedingungen</h2>
    <div class="row">
      <label>Umsatzsteuer % (Standard)<input name="<?= $f('company.tax_rate') ?>" value="<?= e($v('company.tax_rate')) ?>" inputmode="decimal"></label>
      <label>Angebot gültig (Tage)<input name="<?= $f('company.validity_days') ?>" value="<?= e($v('company.validity_days')) ?>" inputmode="numeric"></label>
    </div>
    <label class="check"><input type="checkbox" name="<?= $f('company.small_business') ?>" value="1"<?= $v('company.small_business') === '1' ? ' checked' : '' ?>> Kleinunternehmer (keine Umsatzsteuer, Hinweis nach § 6 Abs. 1 Z 27 UStG)</label>
    <label>Zahlungsbedingungen<textarea name="<?= $f('company.payment_terms') ?>" rows="2"><?= e($v('company.payment_terms')) ?></textarea></label>
    <label>Standard-Einleitung<textarea name="<?= $f('quote.intro') ?>" rows="3"><?= e($v('quote.intro')) ?></textarea></label>
    <label>Standard-Schluss<textarea name="<?= $f('quote.closing') ?>" rows="3"><?= e($v('quote.closing')) ?></textarea></label>
  </section>
  <div class="actions"><button class="primary">Speichern</button></div>
</form>
