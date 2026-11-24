<?php
use Admincenter\Core\Auth;
use Admincenter\Sales\PriceList;
use Admincenter\Sales\SalesService as S;
$admin = Auth::can('admin');
$fmt = static fn ($n): string => $n === '' || $n === null ? '' : (is_numeric($n) ? number_format((float) $n, 2, ',', '.') : (string) $n);
$editions = PriceList::editions();
$list = $rows;
if ($admin) {
    while (count($list) < count($rows) + 4) {
        $list[] = ['edition' => $editions[0] ?? 'STANDARD', 'billing' => 'year', 'min_seats' => '', 'unit_price' => ''];
    }
}
?>
<div class="head">
  <h1><?= e($p['name']) ?> · Preise</h1>
  <a class="button" href="<?= e(url('/produkte')) ?>">Zurück zu Produkte</a>
</div>
<p class="muted">Staffelpreise je Lizenz, netto. Im Angebot wird bei der gewählten Anzahl automatisch die höchste erreichte Staffel eingesetzt (z. B. 12 Lizenzen → Preis „ab 10“). Jede Edition braucht einen Preis ab 1 Lizenz.</p>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<?php if ($admin): ?>
<form class="card form" method="post" action="<?= e(url('/produkte/' . $p['id'] . '/preise')) ?>">
  <?= csrf() ?>
  <table class="prices">
    <tr><th>Edition</th><th>Abrechnung</th><th>Ab Lizenzen</th><th>Preis je Lizenz €</th></tr>
    <?php foreach ($list as $n => $r): ?>
    <tr>
      <td><select name="prices[<?= $n ?>][edition]" aria-label="Edition"><?php foreach ($editions as $ed): ?><option value="<?= e($ed) ?>"<?= ($r['edition'] ?? '') === $ed ? ' selected' : '' ?>><?= e(PriceList::editionLabel($ed)) ?></option><?php endforeach; ?></select></td>
      <td><select name="prices[<?= $n ?>][billing]" aria-label="Abrechnung"><?php foreach (PriceList::BILLING as $k => $label): ?><option value="<?= e($k) ?>"<?= ($r['billing'] ?? 'year') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></td>
      <td><input name="prices[<?= $n ?>][min_seats]" value="<?= e((string) ($r['min_seats'] ?? '')) ?>" inputmode="numeric" placeholder="1" aria-label="Ab Lizenzen"></td>
      <td><input name="prices[<?= $n ?>][unit_price]" value="<?= e($fmt($r['unit_price'] ?? '')) ?>" inputmode="decimal" placeholder="0,00" aria-label="Preis je Lizenz"></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p class="hint">Zeilen ohne Preis werden ignoriert, zum Löschen einer Staffel den Preis leeren. Nach dem Speichern kommen vier neue leere Zeilen dazu.</p>
  <label>Einmalige Einrichtungsgebühr € (optional)<input name="setup_fee" value="<?= e($fmt($fee)) ?>" inputmode="decimal" placeholder="z. B. 290,00"></label>
  <p class="hint">Wird im Angebot als eigene Position „Einrichtung“ vorgeschlagen, sobald das Produkt gewählt wird.</p>
  <div class="actions"><button class="primary">Preise speichern</button></div>
</form>
<?php else: ?>
<section class="card">
  <?php if (!$rows): ?><p class="muted">Noch keine Preise hinterlegt.</p><?php else: ?>
  <table>
    <tr><th>Edition</th><th>Abrechnung</th><th>Ab Lizenzen</th><th class="num">Preis je Lizenz</th></tr>
    <?php foreach ($rows as $r): ?>
    <tr><td><?= e(PriceList::editionLabel((string) $r['edition'])) ?></td><td><?= e(PriceList::BILLING[$r['billing']] ?? '') ?></td><td><?= e($r['min_seats']) ?></td><td class="num"><?= e(S::money($r['unit_price'])) ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <?php if ($fee !== ''): ?><p>Einrichtungsgebühr: <?= e(S::money($fee)) ?></p><?php endif; ?>
</section>
<?php endif; ?>
