<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Transfer · Machbarkeitstest</title>
<link rel="stylesheet" href="<?= e(asset_url('probe.css')) ?>">
</head>
<body>
<main>
  <h1>Machbarkeitstest</h1>
  <p class="sub">Upload in Stücken direkt zu Bunny Storage (S3), Download signiert über <?= e($cdnHost) ?>.</p>

<?php if (!$loggedIn): ?>
  <form id="login" class="card">
    <label>Passwort <input type="password" name="password" autocomplete="current-password" autofocus required></label>
    <button type="submit">Anmelden</button>
    <p class="msg" id="login-msg"></p>
  </form>
<?php else: ?>
  <section class="card">
    <h2>1 · Verbindung</h2>
    <p>Prüft Zugangsdaten und Signatur des Servers mit einer Liste unter <code>probe/</code>.</p>
    <button id="ping">Verbindung prüfen</button>
  </section>

  <section class="card">
    <h2>2 · Upload</h2>
    <p>Große Datei wählen (ideal 2 GB oder mehr). Während des Uploads einmal <b>Pause</b>, dann dieselbe Datei erneut wählen und <b>Start</b>: Es dürfen nur die fehlenden Stücke laufen.</p>
    <input type="file" id="file">
    <div class="row">
      <button id="start" disabled>Start</button>
      <button id="pause" disabled>Pause</button>
      <button id="abort" class="danger" disabled>Verwerfen</button>
      <label class="inline">parallel <select id="parallel"><option>2</option><option>3</option><option selected>4</option><option>6</option></select></label>
    </div>
    <progress id="bar" max="1" value="0"></progress>
    <p id="stat" class="stat"></p>
  </section>

  <section class="card">
    <h2>3 · Download</h2>
    <p>Erst nach erfolgreichem Upload aktiv. Der Link gilt 10 Minuten. Prüfen: Lädt der Browser die Datei herunter (statt sie im Tab zu öffnen), und stimmt der Dateiname?</p>
    <div class="row">
      <button id="download" disabled>Download-Link erzeugen</button>
      <button id="nosig" disabled>Gegenprobe ohne Token</button>
      <button id="delete" class="danger" disabled>Testdatei löschen</button>
    </div>
    <p id="dl" class="stat"></p>
  </section>

  <section class="card">
    <h2>Protokoll</h2>
    <p>Bitte am Ende komplett kopieren und in den Chat einfügen.</p>
    <button id="copy">Protokoll kopieren</button>
    <pre id="log"></pre>
  </section>
<?php endif; ?>
</main>
<script>window.PROBE = <?= json_encode(['csrf' => $csrf, 'cdnHost' => $cdnHost], JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="<?= e(asset_url('probe.js')) ?>"></script>
</body>
</html>
