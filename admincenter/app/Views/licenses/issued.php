<h1>Lizenzschlüssel</h1>
<div class="flash warn">Die Schlüssel werden nur jetzt angezeigt und nirgends im Klartext gespeichert. Bitte jetzt versenden oder sicher notieren.</div>
<section class="card">
  <p><?= e($pkg['product_name']) ?> · <?= e($pkg['customer_name']) ?> · Paket #<?= e($pkg['id']) ?> · <?= e($pkg['edition']) ?> · gültig bis <?= e($pkg['valid_until'] ? date_de($pkg['valid_until']) : 'unbefristet') ?></p>
  <table>
    <tr><th>E-Mail</th><th>Lizenzschlüssel</th><th>E-Mail-Versand</th></tr>
    <?php foreach ($keys as $email => $key): ?>
    <tr>
      <td><?= e($email) ?></td>
      <td><code class="key"><?= e($key) ?></code></td>
      <td>
        <?php if ($send): ?>
          <?= ($sent[$email] ?? false) ? '<span class="badge active">versendet</span>' : '<span class="badge suspended">Versand fehlgeschlagen</span>' ?>
        <?php else: ?>
          <span class="muted">nicht versendet</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</section>
<p><a class="button primary" href="<?= e(url('/lizenzen/' . $pkg['id'])) ?>">Zum Lizenzpaket</a></p>
