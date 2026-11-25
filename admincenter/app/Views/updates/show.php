<?php
use Admincenter\Core\Auth;
use Admincenter\Updates\UpdateService as U;
$admin = Auth::can('admin');
$st = $r['status'];
$total = count($installs);
$onIt = count(array_filter($installs, static fn ($i) => $i['version'] !== null && U::compare((string) $i['version'], (string) $r['version']) >= 0));
?>
<div class="head">
  <h1><?= e($r['product_name']) ?> <?= e($r['version']) ?> <span class="badge rel-<?= e($effective) ?>"><?= e(U::STATUS[$effective] ?? $effective) ?></span></h1>
  <a class="button" href="<?= e(url('/updates')) ?>">Alle Updates</a>
</div>

<div class="tiles">
  <div class="tile"><strong><?= e($onIt) ?> / <?= e($total) ?></strong>Installationen auf <?= e($r['version']) ?> oder neuer</div>
  <div class="tile"><strong><?= e($counts['notified'] + $counts['downloaded']) ?></strong>angeboten, noch nicht installiert</div>
  <div class="tile"><strong><?= e($counts['installed']) ?></strong>installiert gemeldet</div>
  <div class="tile<?= $counts['failed'] ? ' hot' : '' ?>"><strong><?= e($counts['failed']) ?></strong>fehlgeschlagen</div>
</div>

<section class="card">
  <h2><?= e($r['title']) ?></h2>
  <dl class="facts">
    <dt>Art</dt><dd><?= e(U::KINDS[$r['kind']] ?? $r['kind']) ?></dd>
    <dt>Dringlichkeit</dt><dd><?= $r['priority'] === 'normal' ? 'Normal' : '<span class="badge pr-' . e($r['priority']) . '">' . e(U::PRIORITIES[$r['priority']]) . '</span>' ?></dd>
    <dt>Datei</dt><dd><?= $r['file_name'] ? e(number_format((int) $r['file_size'] / 1024, 0, ',', '.')) . ' KB · SHA-256 <code class="small">' . e($r['file_sha256']) . '</code>' : '<span class="err">fehlt</span>' ?></dd>
    <dt>Mindestversion</dt><dd><?= e($r['min_version'] ?? 'keine') ?></dd>
    <dt>Verteilung</dt><dd><?= e($r['rollout_percent']) ?> % der Installationen<?= U::isTestVersion((string) $r['version']) ? ' · nur Edition TEST/INTERN' : '' ?></dd>
    <dt>Automatisch</dt><dd><?= $r['auto_install'] ? 'erlaubt' : 'nein, Installation per Klick im Produkt' ?></dd>
    <dt>Verfügbar ab</dt><dd><?= e($r['available_at'] ? date_de($r['available_at'], true) : ($r['released_at'] ? date_de($r['released_at'], true) : 'mit der Freigabe')) ?></dd>
    <dt>Verlauf</dt><dd class="small">angelegt <?= e(date_de($r['created_at'], true)) ?><?= $r['announced_at'] ? ' · angekündigt ' . e(date_de($r['announced_at'], true)) : '' ?><?= $r['released_at'] ? ' · freigegeben ' . e(date_de($r['released_at'], true)) : '' ?><?= $r['withdrawn_at'] ? ' · zurückgezogen ' . e(date_de($r['withdrawn_at'], true)) : '' ?><?= $r['mail_sent_at'] ? ' · E-Mail an ' . e($r['mail_count']) . ' Lizenznehmer ' . e(date_de($r['mail_sent_at'], true)) : '' ?></dd>
  </dl>
  <?php if ($r['notes']): ?><h3>Was ist neu?</h3><div class="notes"><?= nl2br(e($r['notes'])) ?></div><?php endif; ?>
</section>

<?php if ($admin): ?>
<section class="card">
  <h2>Ausspielen</h2>
  <ol class="steps small">
    <li><strong>Ankündigen:</strong> Installationen zeigen „Update <?= e($r['version']) ?> kommt<?= $r['available_at'] ? ' am ' . e(date_de($r['available_at'], true)) : '' ?>“. Herunterladen geht noch nicht.</li>
    <li><strong>Freigeben:</strong> Installationen bekommen das Update angeboten, laden es (signiert und mit Prüfsumme) und installieren es per Klick oder automatisch. Mit „Verfügbar ab“ passiert das zu diesem Zeitpunkt von selbst.</li>
    <li><strong>Zurückziehen:</strong> wird nicht mehr angeboten, z. B. bei einem Fehler. Bereits installierte Versionen bleiben.</li>
  </ol>
  <div class="actions wrap">
    <?php if (in_array($st, ['draft', 'withdrawn'], true)): ?>
      <form method="post" action="<?= e(url('/updates/' . $r['id'] . '/status')) ?>" data-confirm="Update <?= e($r['version']) ?> an alle Installationen ankündigen?"><?= csrf() ?><input type="hidden" name="action" value="announce"><button>Ankündigen</button></form>
    <?php endif; ?>
    <?php if ($effective !== 'released'): ?>
      <form method="post" action="<?= e(url('/updates/' . $r['id'] . '/status')) ?>" data-confirm="Update <?= e($r['version']) ?> jetzt an <?= e($r['rollout_percent']) ?> % der Installationen ausliefern?"><?= csrf() ?><input type="hidden" name="action" value="release"><button class="primary">Jetzt freigeben</button></form>
    <?php endif; ?>
    <?php if (in_array($st, ['announced', 'released'], true)): ?>
      <form method="post" action="<?= e(url('/updates/' . $r['id'] . '/mail')) ?>" data-confirm="Ankündigung per E-Mail an <?= e($recipients) ?> Lizenznehmer senden?"><?= csrf() ?><button>Ankündigung per E-Mail senden (<?= e($recipients) ?>)</button></form>
      <form method="post" action="<?= e(url('/updates/' . $r['id'] . '/status')) ?>" data-confirm="Update zurückziehen? Es wird dann nicht mehr angeboten."><?= csrf() ?><input type="hidden" name="action" value="withdraw"><button class="danger">Zurückziehen</button></form>
    <?php endif; ?>
    <a href="<?= e(url('/updates/' . $r['id'] . '/bearbeiten')) ?>">Bearbeiten</a>
    <?php if ($st === 'draft'): ?>
      <form method="post" action="<?= e(url('/updates/' . $r['id'] . '/loeschen')) ?>" data-confirm="Entwurf und Datei löschen?"><?= csrf() ?><button class="link">Entwurf löschen</button></form>
    <?php endif; ?>
  </div>
  <p class="hint">Vorlage der E-Mail: E-Mail-Designer → „Update: Ankündigung an Lizenznehmer“.</p>
</section>
<?php endif; ?>

<section class="card">
  <h2>Installationen (<?= e($total) ?>)</h2>
  <?php if (!$installs): ?>
    <p class="muted">Für <?= e($r['product_name']) ?> hat sich noch keine Installation gemeldet.</p>
  <?php else: ?>
  <table class="compact-rows">
    <tr><th>Kunde</th><th>Installation</th><th>Version</th><th>Zu <?= e($r['version']) ?></th><th>Zuletzt gemeldet</th></tr>
    <?php foreach ($installs as $i):
        $done = $i['version'] !== null && U::compare((string) $i['version'], (string) $r['version']) >= 0;
        $is = $done ? 'installed' : ($i['install_status'] ?? ''); ?>
    <tr>
      <td><a href="<?= e(url('/kunden/' . $i['customer_id'])) ?>"><?= e($i['customer_name']) ?></a><span class="muted small"><br><?= e($i['email']) ?></span></td>
      <td><?= e($i['label'] ?: $i['installation_id']) ?><?= $i['edition'] !== 'STANDARD' ? ' <span class="muted small">' . e($i['edition']) . '</span>' : '' ?></td>
      <td><?= $i['version'] !== null ? e($i['version']) : '<span class="muted">unbekannt</span>' ?></td>
      <td><?php if ($is !== ''): ?><span class="badge inst-<?= e($is) ?>"><?= e(U::INSTALL_STATUS[$is] ?? $is) ?></span><?php else: ?><span class="muted small">noch nicht abgefragt</span><?php endif; ?>
        <?php if ($i['install_status'] === 'failed' && !$done && $i['install_message']): ?><div class="small err"><?= e($i['install_message']) ?></div><?php endif; ?></td>
      <td class="small"><?= e(date_de($i['version_seen_at'] ?? $i['last_seen_at'], true)) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</section>
