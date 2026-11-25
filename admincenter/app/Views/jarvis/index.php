<?php
use Admincenter\Core\Auth;
use Admincenter\Jarvis\JarvisService as J;
$staff = Auth::can('staff');
?>
<div class="head">
  <h1>JARVIS</h1>
  <div class="actions">
    <?php if ($jarvisUrl): ?><a class="button" href="<?= e($jarvisUrl) ?>" target="_blank" rel="noopener">JARVIS öffnen</a><?php endif; ?>
    <?php if (Auth::can('admin')): ?><a class="button" href="<?= e(url('/jarvis/einstellungen')) ?>">Einstellungen</a><?php endif; ?>
  </div>
</div>

<section class="card briefing">
  <h2>Briefing · <?= e(date_de($briefing['date'])) ?></h2>
  <p class="lead"><?= e($briefing['summary']) ?></p>
  <div class="briefing-grid">
    <?php foreach ($briefing['sections'] as $s): if (!$s['items'] || $s['key'] === 'vorschlaege') { continue; } ?>
    <div>
      <h3><?= e($s['title']) ?></h3>
      <ul class="brief">
        <?php foreach ($s['items'] as $it): ?>
        <li class="<?= $it['level'] === 'warn' ? 'warn-item' : '' ?>"><a href="<?= e(url($it['path'])) ?>"><?= e($it['text']) ?></a><?php if ($it['detail'] !== ''): ?><br><span class="small muted"><?= e($it['detail']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="small muted">Alles hier kommt direkt aus den Daten des Admincenters. Nichts ist geschätzt oder erfunden.</p>
</section>

<section class="card" id="vorschlaege">
  <h2>Vorschläge von JARVIS<?= $open ? ' (' . count($open) . ')' : '' ?></h2>
  <?php if (!$open): ?>
    <p class="muted"><?= $connected ? 'Keine offenen Vorschläge.' : 'JARVIS ist noch nicht verbunden. Unter Einstellungen einen Schlüssel erzeugen und im JARVIS-Dienst eintragen.' ?></p>
  <?php endif; ?>
  <?php foreach ($open as $sg): ?>
  <article class="suggestion" id="vorschlag-<?= e($sg['id']) ?>">
    <div class="suggestion-head">
      <span class="badge new"><?= e(J::KINDS[$sg['kind']] ?? $sg['kind']) ?></span>
      <strong><?= e($sg['title']) ?></strong>
      <span class="small muted"><?= e(date_de($sg['created_at'], true)) ?></span>
    </div>
    <p class="small">
      <?php if ($sg['inquiry_id']): ?>Anfrage <a href="<?= e(url('/anfragen/' . $sg['inquiry_id'])) ?>"><?= e($sg['inquiry_number'] . ' · ' . $sg['inquiry_subject']) ?></a><?php endif; ?>
      <?php if ($sg['customer_id']): ?><?= $sg['inquiry_id'] ? ' · ' : '' ?>Kunde <a href="<?= e(url('/kunden/' . $sg['customer_id'])) ?>"><?= e($sg['customer_name']) ?></a><?php endif; ?>
    </p>
    <div class="pre suggestion-body"><?= e($sg['body']) ?></div>
    <?php if ($sg['sources']): ?>
    <p class="small muted">Quellen:
      <?php foreach ($sg['sources'] as $k => $src): ?><?= $k ? ' · ' : '' ?><?php if ($src['url'] !== ''): ?><a href="<?= e($src['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($src['title']) ?></a><?php else: ?><?= e($src['title']) ?><?php endif; ?><?php endforeach; ?>
    </p>
    <?php endif; ?>
    <?php if ($staff): ?>
    <div class="license-actions">
      <form method="post" action="<?= e(url('/jarvis/vorschlag/' . $sg['id'] . '/uebernehmen')) ?>"><?= csrf() ?><button class="primary"><?= $sg['kind'] === 'reply' ? 'In Antwort übernehmen' : 'Als Notiz übernehmen' ?></button></form>
      <form method="post" action="<?= e(url('/jarvis/vorschlag/' . $sg['id'] . '/verwerfen')) ?>"><?= csrf() ?><button>Verwerfen</button></form>
    </div>
    <?php if ($sg['kind'] === 'reply'): ?><p class="small muted">Wird nicht gesendet: der Text landet im Antwortfeld der Anfrage und geht erst mit „Antwort senden“ hinaus.</p><?php endif; ?>
    <?php endif; ?>
  </article>
  <?php endforeach; ?>
</section>

<section class="card">
  <h2>Suchen</h2>
  <form class="filter" method="get" action="<?= e(url('/jarvis')) ?>">
    <?= route_field('/jarvis') ?>
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Kunde, E-Mail, Anfrage-, Ticket-, Angebots- oder Auftragsnummer …" aria-label="Suchbegriff"><button>Suchen</button>
  </form>
  <?php if ($q !== ''): ?>
    <?php if (!$results): ?><p class="muted"><?= mb_strlen($q) < 2 ? 'Bitte mindestens 2 Zeichen eingeben.' : 'Nichts gefunden.' ?></p><?php else: ?>
    <table class="compact">
      <?php foreach ($results as $r): ?>
      <tr><td class="small muted nowrap"><?= e($r['label']) ?></td><td><a href="<?= e(url($r['path'])) ?>"><?= e($r['text']) ?></a><?php if ($r['detail'] !== ''): ?> <span class="small muted"><?= e($r['detail']) ?></span><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($decided): ?>
<section class="card">
  <h2>Zuletzt entschieden</h2>
  <table class="compact">
    <?php foreach ($decided as $sg): ?>
    <tr><td class="small nowrap"><?= e(date_de($sg['decided_at'], true)) ?></td><td><?= e($sg['title']) ?><br><span class="small muted"><?= e(J::STATUS[$sg['status']] ?? $sg['status']) ?><?= $sg['decided_name'] ? ' · ' . e($sg['decided_name']) : '' ?></span></td></tr>
    <?php endforeach; ?>
  </table>
</section>
<?php endif; ?>
