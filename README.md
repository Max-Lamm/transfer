# Transfer

File-Sharing für Footage und finale Videos unter <https://transfer.maxlamm.de>.
Dateien liegen in Bunny Storage, Downloads laufen signiert über die Pull Zone
`dl.maxlamm.de`. Seite und Datenbank liegen auf dem Uberspace.

Stand: **Machbarkeitstest** (`/probe`). Er prüft den einzigen offenen Punkt
der Architektur: Upload großer Dateien aus dem Browser direkt zu Bunny.

## Architektur

| Teil | Wo |
|---|---|
| App (PHP 8.3, später SQLite) | Uberspace, `transfer.maxlamm.de` |
| Dateien | Bunny Storage Zone mit S3-Schnittstelle, Region Frankfurt |
| Downloads | Pull Zone `dl.maxlamm.de`, Token Authentication, Dateiname per Edge Rule |

**Upload:** S3-Multipart. Der Server legt den Upload an und signiert die
einzelnen Stücke (64 MB, presigned URLs). Der Browser lädt direkt zu
`de-s3.storage.bunnycdn.com`. Das Storage-Passwort verlässt den Server nie,
und die Datei läuft nie über den Uberspace. Abbruch: Die UploadId liegt im
Browser, der Server fragt per ListParts nach, was schon oben ist, der Browser
lädt nur den Rest. Den Abschluss macht der Server, die ETags holt er selbst
per ListParts.

**Download:** Der Server leitet auf eine signierte URL der Pull Zone weiter
(Token Authentication V2, 10 Minuten gültig). Der Dateiname kommt als
Parameter `dl` mit und wird mitsigniert.

S3 bei Bunny ist laut Doku *Public Preview*: <https://bunny.net/docs/storage/s3>.
Relevante Grenzen: 10.000 Stücke pro Datei, Multipart-Sitzungen verfallen
nach 10 Tagen, presigned URLs höchstens 7 Tage, 1 Gbit/s pro Zone, CORS fest
auf `*`.

## Aufbau

```
server/
  index.php          Front-Controller
  core.php           Konfiguration, JSON, Session, Login, CSRF
  s3.php             AWS Signature V4 von Hand, Multipart, Objekte
  cdn.php            Token-Signatur der Pull Zone, Dateinamen, Keys
  probe.php          Endpunkte des Machbarkeitstests
  views/probe.php
  assets/probe.js, probe.css
  .htaccess
  config.sample.php
  tests/
    unit.php         Offline: SigV4 gegen AWS-Beispiele, CDN-Token gegen Bunny-Vektoren
    fake_s3.php      Fake-Bunny für den Browser-Test, prüft jede Signatur nach
    e2e.sh, e2e.js   Playwright: Login, Upload, Pause, Reload, Fortsetzen, Download, Löschen
deploy.sh
```

## Tests

```sh
php server/tests/unit.php
bash server/tests/e2e.sh      # braucht Playwright mit Chromium
```

## Einrichten

### Uberspace (einmalig)

```sh
uberspace web domain add transfer.maxlamm.de
mkdir -p /var/www/virtual/maxlamm/html/transfer
ln -s html/transfer /var/www/virtual/maxlamm/transfer.maxlamm.de
```

DNS: Den alten CNAME von `transfer` auf die Pull Zone löschen und die A- und
AAAA-Einträge setzen, die `uberspace web domain add` ausgibt.

Danach einmal `./deploy.sh`, dann auf dem Server:

```sh
cd /var/www/virtual/maxlamm/html/transfer
cp config.sample.php config.php
chmod 600 config.php
```

In `config.php` eintragen:

- `ADMIN_PASSWORD_HASH`: `php -r 'echo password_hash("…", PASSWORD_DEFAULT), "\n";'`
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

## Live-Test

Unter `https://transfer.maxlamm.de/probe` anmelden und der Reihe nach:

1. **Verbindung prüfen.** Erwartet: „Verbindung ok“.
2. **Upload** einer großen Datei (mindestens 2 GB, ideal eine echte 20–50-GB-Datei).
   Unterwegs **Pause**, Seite neu laden, dieselbe Datei wählen, **Start**.
   Erwartet: „Fortsetzen: N von M Stücken schon bei Bunny“, am Ende „FERTIG“.
3. **Download-Link erzeugen** und anklicken. Erwartet: Download startet, Dateiname stimmt.
4. **Gegenprobe ohne Token.** Erwartet: 403 von Bunny.
5. **Testdatei löschen.**
6. Protokoll kopieren und zurückmelden.
