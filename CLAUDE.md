# transfer.maxlamm.de

File-Sharing auf Bunny Storage (S3-Schnittstelle) + Pull Zone `dl.maxlamm.de`, App in PHP 8.3 auf dem Uberspace. Aufbau, Einrichtung und Live-Test stehen im README.

## Commands

```bash
php server/tests/unit.php     # offline, erwartet "0 fehlgeschlagen"
bash server/tests/e2e.sh      # Playwright gegen Fake-S3, erwartet "ALLES OK"
./deploy.sh                   # rsync zum Uberspace (config.php bleibt dort)
```

## Gotchas

- **SigV4 ist von Hand gebaut** (`server/s3.php`). Nach Änderungen an Kodierung oder Sortierung beide Tests laufen lassen: `unit.php` prüft gegen die AWS-Doku-Beispiele, `fake_s3.php` rechnet jede Signatur nach, die wirklich durch Browser und HTTP ging.
- **Storage-Keys** bestehen nur aus `[A-Za-z0-9._/-]` (`key_safe_name`, `valid_key`). Deshalb braucht weder S3-Pfad noch CDN-Token eine Sonderbehandlung für Umlaute. Den echten Dateinamen trägt `dl=` in der Download-URL.
- **ETag** darf der Browser bei Bunny vermutlich nicht lesen (kein Expose-Headers). Der Abschluss holt die ETags deshalb serverseitig per ListParts.
- **Bunny S3 ist Public Preview.** Grenzen: 10.000 Stücke, Multipart-Sitzung 10 Tage, presigned höchstens 7 Tage.
- `S3_SCHEME` in der Config gibt es nur für die Tests (http gegen Fake-S3).

## Workflow

Commit, Push und Deploy nur auf explizite Anfrage.
