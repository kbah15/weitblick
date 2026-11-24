<?php
use Admincenter\Core\Auth;
use Admincenter\Sales\SalesService as S;
$q = $quote;
$staff = Auth::can('staff');
$exp = S::expired($q);
$open = in_array($q['status'], ['draft', 'sent'], true);
?>
<div class="head">
  <h1><?= e($q['number']) ?> · <?= e($q['title']) ?></h1>
  <div class="actions">
    <a class="button" href="<?= e(url('/angebote/' . $q['id'] . '/pdf')) ?>" target="_blank" rel="noopener">PDF ansehen</a>
    <?php if ($staff && $open): ?><a class="button" href="<?= e(url('/angebote/' . $q['id'] . '/bearbeiten')) ?>">Bearbeiten</a><?php endif; ?>
    <?php if ($staff): ?><form method="post" action="<?= e(url('/angebote/' . $q['id'] . '/kopieren')) ?>"><?= csrf() ?><button>Kopieren</button></form><?php endif; ?>
  </div>
</div>

<div class="split">
<div>
  <section class="card">
    <dl class="facts">
      <dt>Status</dt><dd><span class="badge q-<?= e($exp ? 'expired' : $q['status']) ?>"><?= e($exp ? 'Abgelaufen' : S::QUOTE_STATUS[$q['status']]) ?></span>
        <?php if ($q['sent_at']): ?><span class="muted small">gesendet <?= e(date_de($q['sent_at'], true)) ?> an <?= e($q['email']) ?></span><?php endif; ?></dd>
      <?php if ($q['decided_at']): ?><dt>Entschieden</dt><dd><?= e(date_de($q['decided_at'], true)) ?><?= $q['decided_note'] ? ' · ' . e($q['decided_note']) : '' ?></dd><?php endif; ?>
      <dt>Empfänger</dt><dd class="pre"><?= e($q['recipient']) ?></dd>
      <?php if ($q['customer_id']): ?><dt>Kunde</dt><dd><a href="<?= e(url('/kunden/' . $q['customer_id'])) ?>"><?= e($q['customer_name']) ?></a></dd><?php endif; ?>
      <?php if ($q['inquiry_id']): ?><dt>Anfrage</dt><dd><a href="<?= e(url('/anfragen/' . $q['inquiry_id'])) ?>"><?= e($q['inquiry_number']) ?></a></dd><?php endif; ?>
      <dt>Datum</dt><dd><?= e(date_de($q['quote_date'])) ?> · gültig bis <?= e($q['valid_until'] ? date_de($q['valid_until']) : '–') ?></dd>
      <?php if ($q['order_id']): ?><dt>Auftrag</dt><dd><a href="<?= e(url('/auftraege/' . $q['order_id'])) ?>"><?= e($q['order_number']) ?></a></dd><?php endif; ?>
    </dl>
  </section>

  <section class="card">
    <table class="items">
      <tr><th>Pos.</th><th>Beschreibung</th><th class="num">Menge</th><th class="num">Einzelpreis</th><th class="num">Gesamt</th></tr>
      <?php foreach ($items as $it): ?>
      <tr>
        <td><?= e($it['position']) ?></td>
        <td class="pre"><?= e($it['description']) ?><?php if ((float) $it['discount_pct'] > 0): ?><br><span class="muted small">− <?= e(S::qty($it['discount_pct'])) ?> % Rabatt</span><?php endif; ?></td>
        <td class="num nowrap"><?= e(S::qty($it['quantity'])) ?> <?= e($it['unit']) ?></td>
        <td class="num nowrap"><?= e(S::money($it['unit_price'])) ?></td>
        <td class="num nowrap"><?= e(S::money($it['line_net'])) ?></td>
      </tr>
      <?php endforeach; ?>
      <tr class="sum"><td></td><td>Summe netto</td><td></td><td></td><td class="num nowrap"><?= e(S::money($q['net_total'])) ?></td></tr>
      <?php if ((int) $q['small_business']): ?>
        <tr><td></td><td class="muted small">Kleinunternehmer, keine Umsatzsteuer</td><td></td><td></td><td class="num">€ 0,00</td></tr>
      <?php else: foreach ($taxes as $rate => $t): ?>
        <tr><td></td><td>USt. <?= e(S::qty($rate)) ?> %</td><td></td><td></td><td class="num nowrap"><?= e(S::money($t['tax'])) ?></td></tr>
      <?php endforeach; endif; ?>
      <tr class="sum total"><td></td><td>Gesamtbetrag</td><td></td><td></td><td class="num nowrap"><?= e(S::money($q['gross_total'])) ?></td></tr>
    </table>
  </section>
</div>

<div>
  <?php if ($staff && $open): ?>
  <section class="card form">
    <h2><?= $q['status'] === 'sent' ? 'Erneut senden' : 'An den Kunden senden' ?></h2>
    <form method="post" action="<?= e(url('/angebote/' . $q['id'] . '/senden')) ?>" data-confirm="Angebot jetzt per E-Mail senden?">
      <?= csrf() ?>
      <label>E-Mail-Adresse<input type="email" name="email" value="<?= e($q['email']) ?>" required></label>
      <p class="hint">Geht mit PDF-Anhang und einem Link zum Online-Annehmen. Text: Vorlage „Angebot: Versand an den Kunden“ im E-Mail-Designer.</p>
      <button class="primary">Angebot senden</button>
    </form>
  </section>
  <section class="card form">
    <h2>Antwort des Kunden eintragen</h2>
    <form method="post" action="<?= e(url('/angebote/' . $q['id'] . '/annehmen')) ?>" class="spaced-bottom">
      <?= csrf() ?>
      <label>Bemerkung<input name="note" placeholder="z. B. telefonisch zugesagt"></label>
      <button class="primary">Angenommen → Auftrag anlegen</button>
    </form>
    <form method="post" action="<?= e(url('/angebote/' . $q['id'] . '/ablehnen')) ?>" data-confirm="Angebot als abgelehnt markieren?">
      <?= csrf() ?>
      <label>Grund<input name="note" placeholder="z. B. zu teuer, später"></label>
      <button class="danger">Abgelehnt</button>
    </form>
  </section>
  <?php endif; ?>
  <?php if ($q['status'] === 'sent'): ?>
  <section class="card">
    <h2>Online-Angebot</h2>
    <p class="small muted">So sieht der Kunde das Angebot. Er kann es dort annehmen oder ablehnen<?= $exp ? ' – das Angebot ist aber abgelaufen' : '' ?>.</p>
    <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener">Online-Ansicht öffnen</a>
  </section>
  <?php endif; ?>
</div>
</div>
