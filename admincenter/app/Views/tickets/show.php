<?php
use Admincenter\Core\Auth;
use Admincenter\Tickets\TicketService as T;
$staff = Auth::can('staff');
$mine = (int) $t['assigned_to'] === (int) Auth::id();
?>
<div class="head">
  <h1><?= e($t['number']) ?> · <?= e($t['title']) ?></h1>
  <a class="button" href="<?= e(url('/tickets')) ?>">Zur Liste</a>
</div>

<div class="split">
<div>
  <section class="card">
    <dl class="facts">
      <dt>Status</dt><dd><span class="badge t-<?= e($t['status']) ?>"><?= e(T::STATUS[$t['status']] ?? $t['status']) ?></span></dd>
      <dt>Priorität</dt><dd><span class="badge p-<?= e($t['priority']) ?>"><?= e(T::PRIORITY[$t['priority']] ?? $t['priority']) ?></span> · <?= e(T::TYPES[$t['type']] ?? $t['type']) ?><?= $t['category'] ? ' · ' . e($t['category']) : '' ?></dd>
      <dt>System</dt><dd><?php if ($t['system_name']): ?><span class="dot" data-dot="<?= e($t['system_color']) ?>"></span><?= e($t['system_name']) ?><?= $t['external_ref'] ? ' <span class="muted small">· Referenz ' . e($t['external_ref']) . '</span>' : '' ?><?php else: ?>Manuell erfasst<?php endif; ?></dd>
      <dt>Eingang</dt><dd><?= e(date_de($t['created_at'], true)) ?></dd>
      <dt>Gemeldet von</dt><dd><?= e($t['reporter_name'] ?: '–') ?><?php if ($t['reporter_email']): ?> · <a href="mailto:<?= e($t['reporter_email']) ?>"><?= e($t['reporter_email']) ?></a><?php endif; ?></dd>
      <dt>Kunde</dt><dd><?= $t['customer_id'] ? '<a href="' . e(url('/kunden/' . $t['customer_id'])) . '">' . e($t['customer_name']) . '</a>' : '<span class="muted">nicht verknüpft</span>' ?></dd>
      <?php if ($t['product_name']): ?><dt>Produkt</dt><dd><?= e($t['product_name']) ?></dd><?php endif; ?>
      <dt>Zuständig</dt><dd><?= e($t['assigned_name'] ?? '–') ?></dd>
      <?php if ($t['first_response_at']): ?><dt>Erste Antwort</dt><dd><?= e(date_de($t['first_response_at'], true)) ?></dd><?php endif; ?>
      <?php if ($t['resolved_at']): ?><dt>Gelöst</dt><dd><?= e(date_de($t['resolved_at'], true)) ?></dd><?php endif; ?>
    </dl>
  </section>

  <section class="card">
    <h2>Beschreibung</h2>
    <div class="pre message"><?= e($t['description']) ?></div>
    <?php if ($context): ?>
      <h3>Angaben vom System</h3>
      <table class="compact">
        <?php foreach ($context as $k => $val): ?><tr><th><?= e($k) ?></th><td class="pre"><?= e($val) ?></td></tr><?php endforeach; ?>
      </table>
    <?php endif; ?>
  </section>

  <section class="card tk-events">
    <h2>Verlauf</h2>
    <?php if (!$events): ?><p class="muted">Noch keine Einträge.</p><?php endif; ?>
    <?php foreach ($events as $ev):
        $who = $ev['user_name'] ?: ($ev['type'] === 'comment' ? trim(($ev['author'] ?? '') . ($ev['system_name'] ? ' über ' . $ev['system_name'] : '')) : ''); ?>
      <div class="event <?= e($ev['type']) ?>">
        <div class="muted small"><?= e(date_de($ev['created_at'], true)) ?> · <?= e(T::EVENTS[$ev['type']] ?? $ev['type']) ?><?= $who !== '' ? ' · ' . e($who) : '' ?><?= $ev['type'] === 'note' ? ' · nur intern' : '' ?></div>
        <div class="pre"><?= e($ev['body']) ?></div>
      </div>
    <?php endforeach; ?>
  </section>

  <?php if ($staff): ?>
  <section class="card">
    <h2>Antworten</h2>
    <form class="form" method="post" action="<?= e(url('/tickets/' . $t['id'] . '/antworten')) ?>">
      <?= csrf() ?>
      <label>Antwort an <?= e($t['reporter_name'] ?: ($t['reporter_email'] ?: 'den Melder')) ?>
        <textarea name="reply" rows="7" required><?= $t['reporter_name'] ? 'Guten Tag ' . e($t['reporter_name']) . ",\n\n" : '' ?></textarea>
        <span class="hint"><?= $t['system_name'] ? e($t['system_name']) . ' sieht die Antwort über die Schnittstelle.' : '' ?> Interne Notizen bleiben unsichtbar.</span>
      </label>
      <?php if ($t['reporter_email']): ?>
        <label class="check"><input type="checkbox" name="mail" value="1" checked> Auch per E-Mail an <?= e($t['reporter_email']) ?> senden (Vorlage „Ticket: Antwort“)</label>
      <?php endif; ?>
      <label>Danach
        <select name="then_status">
          <option value="">Wartet auf Rückmeldung</option>
          <option value="resolved">Gelöst</option>
          <option value="open">In Bearbeitung lassen</option>
        </select>
      </label>
      <button class="primary">Antwort speichern<?= $t['reporter_email'] ? ' und senden' : '' ?></button>
    </form>
  </section>
  <?php endif; ?>
</div>

<div>
  <?php if ($staff): ?>
  <section class="card form">
    <h2>Bearbeiten</h2>
    <?php if (!$mine): ?>
      <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/uebernehmen')) ?>"><?= csrf() ?><button class="primary">Übernehmen</button></form>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/status')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Status
        <select name="status"><?php foreach (T::STATUS as $k => $label): ?><option value="<?= e($k) ?>"<?= $t['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
      </label>
      <button>Ändern</button>
    </form>
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/prioritaet')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Priorität
        <select name="priority"><?php foreach (T::PRIORITY as $k => $label): ?><option value="<?= e($k) ?>"<?= $t['priority'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
      </label>
      <button>Ändern</button>
    </form>
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/zuweisen')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Zuständig
        <select name="user_id">
          <option value="">– niemand –</option>
          <?php foreach ($users as $u): ?><option value="<?= e($u['id']) ?>"<?= (int) $t['assigned_to'] === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button>Zuweisen</button>
    </form>
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/kunde')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Kunde
        <select name="customer_id">
          <option value="">– keiner –</option>
          <?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= (int) $t['customer_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button>Verknüpfen</button>
    </form>
  </section>

  <section class="card form">
    <h2>Interne Notiz</h2>
    <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/notiz')) ?>">
      <?= csrf() ?>
      <label>Nur im Admincenter sichtbar<textarea name="note" rows="4" required></textarea></label>
      <button>Notiz speichern</button>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($earlier): ?>
  <section class="card">
    <h2>Weitere Tickets dieses Melders</h2>
    <table class="compact">
      <?php foreach ($earlier as $o): ?>
        <tr><td class="nowrap"><?= e(date_de($o['created_at'])) ?></td><td><a href="<?= e(url('/tickets/' . $o['id'])) ?>"><?= e($o['number']) ?></a> <?= e($o['title']) ?> <span class="badge t-<?= e($o['status']) ?>"><?= e(T::STATUS[$o['status']] ?? $o['status']) ?></span></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
  <?php endif; ?>
</div>
</div>
<script src="<?= e(asset('/assets/tickets.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
