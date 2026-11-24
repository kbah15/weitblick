<h1><?= $id ? 'Kunde bearbeiten' : 'Neuer Kunde' ?></h1>
<?php if ($error !== ''): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" action="<?= e(url($id ? "/kunden/$id/bearbeiten" : '/kunden/neu')) ?>">
  <?= csrf() ?>
  <label>Name / Firma *<input name="name" value="<?= e($c['name']) ?>" required></label>
  <label>Ansprechpartner<input name="contact_person" value="<?= e($c['contact_person']) ?>"></label>
  <div class="row">
    <label>E-Mail<input type="email" name="email" value="<?= e($c['email']) ?>"></label>
    <label>Telefon<input name="phone" value="<?= e($c['phone']) ?>"></label>
  </div>
  <label>Adresse<textarea name="address" rows="3"><?= e($c['address']) ?></textarea></label>
  <label>Notizen<textarea name="notes" rows="3"><?= e($c['notes']) ?></textarea></label>
  <div class="actions">
    <button class="primary">Speichern</button>
    <a href="<?= e(url($id ? "/kunden/$id" : '/kunden')) ?>">Abbrechen</a>
  </div>
</form>
