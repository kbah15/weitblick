<?php
$snippet = '<form action="' . $formUrl . '" method="post">' . "\n"
    . '  <input type="hidden" name="form_key" value="' . $s['form_key'] . '">' . "\n"
    . '  <!-- optional: Produkt vorbelegen, z. B. SAFETYHUB -->' . "\n"
    . '  <input type="hidden" name="product" value="">' . "\n"
    . '  <input type="hidden" name="page" value="Kontaktseite">' . "\n"
    . '  <!-- Spam-Falle: unsichtbar lassen -->' . "\n"
    . '  <div style="position:absolute;left:-9999px" aria-hidden="true"><input name="website" tabindex="-1" autocomplete="off"></div>' . "\n"
    . '  <label>Name <input name="name" required></label>' . "\n"
    . '  <label>Unternehmen <input name="company"></label>' . "\n"
    . '  <label>E-Mail <input type="email" name="email" required></label>' . "\n"
    . '  <label>Telefon <input name="phone"></label>' . "\n"
    . '  <label>Betreff <input name="subject"></label>' . "\n"
    . '  <label>Nachricht <textarea name="message" required></textarea></label>' . "\n"
    . '  <button>Anfrage senden</button>' . "\n"
    . '</form>';
?>
<div class="head">
  <h1>Anfragen · Einstellungen</h1>
  <a class="button" href="<?= e(url('/anfragen')) ?>">Zu den Anfragen</a>
</div>

<form class="form" method="post" action="<?= e(url('/anfragen/einstellungen')) ?>">
  <?= csrf() ?>
  <section class="card">
    <h2>Benachrichtigung</h2>
    <label>Neue Anfragen melden an
      <input name="notify_email" value="<?= e($s['notify_email']) ?>" placeholder="<?= e(implode(', ', $notifyDefault)) ?>">
      <span class="hint">Mehrere Adressen mit Komma trennen. Leer = alle Administratoren<?= $notifyDefault ? ' (' . e(implode(', ', $notifyDefault)) . ')' : '' ?>.</span>
    </label>
    <label class="check"><input type="checkbox" name="confirm" value="1"<?= $s['confirm'] !== '0' ? ' checked' : '' ?>> Eingangsbestätigung an den Absender senden (Website und Postfach)</label>
    <p class="hint">Die Texte gestalten Sie im <a href="<?= e(url('/emails')) ?>">E-Mail-Designer</a> unter „Anfrage: …“.</p>
  </section>

  <section class="card">
    <h2>Postfach (E-Mail-Anfragen)</h2>
    <p class="muted small">Das Admincenter liest ungelesene Mails aus diesem Postfach (IMAP), legt daraus Anfragen an und markiert sie als gelesen. Gelöscht wird nichts. Antworten von Kunden mit der Anfragenummer im Betreff werden der Anfrage zugeordnet. Bei World4You meist: Server <code>imap.world4you.com</code>, Port 993, SSL/TLS, Benutzer = volle E-Mail-Adresse.</p>
    <label class="check"><input type="checkbox" name="imap_enabled" value="1"<?= $s['imap_enabled'] === '1' ? ' checked' : '' ?>> Postfach abrufen</label>
    <div class="row">
      <label>Mailserver (IMAP)<input name="imap_host" value="<?= e($s['imap_host']) ?>" placeholder="imap.world4you.com"></label>
      <label>Verschlüsselung
        <select name="imap_security">
          <?php foreach (['ssl' => 'SSL/TLS (Port 993)', 'starttls' => 'STARTTLS (Port 143)', 'none' => 'keine (nicht empfohlen)'] as $k => $label): ?>
            <option value="<?= e($k) ?>"<?= ($s['imap_security'] ?: 'ssl') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Port<input name="imap_port" value="<?= e($s['imap_port']) ?>" placeholder="993" inputmode="numeric"></label>
    </div>
    <div class="row">
      <label>Benutzer (E-Mail-Adresse)<input name="imap_user" value="<?= e($s['imap_user']) ?>" placeholder="anfrage@weitblick.at" autocomplete="off"></label>
      <label>Passwort<input type="password" name="imap_pass" value="" autocomplete="new-password" placeholder="<?= $s['imap_pass_set'] ? '•••••••• (gespeichert, leer lassen = unverändert)' : '' ?>">
        <span class="hint">Wird verschlüsselt gespeichert.</span></label>
      <label>Ordner<input name="imap_folder" value="<?= e($s['imap_folder'] ?: 'INBOX') ?>"></label>
    </div>
    <?php if ($lastFetch): ?>
      <p class="small muted">Letzter Abruf: <?= e(date_de($lastFetch['at'] ?? null, true)) ?> · <?= e((int) ($lastFetch['new'] ?? 0)) ?> neu, <?= e((int) ($lastFetch['appended'] ?? 0)) ?> zugeordnet<?= !empty($lastFetch['error']) ? ' · Fehler: ' . e($lastFetch['error']) : '' ?></p>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Website-Formular</h2>
    <label>Danke-Seite nach dem Absenden
      <input name="thanks_url" value="<?= e($s['thanks_url']) ?>" placeholder="https://www.weitblick.at/danke">
      <span class="hint">Leer = einfache Bestätigungsseite des Admincenters.</span>
    </label>
    <label>Erlaubte Websites für JavaScript-Versand
      <textarea name="allowed_origins" rows="2" placeholder="https://www.weitblick.at"><?= e($s['allowed_origins']) ?></textarea>
      <span class="hint">Nur nötig, wenn das Formular per JavaScript (fetch) sendet. Ein normales HTML-Formular braucht das nicht.</span>
    </label>
  </section>

  <div class="actions"><button class="primary">Einstellungen speichern</button></div>
</form>

<section class="card spaced">
  <h2>Verbindung prüfen</h2>
  <form method="post" action="<?= e(url('/anfragen/einstellungen/test')) ?>"><?= csrf() ?><button>Postfach-Verbindung testen</button></form>
</section>

<section class="card">
  <h2>Formular für die Website</h2>
  <p class="muted small">Diesen HTML-Code in die Kontaktseite einfügen und nach Belieben gestalten. Die Feldnamen müssen bleiben. Pflicht sind E-Mail und Nachricht.</p>
  <pre class="snippet"><?= e($snippet) ?></pre>
  <form method="post" action="<?= e(url('/anfragen/einstellungen/neuer-schluessel')) ?>" data-confirm="Neuen Formular-Schlüssel erzeugen? Das Formular auf der Website funktioniert erst wieder, wenn der neue Schlüssel eingetragen ist.">
    <?= csrf() ?><input type="hidden" name="which" value="form"><button class="link">Neuen Formular-Schlüssel erzeugen</button>
  </form>
</section>

<section class="card">
  <h2>Cronjob (optional)</h2>
  <p class="muted small">Ohne Cronjob ruft das Admincenter Postfach und Kalender ab, sobald jemand Cockpit, Anfragen oder Kalender öffnet. Damit Anfragen auch sonst sofort gemeldet werden, im World4You-Kundenbereich einen Cronjob anlegen, der alle 5 bis 15 Minuten diese Adresse aufruft. Er gleicht auch die abonnierten Kalender ab.</p>
  <pre class="snippet"><?= e($cronUrl) ?></pre>
  <form method="post" action="<?= e(url('/anfragen/einstellungen/neuer-schluessel')) ?>" data-confirm="Neue Cronjob-Adresse erzeugen? Die alte funktioniert danach nicht mehr.">
    <?= csrf() ?><input type="hidden" name="which" value="cron"><button class="link">Neue Cronjob-Adresse erzeugen</button>
  </form>
</section>
