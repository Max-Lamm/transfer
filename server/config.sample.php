<?php
// Diese Datei nach config.php kopieren (steht in .gitignore) und ausfüllen.
// Auf dem Server: chmod 600 config.php
return [
    // Erzeugen mit:
    //   php -r 'echo password_hash("dein-passwort", PASSWORD_DEFAULT), "\n";'
    'ADMIN_PASSWORD_HASH' => 'HIER_DEN_password_hash_EINTRAGEN',

    // Optional: zweiter Faktor für den Admin-Login (TOTP). Leer oder weggelassen
    // heißt nur Passwort. Ein Geheimnis erzeugt `php totp-secret.php` im Repo.
    'TOTP_SECRET' => '',

    // Pepper für die IP-Hashes im Login-Rate-Limit. Erzeugen mit: openssl rand -hex 32
    'SERVER_SECRET' => 'HIER_EINEN_LANGEN_ZUFALLSSTRING_EINTRAGEN',

    // SQLite-Datenbank, AUSSERHALB des DocumentRoots. Der Ordner wird bei
    // Bedarf angelegt.
    'DB_PATH' => '/home/maxlamm/transfer-data/transfer.sqlite',

    // Optional: nächtliche Sicherung der Datenbank (cron.php). Ohne Eintrag gilt
    // <Ordner von DB_PATH>/backups und 14 Generationen. BACKUP_TO_STORAGE legt
    // zusätzlich eine Kopie unter db/ in der Storage Zone ab.
    'BACKUP_DIR'        => '/home/maxlamm/transfer-data/backups',
    'BACKUP_KEEP'       => 14,
    'BACKUP_TO_STORAGE' => false,

    // Tage, die Gelöschtes im Papierkorb bleibt, bevor es auch bei Bunny weg ist.
    'TRASH_DAYS' => 14,

    // Bunny Storage, S3-Schnittstelle (Storage → Zone → „Access“):
    //   Access Key ID     = Name der Storage Zone
    //   Secret Access Key = Passwort der Storage Zone (nicht das Read-only-Passwort)
    // Das Passwort bleibt auf dem Server. Der Browser bekommt nur
    // presigned URLs für einzelne Upload-Stücke.
    'S3_HOST'          => 'de-s3.storage.bunnycdn.com',
    'S3_REGION'        => 'de',
    'STORAGE_ZONE'     => 'HIER_ZONENNAME_EINTRAGEN',
    'STORAGE_PASSWORD' => 'HIER_ZONENPASSWORT_EINTRAGEN',

    // Pull Zone für Downloads (CDN → Pull Zone → Security → Token Authentication).
    'CDN_HOST'      => 'dl.maxlamm.de',
    'CDN_TOKEN_KEY' => 'HIER_TOKEN_KEY_EINTRAGEN',
];
