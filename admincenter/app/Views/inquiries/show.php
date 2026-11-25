<?php
use Admincenter\Core\Auth;
use Admincenter\Inquiries\InquiryService as S;
$staff = Auth::can('staff');
?>
<div class="head">
  <h1><?= e($i['number']) ?> · <?= e($i['subject']) ?></h1>
  <a class="button" href="<?= e(url('/anfragen')) ?>">Zur Liste</a>
</div>

<div class="split">
<div>
  <section class="card">
    <dl class="facts">
      <dt>Status</dt><dd><span class="badge <?= e($i['status']) ?>"><?= e(S::STATUS[$i['status']] ?? $i['status']) ?></span></dd>
      <dt>Eingang</dt><dd><?= e(date_de($i['received_at'], true)) ?> · <?= e(S::SOURCES[$i['source']] ?? $i['source']) ?><?= $i['page'] ? ' · ' . e($i['page']) : '' ?></dd>
      <dt>Von</dt><dd><?= e($i['name'] ?: '–') ?><?= $i['company'] ? ', ' . e($i['company']) : '' ?></dd>
      <?php if ($i['email']): ?><dt>E-Mail</dt><dd><a href="mailto:<?= e($i['email']) ?>"><?= e($i['email']) ?></a></dd><?php endif; ?>
      <?php if ($i['phone']): ?><dt>Telefon</dt><dd><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', (string) $i['phone'])) ?>"><?= e($i['phone']) ?></a></dd><?php endif; ?>
      <?php if ($i['product_name']): ?><dt>Produkt</dt><dd><?= e($i['product_name']) ?></dd><?php endif; ?>
      <dt>Kunde</dt><dd><?= $i['customer_id'] ? '<a href="' . e(url('/kunden/' . $i['customer_id'])) . '">' . e($i['customer_name']) . '</a>' : '<span class="muted">nicht verknüpft</span>' ?></dd>
      <dt>Zuständig</dt><dd><?= e($i['assigned_name'] ?? '–') ?></dd>
      <?php if ($i['answered_at']): ?><dt>Beantwortet</dt><dd><?= e(date_de($i['answered_at'], true)) ?></dd><?php endif; ?>
    </dl>
  </section>

  <section class="card">
    <h2>Nachricht</h2>
    <div class="pre message"><?= e($i['message']) ?></div>
  </section>

  <section class="card">
    <h2>Verlauf</h2>
    <?php if (!$events): ?><p class="muted">Noch keine Einträge.</p><?php endif; ?>
    <?php foreach ($events as $ev): ?>
      <div class="event <?= e($ev['type']) ?>">
        <div class="muted small"><?= e(date_de($ev['created_at'], true)) ?> · <?= e(S::EVENTS[$ev['type']] ?? $ev['type']) ?><?= $ev['user_name'] ? ' · ' . e($ev['user_name']) : ($ev['type'] === 'mail_in' ? ' · ' . e($i['email']) : '') ?></div>
        <div class="pre"><?= e($ev['body']) ?></div>
      </div>
    <?php endforeach; ?>
  </section>

  <?php if ($staff): ?>
  <section class="card">
    <h2>Antworten</h2>
    <?php if (!$i['email']): ?>
      <p class="muted">Keine E-Mail-Adresse hinterlegt.</p>
    <?php else: ?>
    <form class="form" method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/antworten')) ?>" data-confirm="Antwort jetzt an <?= e($i['email']) ?> senden?">
      <?= csrf() ?>
      <label>Antwort an <?= e($i['email']) ?>
        <?php if (!empty($draft)): ?>
        <textarea name="reply" rows="12" required id="reply"><?= e($draft) ?></textarea>
        <span class="hint">Entwurf von JARVIS – bitte prüfen und anpassen. Gesendet wird erst mit „Antwort senden“.</span>
        <?php else: ?>
        <textarea name="reply" rows="8" required>Guten Tag<?= $i['name'] ? ' ' . e($i['name']) : '' ?>,

</textarea>
        <?php endif; ?>
        <span class="hint">Grußformel, Fußzeile und Anfragenummer im Betreff kommen aus der Vorlage „Anfrage: Antwort“ im E-Mail-Designer.</span>
      </label>
      <button class="primary">Antwort senden</button>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>

<div>
  <?php if ($staff): ?>
  <section class="card form">
    <h2>Bearbeiten</h2>
    <form method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/status')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Status
        <select name="status">
          <?php foreach (S::STATUS as $k => $label): ?><option value="<?= e($k) ?>"<?= $i['status'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button>Ändern</button>
    </form>
    <form method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/zuweisen')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Zuständig
        <select name="user_id">
          <option value="">– niemand –</option>
          <?php foreach ($users as $u): ?><option value="<?= e($u['id']) ?>"<?= (int) $i['assigned_to'] === (int) $u['id'] ? ' selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button>Zuweisen</button>
    </form>
    <form method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/kunde')) ?>" class="inline-row">
      <?= csrf() ?>
      <label>Kunde
        <select name="customer_id">
          <option value="">– keiner –</option>
          <?php foreach ($customers as $c): ?><option value="<?= e($c['id']) ?>"<?= (int) $i['customer_id'] === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <button>Verknüpfen</button>
    </form>
    <?php if (!$i['customer_id']): ?>
      <?php if ($emailMatch): ?><p class="small">Kunde mit dieser E-Mail: <?= e(implode(', ', array_column($emailMatch, 'name'))) ?></p><?php endif; ?>
      <form method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/kunde-neu')) ?>"><?= csrf() ?><button>Neuen Kunden aus Anfrage anlegen</button></form>
    <?php endif; ?>
  </section>

  <section class="card form">
    <h2>Notiz</h2>
    <form method="post" action="<?= e(url('/anfragen/' . $i['id'] . '/notiz')) ?>">
      <?= csrf() ?>
      <label>Nur intern sichtbar<textarea name="note" rows="4" required></textarea></label>
      <button>Notiz speichern</button>
    </form>
  </section>
  <?php endif; ?>

  <section class="card">
    <h2>Angebote</h2>
    <?php if (!$quotes): ?><p class="muted small">Noch kein Angebot.</p><?php endif; ?>
    <?php foreach ($quotes as $qq): ?>
      <p class="small"><a href="<?= e(url('/angebote/' . $qq['id'])) ?>"><?= e($qq['number']) ?></a> · <?= e($qq['title']) ?> · <?= e(Admincenter\Sales\SalesService::money($qq['gross_total'])) ?> <span class="badge q-<?= e($qq['status']) ?>"><?= e(Admincenter\Sales\SalesService::QUOTE_STATUS[$qq['status']]) ?></span></p>
    <?php endforeach; ?>
    <?php if ($staff): ?><a class="button" href="<?= e(url('/angebote/neu?anfrage=' . $i['id'])) ?>">+ Angebot erstellen</a><?php endif; ?>
  </section>

  <section class="card">
    <h2>Termine</h2>
    <?php if (!$appointments): ?><p class="muted small">Noch kein Termin.</p><?php endif; ?>
    <?php foreach ($appointments as $a): ?>
      <p class="small"><a href="<?= e(url('/kalender/' . $a['id'])) ?>"><?= e(date_de($a['starts_at'], !(int) $a['all_day'])) ?> · <?= e($a['title']) ?></a></p>
    <?php endforeach; ?>
    <?php if ($staff): ?><a class="button" href="<?= e(url('/kalender/neu?anfrage=' . $i['id'])) ?>">+ Termin anlegen</a><?php endif; ?>
  </section>

  <?php if ($earlier): ?>
  <section class="card">
    <h2>Frühere Anfragen</h2>
    <table class="compact">
      <?php foreach ($earlier as $o): ?>
        <tr><td class="nowrap"><?= e(date_de($o['received_at'])) ?></td><td><a href="<?= e(url('/anfragen/' . $o['id'])) ?>"><?= e($o['number']) ?></a> <?= e($o['subject']) ?></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
  <?php endif; ?>
</div>
</div>
