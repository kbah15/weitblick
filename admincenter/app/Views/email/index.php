<h1>E-Mail-Designer</h1>
<p class="muted">Hier legst du fest, wie alle E-Mails des Admincenters aussehen und was drinsteht. Die Gestaltung gilt für alle Vorlagen.</p>

<div class="split">
<form class="card form" method="post" action="<?= e(url('/emails/design')) ?>" enctype="multipart/form-data">
  <h2>Gestaltung</h2>
  <?= csrf() ?>
  <label>Firmenname (Platzhalter {{firma}})<input name="mail_brand_name" value="<?= e($d['mail.brand_name']) ?>" required></label>
  <div class="row">
    <label>Absendername<input name="mail_from_name" value="<?= e($d['mail.from_name']) ?>"></label>
    <label>Absenderadresse<input type="email" name="mail_from_email" value="<?= e($d['mail.from_email']) ?>"><span class="hint">muss zu deiner Domain gehören, sonst landet die Mail im Spam</span></label>
  </div>
  <label>Antworten an<input type="email" name="mail_reply_to" value="<?= e($d['mail.reply_to']) ?>" placeholder="leer = Absenderadresse"></label>
  <div class="row">
    <label>Hauptfarbe<input type="color" name="mail_color_primary" value="<?= e($d['mail.color_primary']) ?>"></label>
    <label>Hintergrund<input type="color" name="mail_color_background" value="<?= e($d['mail.color_background']) ?>"></label>
  </div>
  <label>Logo (PNG, JPG, GIF oder WebP, max. 1 MB)<input type="file" name="logo" accept="image/png,image/jpeg,image/gif,image/webp">
    <span class="hint">Ohne Logo steht der Firmenname in der Kopfzeile.</span></label>
  <?php if ($d['mail.logo_url'] !== ''): ?>
    <p><img class="logo-preview" src="<?= e($d['mail.logo_url']) ?>" alt="Logo"></p>
    <label class="check"><input type="checkbox" name="logo_remove" value="1"> Logo entfernen</label>
  <?php endif; ?>
  <label>Fußzeile<textarea name="mail_footer" rows="4" placeholder="Firma, Adresse, Telefon, Website"><?= e($d['mail.footer']) ?></textarea></label>
  <div class="actions"><button class="primary">Gestaltung speichern</button></div>
</form>

<section class="card">
  <h2>Vorschau</h2>
  <iframe class="mail-preview" src="<?= e(url('/emails/vorschau?k=license_key')) ?>" title="Vorschau"></iframe>
</section>
</div>

<section class="card">
  <h2>Vorlagen</h2>
  <table>
    <tr><th>Anlass</th><th>Wann</th><th>Stand</th><th></th></tr>
    <?php foreach ($templates as $key => $t): ?>
    <tr>
      <td><strong><?= e($t['name']) ?></strong></td>
      <td><?= e($t['description']) ?></td>
      <td><?= $t['custom'] ? 'angepasst' : '<span class="muted">Standardtext</span>' ?></td>
      <td><a class="button" href="<?= e(url('/emails/vorlage?k=' . $key)) ?>">Bearbeiten</a></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p class="muted small">Weitere Anlässe (Anfrage-Bestätigung, Angebot, Auftragsbestätigung …) kommen mit den nächsten Modulen dazu.</p>
</section>
