<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · WEITBLICK Admincenter</title>
<link rel="stylesheet" href="<?= e(asset('/assets/app.css')) ?>?v=<?= e(AC_VERSION) ?>">
<script src="<?= e(asset('/assets/app.js')) ?>?v=<?= e(AC_VERSION) ?>" defer></script>
</head>
<body>
<header class="top">
  <a class="brand" href="<?= e(url('/')) ?>">WEITBLICK <span>Admincenter</span></a>
  <?php if ($user): ?>
  <nav class="main">
    <?php foreach ($menu as $item):
        $active = $item['path'] === '/' ? $current === '/' : str_starts_with($current, $item['path']); ?>
      <a href="<?= e(url($item['path'])) ?>"<?= $active ? ' class="active"' : '' ?>><?= e($item['label']) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="me">
    <a href="<?= e(url('/konto')) ?>"><?= e($user['name']) ?></a>
    <form method="post" action="<?= e(url('/abmelden')) ?>"><?= csrf() ?><button class="link">Abmelden</button></form>
  </div>
  <?php endif; ?>
</header>
<main>
  <?php foreach ($flash as $f): ?>
    <div class="flash <?= e($f['type']) ?>"><?= e($f['message']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
<footer>WEITBLICK Admincenter <?= e(AC_VERSION) ?></footer>
</body>
</html>
