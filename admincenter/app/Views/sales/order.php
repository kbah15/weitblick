<?php
use Admincenter\Core\Auth;
use Admincenter\Sales\SalesService as S;
$v = static fn (string $k): string => (string) ($o[$k] ?? '');
$staff = Auth::can('staff');
$money = static fn ($n): string => $n === '' || $n === null ? '' : number_format((float) $n, 2, ',', '.');
?>
<div class="head">
  <h1><?= $id ? e($o['number']) . ' · ' . e($o['title']) : 'Neuer Auftrag' ?></h1>
  <a class="button" href="<?= e(url('/auftraege')) ?>">Zur Liste</a>
</div>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<?php if ($id): ?>
<section class="card">
  <dl class="facts">
    <?php if ($o['quote_id']): ?><dt>Angebot</dt><dd><a href="<?= e(url('/angebote/' . $o['quote_id'])) ?>"><?= e($o['quote_number']) ?></a> · <a href="<?= e(url('/angebote/' . $o['quote_id'] . '/pdf')) ?>" target="_blank" rel="noopener">PDF</a></dd><?php endif; ?>
    <?php if ($o['inquiry_id']): ?><dt>Anfrage</dt><dd><a href="<?= e(url('/anfragen/' . $o['inquiry_id'])) ?>"><?= e($o['inquiry_number']) ?></a></dd><?php endif; ?>
    <dt>Angelegt</dt><dd><?= e(date_de($o['created_at'], true)) ?></dd>
    <?php if ($o['done_at']): ?><dt>Erledigt</dt><dd><?= e(date_de($o['done_at'], true)) ?></dd><?php endif; ?>
  </dl>
</section>
<?php endif; ?>
<form class="card form" method="post" action="<?= e(url($id ? '/auftraege/' . $id : '/auftraege/neu')) ?>">
  <?= csrf() ?>
  <fieldset<?= $staff ? '' : ' disabled' ?> class="plain">
  <div class="row">
    <label>Titel<input name="title" value="<?= e($v('title')) ?>" required maxlength="255"></label>
    <label>Status
      <select name="status"><?php foreach (S::ORDER_STATUS as $k => $label): ?><option value="<?= e($k) ?>"<?= $v('status') === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    </label>
  </div>
  <div class="row">
    <label>Kunde
      <select name="customer_id"><option value="">– keiner –</option><?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= (int) $v('customer_id') === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select>
    </label>
    <label>Zuständig
      <select name="assigned_to"><option value="">– niemand –</option><?php foreach ($users as $u): ?><option value="<?= e($u['id']) ?>"<?= (int) $v('assigned_to') === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
    </label>
  </div>
  <div class="row">
    <label>Fällig am<input type="date" name="due_date" value="<?= e($v('due_date')) ?>"></label>
    <label>Betrag netto €<input name="net_total" value="<?= e($money($o['net_total'] ?? '')) ?>" inputmode="decimal"></label>
    <label>Betrag brutto €<input name="gross_total" value="<?= e($money($o['gross_total'] ?? '')) ?>" inputmode="decimal"><span class="hint">leer = netto plus Umsatzsteuer</span></label>
  </div>
  <label>Notizen<textarea name="notes" rows="5"><?= e($v('notes')) ?></textarea></label>
  <?php if ($staff): ?><div class="actions"><button class="primary">Speichern</button></div><?php endif; ?>
  </fieldset>
</form>
