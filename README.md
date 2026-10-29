# Transfer

File-Sharing für Footage und finale Videos unter <https://transfer.maxlamm.de>.
Dateien liegen in Bunny Storage, Downloads laufen signiert über die Pull Zone
`dl.maxlamm.de`. Seite und Datenbank liegen auf dem Uberspace.

Stand: **Schritt 2, Dateiverwaltung** unter `/admin`. Teilen und
Upload-Seite für Externe folgen als Schritt 3.

## Architektur

| Teil | Wo |
|---|---|
| App (PHP 8.3, SQLite) | Uberspace, `transfer.maxlamm.de` |
| Dateien | Bunny Storage Zone mit S3-Schnittstelle, Region Frankfurt |
| Downloads | Pull Zone `dl.maxlamm.de`, Token Authentication, Dateiname per Edge Rule |

**Ablage:** Jede Datei liegt bei Bunny unter einem festen Key
`f/<zufall>/<name>`. Ordner, Namen und Kopien stehen nur in SQLite.
Verschieben, Umbenennen und Kopieren kosten bei Bunny deshalb nichts, eine
Kopie zeigt auf dieselbe Datei. Erst wenn keine Datei mehr auf ein Objekt
zeigt, löscht der Server es bei Bunny.

**Papierkorb:** Gelöschtes bleibt 30 Tage (`TRASH_DAYS`), dann räumt der
Cronjob es endgültig weg, auch bei Bunny.

**Upload:** S3-Multipart. Der Server legt den Upload an und signiert die
einzelnen Stücke (16 MB, presigned URLs). Der Browser lädt direkt zu
`de-s3.storage.bunnycdn.com`. Das Storage-Passwort verlässt den Server nie,
und keine Datei läuft über den Uberspace. Vier Stücke laufen gleichzeitig,
quer über alle Dateien der Warteschlange.

Abbruch: Der offene Upload hängt am Fingerabdruck aus Zielordner, Pfad,
Größe und Änderungszeit. Wer dieselbe Datei (oder denselben Ordner) wieder in
denselben Zielordner zieht, macht weiter, auch nach einem Reload oder von
einem anderen Rechner. Der Server fragt per ListParts nach, was schon oben
ist, und schließt auch selbst ab.

**Stückgröße:** 16 MB bis 160 GB pro Datei, darüber verdoppelt, damit die
Grenze von 10.000 Stücken hält. Bei 40 Mbit/s dauert ein Stück etwa 13 s,
ein Abbruch kostet also höchstens die vier laufenden Stücke (64 MB).

**Download:** Der Server gibt eine signierte URL der Pull Zone aus (Token
Authentication V2, 10 Minuten gültig). Der Dateiname kommt als Parameter `dl`
mit und wird mitsigniert.

S3 bei Bunny ist laut Doku *Public Preview*: <https://bunny.net/docs/storage/s3>.
Grenzen: 10.000 Stücke pro Datei, Multipart-Sitzungen verfallen nach 10
Tagen, presigned URLs höchstens 7 Tage, 1 Gbit/s pro Zone, CORS fest auf `*`.

## Aufbau

```
server/
  index.php          Front-Controller
  core.php           Konfiguration, JSON, Session, Login, CSRF, Rate-Limit
  db.php             SQLite-Schema und Helfer
  s3.php             AWS Signature V4 von Hand, Multipart, Objekte
  cdn.php            Token-Signatur der Pull Zone, Dateinamen, Keys
  files.php          Ordner, Dateien, Kopieren, Verschieben, Papierkorb, Aufräumen bei Bunny
  uploads.php        Multipart-Uploads anlegen, signieren, abschließen
  admin.php          Admin-Endpunkte
  cron.php           nächtliches Aufräumen (nur CLI)
  views/admin.php
  assets/            admin.js, uploader.js, login.js, style.css, Schriften, Logo
  .htaccess
  config.sample.php
  tests/
    unit.php         Offline: SigV4 gegen AWS-Beispiele, CDN-Token gegen Bunny-Vektoren
    files_test.php   Dateilogik gegen eine frische SQLite-Datei
    fake_s3.php      Fake-Bunny für den Browser-Test, prüft jede Signatur nach
    e2e.sh, e2e.js   Playwright: Ordner-Upload, Pause/Reload/Fortsetzen, Drag & Drop, Papierkorb
deploy.sh
```

## Tests

```sh
php server/tests/unit.php
php server/tests/files_test.php
bash server/tests/e2e.sh      # braucht Playwright mit Chromium
```

## Einrichten

### Uberspace (einmalig)

```sh
uberspace web domain add transfer.maxlamm.de
mkdir -p /var/www/virtual/maxlamm/html/transfer
ln -s html/transfer /var/www/virtual/maxlamm/transfer.maxlamm.de
```

DNS: A- und AAAA-Einträge setzen, die `uberspace web domain add` ausgibt.

Danach einmal `./deploy.sh`, dann auf dem Server:

```sh
cd /var/www/virtual/maxlamm/html/transfer
cp config.sample.php config.php
chmod 600 config.php
```

In `config.php` eintragen:

- `ADMIN_PASSWORD_HASH`: `php -r 'echo password_hash("…", PASSWORD_DEFAULT), "\n";'`
- `SERVER_SECRET`: `openssl rand -hex 32`
- `DB_PATH`: `/home/maxlamm/transfer-data/transfer.sqlite`, **außerhalb** von `html/`
- `STORAGE_ZONE`: Name der Storage Zone
- `STORAGE_PASSWORD`: Storage → Zone → Access → Password (das normale, nicht Read-only)
- `CDN_TOKEN_KEY`: Pull Zone → Security → Token Authentication → Token Key

### Pull Zone `dl.maxlamm.de` (einmalig)

1. Origin ist die Storage Zone. Hostname `dl.maxlamm.de` mit SSL, „Force SSL“ an.
2. Token Authentication an.
3. Edge Rule für den Dateinamen:
   - Action: „Set Response Header“, Header `Content-Disposition`, Wert `attachment; filename="%{Query.dl}"`
   - Condition: „Query String“, „Match Any“, `*dl=*`

   Ohne die Rule öffnet der Browser Videos im Tab, statt sie zu speichern.
   S3-Metadaten (`Content-Disposition`) nutzt die Pull Zone laut Doku nicht.

### Cronjob (einmalig)

`crontab -e` auf dem Uberspace, eine Zeile:

```
17 4 * * * php /var/www/virtual/maxlamm/html/transfer/cron.php
```

Leert abgelaufenen Papierkorb, löscht verwaiste Dateien bei Bunny und
verwirft Uploads, die seit 9 Tagen offen sind (Bunny verwirft sie nach 10).

## Bedienung

- **Hochladen:** Dateien oder ganze Ordner in die Liste ziehen, oder die
  Knöpfe oben. Auf eine Ordnerzeile gezogen, landet es in diesem Ordner.
  Die Ordnerstruktur bleibt erhalten. `.DS_Store`, `._*` und andere
  Systemdateien werden übersprungen. Gleiche Namen bekommen eine Nummer.
- **Auswahl:** Klick, Cmd-Klick ergänzt, Shift-Klick wählt einen Bereich,
  Cmd-A alles, Esc hebt auf.
- **Verschieben:** Auswahl auf einen Ordner oder in die Pfadleiste ziehen.
  Mit gedrückter Wahltaste (⌥) wird kopiert. Oder über „Verschieben nach …“.
- **Löschen:** Backspace/Entf oder „In den Papierkorb“, danach „Rückgängig“.
- **Herunterladen:** Doppelklick auf eine Datei.
