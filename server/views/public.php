<?php
/**
 * Kundenseite für /s/<slug> und /u/<slug>.
 * @var string      $kind  's' oder 'u'
 * @var string      $view  share, request, locked oder gone
 * @var string      $state
 * @var ?array      $link
 * @var ?array      $info
 * @var string      $csrf
 */
$fmtDay = fn(?string $iso) => $iso === null ? null
    : (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y');
$title = match ($view) {
    'share', 'request' => $info['title'],
    'locked'           => 'Passwort erforderlich',
    default            => 'Link nicht verfügbar',
};
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?= e($title) ?> · maxlamm</title>
<link rel="icon" href="/assets/logo.png" type="image/png">
<link rel="stylesheet" href="<?= e(asset_url('style.css')) ?>">
</head>
<body class="pub">
<header class="top">
  <a class="brand" href="https://maxlamm.de">
    <img class="brand__mark" src="/assets/logo.png" alt="" width="28" height="28">
    <span class="brand__name">maxlamm</span>
    <span class="brand__app">Transfer</span>
  </a>
</header>

<?php if ($view === 'gone'): ?>
<main class="pub__main pub__main--narrow">
  <p class="section-label">Transfer</p>
  <h1 class="pub__title"><?= e(match ($state) {
      'expired' => 'Link abgelaufen',
      'revoked' => 'Link beendet',
      default   => 'Link nicht verfügbar',
  }) ?></h1>
  <p class="muted"><?= e(match ($state) {
      'expired' => 'Dieser Link ist nicht mehr gültig.',
      'revoked' => 'Dieser Link wurde beendet.',
      default   => 'Diesen Link gibt es nicht, oder der Inhalt ist nicht mehr da.',
  }) ?> Bei Fragen gern direkt an <a href="https://maxlamm.de">maxlamm.de</a>.</p>
</main>

<?php elseif ($view === 'locked'): ?>
<main class="pub__main pub__main--narrow">
  <form id="unlock" class="login__card">
    <p class="section-label"><?= $kind === 's' ? 'Download' : 'Upload' ?></p>
    <h1 class="pub__title">Passwort erforderlich</h1>
    <label for="password">Passwort</label>
    <input type="password" id="password" autocomplete="current-password" autofocus required>
    <button class="btn" type="submit">Öffnen</button>
    <p class="msg" id="unlock-msg" role="alert"></p>
  </form>
</main>

<?php elseif ($view === 'share'): ?>
<main class="pub__main" id="share">
  <div class="pub__head">
    <p class="section-label">Download</p>
    <h1 class="pub__title"><?= e($info['title']) ?></h1>
    <?php if ($info['note'] !== ''): ?><p class="pub__note"><?= nl2br(e($info['note'])) ?></p><?php endif; ?>
    <p class="pub__meta">
      <?= e($info['files'] === 1 ? '1 Datei' : $info['files'] . ' Dateien') ?> · <?= e(fmt_size($info['size'])) ?>
      <?php if ($info['expires']): ?> · verfügbar bis <?= e($fmtDay($info['expires'])) ?><?php endif; ?>
    </p>
  </div>
  <div class="pub__bar">
    <nav class="crumbs crumbs--small" id="crumbs" aria-label="Pfad"></nav>
    <span class="pub__tools">
      <button class="btn" id="dl-all" hidden></button>
      <span class="layout" id="layout" role="group" aria-label="Ansicht" hidden>
        <button class="ibtn" type="button" data-layout="list" aria-label="Liste" data-tip="Liste"></button>
        <button class="ibtn" type="button" data-layout="grid" aria-label="Kacheln" data-tip="Kacheln"></button>
      </span>
    </span>
  </div>
  <div class="list" id="list" aria-label="Dateien"></div>
  <p class="hint" id="hint"></p>
</main>
<div class="viewer" id="viewer" hidden role="dialog" aria-label="Vorschau"></div>
<div class="toast" id="toast" role="status" hidden></div>

<?php else: ?>
<main class="pub__main" id="request">
  <div class="pub__head">
    <p class="section-label">Upload</p>
    <h1 class="pub__title"><?= e($info['title']) ?></h1>
    <?php if ($info['note'] !== ''): ?><p class="pub__note"><?= nl2br(e($info['note'])) ?></p><?php endif; ?>
    <?php
    $meta = [];
    if ($info['left'] !== null) {
        $meta[] = '<span id="left" data-left="' . (int)$info['left'] . '">noch ' . e(fmt_size($info['left'])) . ' frei</span>';
    }
    if ($info['expires']) {
        $meta[] = 'möglich bis ' . e($fmtDay($info['expires']));
    }
    ?>
    <?php if ($meta): ?><p class="pub__meta"><?= implode(' · ', $meta) ?></p><?php endif; ?>
  </div>
  <div class="dropzone" id="dropzone">
    <p class="dropzone__text">Dateien oder Ordner hierher ziehen</p>
    <p class="dropzone__sub">Ganze Ordner behalten ihre Struktur.</p>
    <div class="dropzone__btns">
      <button class="btn" id="btn-pick-files">Dateien wählen</button>
      <button class="btn btn--ghost" id="btn-pick-dir">Ordner wählen</button>
    </div>
    <input type="file" id="pick-files" multiple hidden>
    <input type="file" id="pick-dir" webkitdirectory multiple hidden>
  </div>
  <section class="upl" id="upl" hidden aria-live="polite">
    <div class="queue__head">
      <div>
        <strong id="q-title">Uploads</strong>
        <span class="queue__stat" id="q-stat"></span>
      </div>
      <div class="queue__btns">
        <button class="linkbtn" id="q-pause">Pause</button>
      </div>
    </div>
    <progress class="queue__bar" id="q-bar" max="1" value="0"></progress>
    <ol class="queue__list" id="q-list"></ol>
  </section>
  <p class="hint">Bricht die Verbindung ab, einfach dieselben Dateien noch einmal hierher ziehen. Bereits Übertragenes wird übersprungen.</p>
</main>
<div class="drop" id="drop" hidden><p>Loslassen zum Hochladen</p></div>
<div class="toast" id="toast" role="status" hidden></div>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>

<?php if ($view !== 'gone'): ?>
<script type="application/json" id="boot"><?= json_encode(['csrf' => $csrf, 'base' => '/' . $kind . '/' . $link['slug'], 'title' => $info['title'] ?? ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<?php if ($view === 'request'): ?><script src="<?= e(asset_url('uploader.js')) ?>"></script><?php endif; ?>
<script src="<?= e(asset_url('public.js')) ?>"></script>
<?php endif; ?>
</body>
</html>
