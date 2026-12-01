# transfer.maxlamm.de

File-Sharing auf Bunny Storage (S3-Schnittstelle) + Pull Zone `dl.maxlamm.de`, App in PHP 8.3 auf dem Uberspace. Aufbau, Einrichtung und Live-Test stehen im README.

## Commands

```bash
php server/tests/unit.php        # offline, erwartet "0 fehlgeschlagen"
php server/tests/files_test.php  # Dateilogik gegen frische SQLite, erwartet "0 fehlgeschlagen"
bash server/tests/e2e.sh      # Playwright gegen Fake-S3, erwartet "ALLES OK"
./deploy.sh                   # rsync zum Uberspace (config.php bleibt dort)
```

## Gotchas

- **SigV4 ist von Hand gebaut** (`server/s3.php`). Nach Änderungen an Kodierung oder Sortierung beide Tests laufen lassen: `unit.php` prüft gegen die AWS-Doku-Beispiele, `fake_s3.php` rechnet jede Signatur nach, die wirklich durch Browser und HTTP ging.
- **Storage-Keys** bestehen nur aus `[A-Za-z0-9._/-]` (`key_safe_name`, `valid_key`). Deshalb braucht weder S3-Pfad noch CDN-Token eine Sonderbehandlung für Umlaute. Den echten Dateinamen trägt `dl=` in der Download-URL. Keys sind flach (`f/<zufall>-<name>`, `p/<zufall>.jpg`), keine Unterordner: Bunny Storage lässt leere Ordner nach dem Löschen stehen.
- **ETag** liest der Browser bei Bunny zwar (live geprüft), der Abschluss holt die ETags trotzdem serverseitig per ListParts. So hängt nichts am Browser.
- **Blobs vs. Nodes**: Ein Blob ist ein Objekt bei Bunny, ein Node eine Datei oder ein Ordner im Baum. Kopien teilen Blobs. Bei Bunny gelöscht wird nur über `files_gc_blobs()`, erst remote, dann die Zeile, nie umgekehrt.
- **Papierkorb**: `trashed_at` sitzt nur am obersten gelöschten Node, alles darunter gilt über `node_is_live()` als gelöscht. Der Unique-Index auf Namen schließt gelöschte oberste Nodes aus.
- **Sortierung** passiert in PHP (`sort_nodes`, Collator mit Zahlen-Sortierung), nicht in SQL. SQLite sortiert „c2 2.mov“ vor „c2.mov“.
- **Namen** werden NFC-normalisiert (`clean_name`). macOS liefert Umlaute zerlegt.
- **Playwright** verliert Dateien mit Umlaut im Pfad, Testdaten in `e2e.sh` deshalb nur ASCII.
- **Bunny S3 ist Public Preview.** Grenzen: 10.000 Stücke, Multipart-Sitzung 10 Tage, presigned höchstens 7 Tage.
- **Links** (`shares.php`, `public.php`): Jeder Endpunkt unter `/s|u/<slug>/` prüft die Passwort-Freigabe, nicht nur die Seite. Erreichbar ist ein Knoten nur über `share_resolve()` (freigegebener Vorfahr, nichts im Papierkorb). Uploads der Upload-Seite laufen mit `source = request:<id>`, `upload_get()` trennt sie von den Admin-Uploads.
- **Neue Tabellen** entstehen über `CREATE TABLE IF NOT EXISTS` in `DB_SCHEMA` beim ersten Zugriff. Neue Spalten an bestehenden Tabellen gehören zusätzlich in `DB_ADDED_COLUMNS` (`db.php`), `db_migrate()` ergänzt sie per `ALTER TABLE`.
- `S3_SCHEME` in der Config gibt es nur für die Tests (http gegen Fake-S3).

## Workflow

Commit, Push und Deploy nur auf explizite Anfrage.
