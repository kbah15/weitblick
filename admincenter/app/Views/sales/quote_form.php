<?php
use Admincenter\Sales\SalesService as S;
$v = static fn (string $k): string => (string) ($quote[$k] ?? '');
$rows = $items;
while (count($rows) < 3) {
    $rows[] = ['product_id' => '', 'description' => '', 'quantity' => '1', 'unit' => 'Stk.', 'unit_price' => '', 'discount_pct' => '', 'tax_rate' => $taxRate];
}
$fmt = static fn ($n): string => $n === '' || $n === null ? '' : (is_numeric($n) ? str_replace('.', ',', rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.')) : (string) $n);
?>
<h1><?= $id ? 'Angebot ' . e($v('number')) . ' bearbeiten' : 'Neues Angebot' ?></h1>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="form" method="post" action="<?= e(url($id ? '/angebote/' . $id . '/bearbeiten' : '/angebote/neu')) ?>" id="quote-form" data-small="<?= $small ? '1' : '0' ?>">
  <?= csrf() ?>
  <section class="card">
    <div class="row">
      <label>Titel<input name="title" value="<?= e($v('title')) ?>" required maxlength="255" placeholder="z. B. SafetyHub für 12 Mitarbeiter"></label>
      <label>Kunde
        <select name="customer_id">
          <option value="">– keiner –</option>
          <?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= (int) $v('customer_id') === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
    </div>
    <div class="row">
      <label>Empfänger (wie im Brief)<textarea name="recipient" rows="4" required placeholder="Firma&#10;z. H. Name&#10;Straße&#10;PLZ Ort"><?= e($v('recipient')) ?></textarea></label>
      <div>
        <label>E-Mail<input type="email" name="email" value="<?= e($v('email')) ?>"></label>
        <label>Anfrage
          <select name="inquiry_id">
            <option value="">– keine –</option>
            <?php foreach ($inquiries as $q): ?><option value="<?= e($q['id']) ?>"<?= (int) $v('inquiry_id') === (int) $q['id'] ? ' selected' : '' ?>><?= e($q['number'] . ' · ' . $q['subject']) ?></option><?php endforeach; ?>
          </select>
        </label>
      </div>
    </div>
    <div class="row">
      <label>Angebotsdatum<input type="date" name="quote_date" value="<?= e($v('quote_date')) ?>" required></label>
      <label>Gültig bis<input type="date" name="valid_until" value="<?= e($v('valid_until')) ?>"></label>
    </div>
    <label>Einleitung<textarea name="intro" rows="3"><?= e($v('intro')) ?></textarea></label>
  </section>

  <section class="card">
    <h2>Positionen</h2>
    <?php if ($small): ?><p class="hint">Kleinunternehmer: Es wird keine Umsatzsteuer berechnet.</p><?php endif; ?>
    <div class="items-edit" id="items">
      <div class="item-head"><span>Beschreibung</span><span>Menge</span><span>Einheit</span><span>Einzelpreis €</span><span>Rabatt %</span><span>USt. %</span><span class="num">Gesamt</span><span></span></div>
      <?php foreach ($rows as $n => $r): ?>
      <?php
      // Staffelpreise weiter anwenden, wenn die Position einem Listenpreis entspricht
      $opt = '';
      foreach ($products as $k => $o) {
          if ($o['tiers'] && (int) ($r['product_id'] ?? 0) === $o['product_id'] && trim((string) ($r['description'] ?? '')) === $o['name']) {
              $opt = (string) $k;
              break;
          }
      }
      ?>
      <div class="item-row"<?= $opt !== '' ? ' data-opt="' . e($opt) . '"' : '' ?>>
        <div>
          <select class="product-pick" aria-label="Produkt übernehmen"><option value="">Produkt …</option><?php foreach ($products as $k => $p): ?><option value="<?= e($k) ?>"><?= e($p['label']) ?></option><?php endforeach; ?></select>
          <input type="hidden" name="items[<?= $n ?>][product_id]" value="<?= e($r['product_id'] ?? '') ?>" class="pid">
          <textarea name="items[<?= $n ?>][description]" rows="2" placeholder="Beschreibung"><?= e($r['description'] ?? '') ?></textarea>
        </div>
        <input name="items[<?= $n ?>][quantity]" value="<?= e($fmt($r['quantity'] ?? '1')) ?>" inputmode="decimal" class="qty">
        <input name="items[<?= $n ?>][unit]" value="<?= e($r['unit'] ?? 'Stk.') ?>" list="units">
        <input name="items[<?= $n ?>][unit_price]" value="<?= e($fmt($r['unit_price'] ?? '')) ?>" inputmode="decimal" class="price" placeholder="0,00">
        <input name="items[<?= $n ?>][discount_pct]" value="<?= e($fmt($r['discount_pct'] ?? '')) ?>" inputmode="decimal" class="disc" placeholder="0">
        <input name="items[<?= $n ?>][tax_rate]" value="<?= e($fmt($small ? 0 : ($r['tax_rate'] ?? $taxRate))) ?>" inputmode="decimal" class="tax"<?= $small ? ' readonly' : '' ?>>
        <span class="num line">–</span>
        <button type="button" class="link remove" aria-label="Zeile entfernen">✕</button>
      </div>
      <?php endforeach; ?>
    </div>
    <script type="application/json" id="price-options"><?= json_encode(array_values($products), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
    <datalist id="units"><?php foreach (S::UNITS as $u): ?><option value="<?= e($u) ?>"><?php endforeach; ?></datalist>
    <button type="button" id="add-row">+ Zeile</button>
    <dl class="totals" id="totals"><dt>Summe netto</dt><dd id="t-net">–</dd><dt>Umsatzsteuer</dt><dd id="t-tax">–</dd><dt><strong>Gesamt</strong></dt><dd><strong id="t-gross">–</strong></dd></dl>
  </section>

  <section class="card">
    <label>Schluss<textarea name="closing" rows="3"><?= e($v('closing')) ?></textarea></label>
    <p class="hint">Zahlungsbedingungen, Bankdaten, UID und Logo kommen aus den Firmendaten und dem E-Mail-Designer.</p>
  </section>
  <div class="actions"><button class="primary">Speichern</button><a href="<?= e(url($id ? '/angebote/' . $id : '/angebote')) ?>">Abbrechen</a></div>
</form>
<script src="<?= e(asset('/assets/quotes.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
