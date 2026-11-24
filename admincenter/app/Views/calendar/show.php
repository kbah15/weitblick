<?php
use Admincenter\Core\Auth;
$tz = new DateTimeZone(date_default_timezone_get());
$s = (new DateTimeImmutable($ev['starts_at'], new DateTimeZone('UTC')))->setTimezone($tz);
$en = (new DateTimeImmutable($ev['ends_at'], new DateTimeZone('UTC')))->setTimezone($tz);
if ((int) $ev['all_day']) {
    $last = $en->modify('-1 day');
    $when = $s->format('d.m.Y') . ($last > $s ? ' – ' . $last->format('d.m.Y') : '') . ' · ganztägig';
} else {
    $when = $s->format('d.m.Y H:i') . ' – ' . ($en->format('Y-m-d') === $s->format('Y-m-d') ? $en->format('H:i') : $en->format('d.m.Y H:i'));
}
$own = $ev['feed_id'] === null;
?>
<div class="head">
  <h1><?= e($ev['title']) ?></h1>
  <a class="button" href="<?= e(url('/kalender?datum=' . $s->format('Y-m-d'))) ?>">Zum Kalender</a>
</div>
<section class="card">
  <dl class="facts">
    <dt>Wann</dt><dd><?= e($when) ?></dd>
    <?php if ($ev['location']): ?><dt>Ort</dt><dd><?= e($ev['location']) ?></dd><?php endif; ?>
    <dt>Kalender</dt><dd><?= $own ? 'Admincenter' : e($ev['feed_name']) . ' <span class="muted small">(nur lesen – Änderungen bitte dort)</span>' ?></dd>
    <?php if ($ev['customer_id']): ?><dt>Kunde</dt><dd><a href="<?= e(url('/kunden/' . $ev['customer_id'])) ?>"><?= e($ev['customer_name']) ?></a></dd><?php endif; ?>
    <?php if ($ev['inquiry_id']): ?><dt>Anfrage</dt><dd><a href="<?= e(url('/anfragen/' . $ev['inquiry_id'])) ?>"><?= e($ev['inquiry_number'] . ' · ' . $ev['inquiry_subject']) ?></a></dd><?php endif; ?>
  </dl>
  <?php if ($ev['description']): ?><div class="pre spaced-top"><?= e($ev['description']) ?></div><?php endif; ?>
</section>
<?php if ($own && Auth::can('staff')): ?>
<div class="actions">
  <a class="button primary" href="<?= e(url('/kalender/' . $ev['id'] . '/bearbeiten')) ?>">Bearbeiten</a>
  <form method="post" action="<?= e(url('/kalender/' . $ev['id'] . '/loeschen')) ?>" data-confirm="Termin löschen?"><?= csrf() ?><button class="danger">Löschen</button></form>
</div>
<?php endif; ?>
