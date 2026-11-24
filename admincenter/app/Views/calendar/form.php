<?php $v = static fn (string $k): string => (string) ($ev[$k] ?? ''); ?>
<h1><?= $id ? 'Termin bearbeiten' : 'Neuer Termin' ?></h1>
<?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" action="<?= e(url($id ? '/kalender/' . $id . '/bearbeiten' : '/kalender/neu')) ?>">
  <?= csrf() ?>
  <label>Titel<input name="title" value="<?= e($v('title')) ?>" maxlength="255" required autofocus></label>
  <label class="check"><input type="checkbox" name="all_day" value="1" id="all_day"<?= $v('all_day') === '1' ? ' checked' : '' ?>> Ganztägig</label>
  <div class="row">
    <label>Datum<input type="date" name="date" value="<?= e($v('date')) ?>" required></label>
    <label class="time-only">Von<input type="time" name="start" value="<?= e($v('start')) ?>"></label>
    <label class="time-only">Bis<input type="time" name="end" value="<?= e($v('end')) ?>"></label>
    <label class="day-only">Bis (Datum)<input type="date" name="end_date" value="<?= e($v('end_date')) ?>"><span class="hint">leer = nur ein Tag</span></label>
  </div>
  <label>Ort<input name="location" value="<?= e($v('location')) ?>" maxlength="255" placeholder="z. B. beim Kunden, Teams, Telefon"></label>
  <div class="row">
    <label>Kunde
      <select name="customer_id">
        <option value="">– keiner –</option>
        <?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= (int) $v('customer_id') === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Anfrage
      <select name="inquiry_id">
        <option value="">– keine –</option>
        <?php foreach ($inquiries as $q): ?><option value="<?= e($q['id']) ?>"<?= (int) $v('inquiry_id') === (int) $q['id'] ? ' selected' : '' ?>><?= e($q['number'] . ' · ' . $q['subject']) ?></option><?php endforeach; ?>
      </select>
    </label>
  </div>
  <label>Notiz<textarea name="description" rows="4"><?= e($v('description')) ?></textarea></label>
  <div class="actions"><button class="primary">Speichern</button><a href="<?= e(url($id ? '/kalender/' . $id : '/kalender')) ?>">Abbrechen</a></div>
</form>
<script src="<?= e(asset('/assets/calendar.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
