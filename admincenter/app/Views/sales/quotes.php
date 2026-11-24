<?php
use Admincenter\Core\Auth;
use Admincenter\Sales\SalesService as S;
$tabs = ['offen' => 'Offen', 'draft' => 'Entwürfe', 'sent' => 'Gesendet', 'accepted' => 'Angenommen', 'declined' => 'Abgelehnt', 'alle' => 'Alle'];
?>
<div class="head">
  <h1>Angebote</h1>
  <div class="actions">
    <?php if (Auth::can('admin')): ?><a class="button" href="<?= e(url('/angebote/einstellungen')) ?>">Firmendaten</a><?php endif; ?>
    <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/angebote/neu')) ?>">+ Neues Angebot</a><?php endif; ?>
  </div>
</div>
<p class="muted small"><?= e($openSum['n']) ?> gesendete Angebote warten auf Antwort · zusammen <?= e(S::money($openSum['net'])) ?> netto</p>
<nav class="tabs">
  <?php foreach ($tabs as $k => $label): ?><a href="<?= e(url('/angebote?status=' . $k)) ?>"<?= $status === $k ? ' class="active"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
</nav>
<form class="filter" method="get" action="<?= e(url('/angebote')) ?>">
  <?= route_field('/angebote') ?><input type="hidden" name="status" value="<?= e($status) ?>">
  <input name="q" value="<?= e($q) ?>" placeholder="Suche nach Nummer, Titel, Kunde"><button>Suchen</button>
</form>
<?php if (!$rows): ?><p class="muted">Keine Angebote in dieser Ansicht.</p><?php else: ?>
<table>
  <tr><th>Nummer</th><th>Datum</th><th>Kunde / Titel</th><th class="num">Netto</th><th class="num">Brutto</th><th>Status</th></tr>
  <?php foreach ($rows as $r): $exp = S::expired($r); ?>
  <tr>
    <td class="nowrap"><a href="<?= e(url('/angebote/' . $r['id'])) ?>"><?= e($r['number']) ?></a></td>
    <td class="nowrap"><?= e(date_de($r['quote_date'])) ?></td>
    <td><?= e($r['customer_name'] ?: strtok((string) $r['recipient'], "\n")) ?><br><span class="muted small"><?= e($r['title']) ?></span></td>
    <td class="num nowrap"><?= e(S::money($r['net_total'])) ?></td>
    <td class="num nowrap"><?= e(S::money($r['gross_total'])) ?></td>
    <td>
      <span class="badge q-<?= e($exp ? 'expired' : $r['status']) ?>"><?= e($exp ? 'Abgelaufen' : S::QUOTE_STATUS[$r['status']]) ?></span>
      <?php if ($r['order_id']): ?><br><a class="small" href="<?= e(url('/auftraege/' . $r['order_id'])) ?>"><?= e($r['order_number']) ?></a><?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
