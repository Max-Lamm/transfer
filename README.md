# Transfer

File-Sharing für Footage und finale Videos unter <https://transfer.maxlamm.de>.
Dateien liegen in Bunny Storage, Downloads laufen signiert über die Pull Zone
`dl.maxlamm.de`. Seite und Datenbank liegen auf dem Uberspace.

Dateiverwaltung unter `/admin`, Links zum Herunterladen (`/s/…`) und
Upload-Seiten für Externe (`/u/…`).

## Architektur

| Teil | Wo |
|---|---|
| App (PHP 8.3, SQLite) | Uberspace, `transfer.maxlamm.de` |
| Dateien | Bunny Storage Zone mit S3-Schnittstelle, Region Frankfurt |
| Downloads | Pull Zone `dl.maxlamm.de`, Token Authentication, Dateiname per Edge Rule |

**Ablage:** Jede Datei liegt bei Bunny unter einem festen Key
`f/<zufall>-<name>`, Vorschaubilder unter `p/<zufall>.jpg`. Ordner, Namen
und Kopien stehen nur in SQLite. Bei Bunny gibt es also nur die zwei Ordner
`f/` und `p/`, keine leeren Ordner nach dem Löschen. (Bis Ende Oktober 2026
hieß das Schema `f/<zufall>/<name>`. Leere Ordner von damals lassen sich im
Bunny-Dashboard einmal von Hand löschen.)
Verschieben, Umbenennen und Kopieren kosten bei Bunny deshalb nichts, eine
Kopie zeigt auf dieselbe Datei. Erst wenn keine Datei mehr auf ein Objekt
zeigt, löscht der Server es bei Bunny.

**Papierkorb:** Gelöschtes bleibt 14 Tage (`TRASH_DAYS`), dann räumt der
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

**Links:** Ein Link zum Herunterladen gibt eine oder mehrere Dateien und
Ordner frei. Ordner sind live: Was später dazukommt, sieht der Kunde auch,
was im Papierkorb liegt, nicht. Ist genau ein Ordner geteilt, sieht der
Kunde gleich dessen Inhalt. Eine Upload-Seite lädt in einen festen
Ordner, ihre Uploads laufen getrennt von denen der Verwaltung (`source`
`request:<id>`), und was schon im Ordner liegt, sieht der Externe nicht.
Beide Arten: 16 Zeichen langer Zufalls-Slug, optional Passwort, Ablaufdatum
(Ende des Tages, Berliner Zeit), beenden und wieder aktivieren. Das Passwort
gilt pro Browser-Sitzung. Ein neues Passwort meldet alle ab, die das alte
eingegeben hatten. Gezählt werden Aufrufe der Seite, Downloads bzw.
hochgeladene Dateien und Menge, jeweils mit letztem Zeitpunkt, ohne IP und
ohne Cookie. Ein Aufruf zählt erst nach dem Passwort, jedes Neuladen zählt
mit, Aufrufe des eingeloggten Admins zählen nicht. Eine Upload-Seite kann eine Höchstmenge
haben. Läuft der Link während eines Uploads ab, darf dieser noch fertig
werden.

**Vorschaubilder:** Der Browser erzeugt sie beim Hochladen selbst, aus dem
Bild oder einem Frame bei 20 % der Länge (höchstens 5 s) des Videos,
höchstens 640 px, als JPEG. Er schickt sie an den Server, der sie unter
`p/<zufall>.jpg` bei Bunny ablegt und an die Datei hängt; dazu Auflösung
und Videolänge. Was der Browser nicht dekodieren kann (RAW, BRAW, ProRes in
Chrome; Safari auf dem Mac kann ProRes meist), bekommt ein Symbol.
Dateien von vor dieser Funktion haben keine Vorschau. Auf der Upload-Seite
darf eine Sitzung nur für ihre eigenen Uploads eine Vorschau schicken.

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
  shares.php         Links zum Herunterladen und Upload-Seiten
  previews.php       Vorschaubilder annehmen, ablegen, an Listen hängen
  admin.php          Admin-Endpunkte
  public.php         Kundenseiten /s/… und /u/…: Passwort, Liste, Download, Upload
  totp.php           Zweiter Faktor (TOTP)
  cron.php           nächtliche Sicherung und Aufräumen (nur CLI)
  backup.php         Sicherung der SQLite-Datenbank, Rotation, optional Kopie nach db/
  views/admin.php, views/public.php, views/footer.php (wie auf maxlamm.de)
  assets/            admin.js, uploader.js, public.js, login.js, style.css, base.css, Schriften, Logo
  .htaccess
  config.sample.php
  tests/
    unit.php         Offline: SigV4 gegen AWS-Beispiele, CDN-Token gegen Bunny-Vektoren
    files_test.php   Dateilogik und Links gegen eine frische SQLite-Datei
    fake_s3.php      Fake-Bunny für den Browser-Test, prüft jede Signatur nach
    e2e.sh, e2e.js   Playwright: Ordner-Upload, Pause/Reload/Fortsetzen, Drag & Drop, Papierkorb,
                     Teilen mit Passwort, Kundenseite, Upload-Seite mit Grenze
deploy.sh            Upload zum Server, Zugang aus deploy.env
deploy.env.sample    Vorlage für deploy.env (gitignoriert)
totp-secret.php      Schlüssel für den zweiten Faktor erzeugen
LICENSE              MIT
```

## Sicherheit

- Admin-Login mit Passwort und optional einem zweiten Faktor (siehe unten).
- Sperre: 10 Fehlversuche in 15 Minuten pro IP, beim Admin-Login und beim
  Passwort eines Links.
- Scharfe Content-Security-Policy aus `csp_header()` in `server/core.php`.
  Zum Testen neuer Quellen `CSP_REPORT_ONLY` in `server/index.php` auf `true`.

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
mkdir -p /var/www/virtual/<user>/html/transfer
ln -s html/transfer /var/www/virtual/<user>/transfer.maxlamm.de
```

DNS: A- und AAAA-Einträge setzen, die `uberspace web domain add` ausgibt.

Danach einmal `./deploy.sh`, dann auf dem Server:

```sh
cd /var/www/virtual/<user>/html/transfer
cp config.sample.php config.php
chmod 600 config.php
```

In `config.php` eintragen:

- `ADMIN_PASSWORD_HASH`: `php -r 'echo password_hash("…", PASSWORD_DEFAULT), "\n";'`
- `SERVER_SECRET`: `openssl rand -hex 32`
- `DB_PATH`: `/home/<user>/transfer-data/transfer.sqlite`, **außerhalb** von `html/`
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
17 4 * * * php /var/www/virtual/<user>/html/transfer/cron.php
```

Leert abgelaufenen Papierkorb, löscht verwaiste Dateien bei Bunny und
verwirft Uploads, die seit 9 Tagen offen sind (Bunny verwirft sie nach 10).

Vorher sichert der Cronjob die Datenbank. Ein Fehler steht auf stderr, der
Exit-Code ist 1, das Aufräumen läuft trotzdem.

Sonst schreibt der Cronjob nur dann etwas, wenn Einträge im Papierkorb in
3 Tagen endgültig gelöscht werden (`TRASH_WARN_DAYS` in `cron.php`). Jeder
Eintrag steht in genau einer Mail. Cron schickt jede Ausgabe per Mail, wenn im Crontab `MAILTO=…` steht. Ohne
Ausgabe kommt keine Mail.

### Sicherung der Datenbank

Ohne die SQLite-Datei liegen bei Bunny nur Dateien mit Zufallsnamen. Deshalb
sichert `cron.php` die Datenbank jede Nacht vor dem Aufräumen:

- `SQLite3::backup()`, keine Dateikopie (die Datenbank läuft im WAL-Modus).
- Erst eine Temp-Datei, dann `PRAGMA integrity_check`, dann umbenennen in
  `transfer-YYYY-MM-DD.sqlite`. Eine kaputte Sicherung verdrängt keine gute.
- Ordner `BACKUP_DIR`, Standard `/home/<user>/transfer-data/backups`
  (neben der Datenbank, außerhalb von `html/`, `deploy.sh` fasst ihn nicht an).
  Rechte 0700 und 0600.
- `BACKUP_KEEP` Generationen, Standard 14. Die Rotation löscht nur Dateien
  mit genau diesem Namensmuster.
- Optional `BACKUP_TO_STORAGE => true`: Kopie unter `db/` in der Storage
  Zone, dort ebenfalls `BACKUP_KEEP` Generationen. Das Aufräumen bei Bunny
  löscht nur Keys aus der Tabelle `blobs`, `db/` bleibt unberührt. Die Pull
  Zone liefert `db/` nur mit gültigem Token aus.

Prüfen nach dem Deploy, auf dem Uberspace:

```
php /var/www/virtual/<user>/html/transfer/cron.php; echo $?
ls -la /home/<user>/transfer-data/backups
```

Wiederherstellen:

1. Den Cronjob für die Dauer auskommentieren (`crontab -e`).
2. Die aktuelle Datenbank wegschieben, mit `-wal` und `-shm`:
   `mv transfer.sqlite transfer.sqlite.alt` (die beiden anderen genauso).
3. Die Sicherung zurückkopieren:
   `cp backups/transfer-YYYY-MM-DD.sqlite transfer.sqlite && chmod 600 transfer.sqlite`
4. `https://transfer.maxlamm.de/admin` öffnen und die Dateiliste prüfen.
5. Den Cronjob wieder aktivieren.

### Zweiter Faktor (optional)

Mit `TOTP_SECRET` in `config.php` verlangt der Admin-Login zusätzlich einen
6-stelligen Code aus einer Authenticator-App (RFC 6238, 30 Sekunden). Jeder
Code gilt nur einmal.

1. Lokal `php totp-secret.php` ausführen.
2. Den Schlüssel in die App eintragen. In Apple Passwörter: Eintrag für
   transfer.maxlamm.de → Bestätigungscode einrichten → Schlüssel eingeben.
3. Auf dem Server `TOTP_SECRET` in `config.php` setzen.
4. Ab- und wieder anmelden.

Ohne App kein Login. Dann per SSH `TOTP_SECRET` in `config.php` leeren.

### Deploy

Der Zugang zum Server steht in `deploy.env` (gitignoriert). Einmalig anlegen:

```sh
cp deploy.env.sample deploy.env   # TRANSFER_HOST und TRANSFER_TARGET eintragen
```

```sh
./deploy.sh --dry-run    # zeigen, was passieren würde
./deploy.sh
```

`config.php` auf dem Server fasst das Skript nicht an.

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
- **Teilen:** Auswahl, dann das Link-Symbol oder Rechtsklick „Teilen …“.
  Titel, Notiz, Passwort und Ablauf (Vorgabe 30 Tage) lassen sich setzen.
  Geteilte Einträge tragen in der Liste ein kleines Link-Symbol.
- **Upload-Link:** im Ordner oben „Upload-Link“ oder Rechtsklick auf einen
  Ordner, „Upload-Link …“. Optional mit Höchstmenge in GB.
- **Kacheln:** Umschalter rechts in der Leiste über der Liste. Auf der
  Kundenseite schaltet die Ansicht automatisch auf Kacheln, sobald es
  Vorschaubilder gibt; ein Klick aufs Bild zeigt es groß, Pfeiltasten
  blättern.
- **Links:** Übersicht aller Links mit Zählern. Kopieren, öffnen,
  bearbeiten, beenden, löschen. Löschen entfernt nur den Link, nie Dateien.
  Wird ein Ordner endgültig gelöscht, verschwinden seine Upload-Links mit.

## Lizenz

MIT, siehe `LICENSE`.
