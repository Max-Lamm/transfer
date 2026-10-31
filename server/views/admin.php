<?php
/** @var bool $loggedIn */
/** @var string $csrf */
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Transfer · maxlamm</title>
<link rel="icon" href="/assets/logo.png" type="image/png">
<link rel="stylesheet" href="<?= e(asset_url('base.css')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('style.css')) ?>">
</head>
<body>
<header class="top">
  <a class="brand" href="https://tools.maxlamm.de" aria-label="maxlamm Tools">
    <img class="brand__mark" src="/assets/logo.png" alt="" width="28" height="28">
    <span class="brand__name">maxlamm</span>
    <span class="brand__app">Transfer</span>
  </a>
<?php if ($loggedIn): ?>
  <nav class="top__nav">
    <a href="#/" data-nav="files">Dateien</a>
    <a href="#/links" data-nav="links">Links</a>
    <a href="#/papierkorb" data-nav="trash">Papierkorb</a>
    <button class="linkbtn" id="logout">Abmelden</button>
  </nav>
<?php endif; ?>
</header>

<?php if (!$loggedIn): ?>
<main class="login">
  <form id="login" class="login__card">
    <h1>Transfer</h1>
    <label for="password">Passwort</label>
    <input type="password" id="password" name="password" autocomplete="current-password" autofocus required>
<?php if (totp_enabled()): ?>
    <label for="code">Code aus der Authenticator-App</label>
    <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
<?php endif; ?>
    <button class="btn" type="submit">Anmelden</button>
    <p class="msg" id="login-msg" role="alert"></p>
  </form>
</main>
<script src="<?= e(asset_url('login.js')) ?>"></script>
<?php else: ?>
<main class="fm" id="fm">
  <div class="fm__head">
    <nav class="crumbs" id="crumbs" aria-label="Pfad"></nav>
    <div class="fm__actions" id="actions-files">
      <button class="btn btn--ghost" id="btn-request" hidden>Upload-Link</button>
      <button class="btn btn--ghost" id="btn-newfolder">Neuer Ordner</button>
      <button class="btn btn--ghost" id="btn-pick-dir">Ordner hochladen</button>
      <button class="btn" id="btn-pick-files">Dateien hochladen</button>
      <input type="file" id="pick-files" multiple hidden>
      <input type="file" id="pick-dir" webkitdirectory multiple hidden>
    </div>
    <div class="fm__actions" id="actions-trash" hidden>
      <button class="btn btn--ghost btn--danger" id="btn-empty-trash">Papierkorb leeren</button>
    </div>
  </div>

  <div class="notice" id="open-uploads" hidden></div>

  <div class="selbar is-empty" id="selbar">
    <span class="selbar__count" id="sel-count"></span>
    <span class="selbar__actions" id="sel-actions"></span>
    <button class="linkbtn" id="sel-clear">Auswahl aufheben</button>
    <span class="layout" id="layout" role="group" aria-label="Ansicht">
      <button class="ibtn" type="button" data-layout="list" aria-label="Liste" data-tip="Liste"></button>
      <button class="ibtn" type="button" data-layout="grid" aria-label="Kacheln" data-tip="Kacheln"></button>
    </span>
  </div>

  <div class="list" id="list" tabindex="0" aria-label="Dateien"></div>
  <p class="hint" id="hint"></p>
</main>

<aside class="queue" id="queue" hidden aria-live="polite">
  <div class="queue__head">
    <div>
      <strong id="q-title">Uploads</strong>
      <span class="queue__stat" id="q-stat"></span>
    </div>
    <div class="queue__btns">
      <button class="linkbtn" id="q-pause">Pause</button>
      <button class="linkbtn" id="q-clear">Fertige ausblenden</button>
      <button class="linkbtn" id="q-toggle" aria-label="Einklappen">–</button>
    </div>
  </div>
  <progress class="queue__bar" id="q-bar" max="1" value="0"></progress>
  <ol class="queue__list" id="q-list"></ol>
</aside>

<div class="drop" id="drop" hidden><p id="drop-text">Loslassen zum Hochladen</p></div>
<div class="toast" id="toast" role="status" hidden></div>
<dialog class="dlg" id="dlg"></dialog>

<script type="application/json" id="boot"><?= json_encode(['csrf' => $csrf], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<script src="<?= e(asset_url('uploader.js')) ?>"></script>
<script src="<?= e(asset_url('admin.js')) ?>"></script>
<?php endif; ?>
</body>
</html>
