<?php
use Admincenter\Core\Auth;
use Admincenter\Modules\Calendar\CalendarModule as CM;
$q = static fn (string $date, ?string $v = null): string => url('/kalender?ansicht=' . ($v ?? $view) . '&datum=' . $date);
$chip = static function (array $e): string {
    $style = $e['feed_id'] ? ' feed' : ' own';
    $color = $e['feed_color'] ? ' data-color="' . e($e['feed_color']) . '"' : '';
    $time = $e['time'] !== '' && !$e['continued'] ? '<span class="t">' . e($e['time']) . '</span> ' : '';
    $meta = $e['inquiry_number'] ? ' · ' . e($e['inquiry_number']) : ($e['customer_name'] ? ' · ' . e($e['customer_name']) : '');
    return '<a class="ev' . $style . ((int) $e['all_day'] ? ' allday' : '') . '"' . $color . ' href="' . e(url('/kalender/' . $e['id'])) . '" title="'
        . e(($e['time'] !== '' ? $e['time'] . '–' . $e['time_end'] . ' ' : '') . $e['title'] . ($e['location'] ? ' · ' . $e['location'] : '') . ($e['feed_name'] ? ' (' . $e['feed_name'] . ')' : '')) . '">'
        . $time . e($e['title']) . '<span class="m">' . $meta . '</span></a>';
};
?>
<div class="head">
  <h1>Kalender</h1>
  <div class="actions">
    <?php if (Auth::can('admin')): ?><a class="button" href="<?= e(url('/kalender/einstellungen')) ?>">Outlook &amp; Google verbinden</a><?php endif; ?>
    <?php if (Auth::can('staff')): ?><a class="button primary" href="<?= e(url('/kalender/neu?datum=' . $day->format('Y-m-d'))) ?>">+ Termin</a><?php endif; ?>
  </div>
</div>

<?php foreach ($syncErrors as $err): ?><div class="flash warn">Kalender-Abgleich: <?= e($err) ?></div><?php endforeach; ?>

<div class="cal-nav">
  <a class="button" href="<?= e($q($prev)) ?>" aria-label="zurück">‹</a>
  <a class="button" href="<?= e($q($today)) ?>">Heute</a>
  <a class="button" href="<?= e($q($next)) ?>" aria-label="weiter">›</a>
  <strong><?= e($label) ?></strong>
  <span class="cal-switch">
    <a href="<?= e($q($day->format('Y-m-d'), 'woche')) ?>"<?= $view === 'woche' ? ' class="active"' : '' ?>>Woche</a>
    <a href="<?= e($q($day->format('Y-m-d'), 'monat')) ?>"<?= $view === 'monat' ? ' class="active"' : '' ?>>Monat</a>
  </span>
</div>

<?php if ($feeds): ?>
<p class="cal-legend small">
  <span class="ev own">Admincenter</span>
  <?php foreach ($feeds as $f): if (!(int) $f['active']) continue; ?>
    <span class="ev feed" data-color="<?= e($f['color']) ?>"><?= e($f['name']) ?></span>
  <?php endforeach; ?>
</p>
<?php endif; ?>

<?php if ($view === 'woche'): ?>
<div class="cal-week">
  <?php $i = 0; foreach ($days as $date => $events): $d = new DateTimeImmutable($date); ?>
  <div class="cal-day<?= $date === $today ? ' today' : '' ?><?= $i >= 5 ? ' weekend' : '' ?>">
    <div class="cal-dayhead">
      <span><?= e(CM::WEEKDAYS[$i]) ?> <?= e($d->format('d.m.')) ?></span>
      <?php if (Auth::can('staff')): ?><a class="add" href="<?= e(url('/kalender/neu?datum=' . $date)) ?>" title="Termin anlegen">+</a><?php endif; ?>
    </div>
    <?php if (!$events): ?><span class="muted small">–</span><?php endif; ?>
    <?php foreach ($events as $e): ?><?= $chip($e) ?><?php endforeach; ?>
  </div>
  <?php $i++; endforeach; ?>
</div>
<?php else: ?>
<div class="cal-month">
  <?php foreach (CM::WEEKDAYS as $wd): ?><div class="cal-wd"><?= e($wd) ?></div><?php endforeach; ?>
  <?php foreach ($days as $date => $events): $d = new DateTimeImmutable($date); $other = (int) $d->format('n') !== $month; ?>
  <div class="cal-cell<?= $other ? ' other' : '' ?><?= $date === $today ? ' today' : '' ?>">
    <a class="num" href="<?= e($q($date, 'woche')) ?>"><?= e($d->format('j')) ?></a>
    <?php foreach (array_slice($events, 0, 4) as $e): ?><?= $chip($e) ?><?php endforeach; ?>
    <?php if (count($events) > 4): ?><a class="more small" href="<?= e($q($date, 'woche')) ?>">+<?= count($events) - 4 ?> weitere</a><?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<script src="<?= e(asset('/assets/calendar.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
