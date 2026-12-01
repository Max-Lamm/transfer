/*
 * Browser-Test der Dateiverwaltung gegen das Fake-S3 (Aufruf über tests/e2e.sh):
 * Login, Ordner, Ordner-Upload mit Struktur, Pause/Reload/Fortsetzen,
 * Umbenennen, Verschieben per Drag & Drop, Kopieren, Papierkorb mit
 * Rückgängig, Wiederherstellen, endgültig Löschen samt Bunny-Aufräumen.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const [base, dataDir, s3dir] = process.argv.slice(2);
const md5 = (p) => crypto.createHash('md5').update(fs.readFileSync(p)).digest('hex');
let failed = 0;
const ok = (msg) => console.log('ok   ' + msg);
const fail = (msg) => { console.log('FAIL ' + msg); failed++; };
const expect = (cond, msg, detail = '') => (cond ? ok(msg) : fail(msg + (detail ? `: ${detail}` : '')));
const objects = () => {
  const out = [];
  const walk = (d) => fs.existsSync(d) && fs.readdirSync(d, { withFileTypes: true })
    .forEach((e) => (e.isDirectory() ? walk(path.join(d, e.name)) : out.push(path.join(d, e.name))));
  walk(`${s3dir}/objects`);
  return out;
};

let shot = async () => {};
(async () => {
  const browser = await chromium.launch();
  // bypassCSP: waitForFunction wertet im Seitenkontext per eval aus, das verbietet die CSP.
  // Die CSP selbst prüft dieser Test deshalb nicht.
  const page = await browser.newPage({ acceptDownloads: true, bypassCSP: true });
  // Kurz halten: Hängt ein Schritt, soll der Test schnell mit Meldung abbrechen.
  page.setDefaultTimeout(8000);
  // Bei Abbruch ein Bild vom Stand, wenn E2E_SHOT einen Pfad nennt.
  shot = async () => { if (process.env.E2E_SHOT) await page.screenshot({ path: process.env.E2E_SHOT, fullPage: true }).catch(() => {}); };
  page.on('pageerror', (e) => fail('Seitenfehler: ' + e.message));
  page.on('dialog', (d) => d.accept());
  const names = () => page.$$eval('#list .row[data-id] .name', (els) => els.map((e) => e.firstChild.textContent));
  const row = (name) => page.locator('#list .row[data-id]', { has: page.locator('.name', { hasText: new RegExp(`^${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}/?$`) }) });
  // Zwei Frames warten: Der Titel kann vom vorigen Durchgang noch „fertig“ sagen.
  const queueDone = async () => {
    await page.evaluate(() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))));
    await page.waitForFunction(() => /Uploads fertig/.test(document.getElementById('q-title').textContent), null, { timeout: 120000 });
  };
  /** Wartet, bis die Liste genau diese Namen zeigt (sie lädt nach Uploads verzögert neu). */
  const waitNames = (list) => page.waitForFunction((want) => [...document.querySelectorAll('#list .row[data-id] .name')]
    .map((e) => e.firstChild.textContent).join() === want, list.join(), { timeout: 10000 }).then(() => true, () => false);
  const partsOnServer = () => (fs.existsSync(`${s3dir}/mp`) ? fs.readdirSync(`${s3dir}/mp`) : [])
    .reduce((n, d) => n + fs.readdirSync(`${s3dir}/mp/${d}`).filter((f) => /^\d+$/.test(f)).length, 0);
  const selAction = (label) => page.locator(`#sel-actions button[aria-label^="${label}"]`).click();
  const dialogOk = () => page.locator('#dlg .dlg__btns .btn:not(.btn--ghost)').click();

  /* Login */
  await page.goto(base + '/admin');
  await page.fill('#password', 'falsch');
  await page.click('#login button');
  await page.waitForFunction(() => document.getElementById('login-msg').textContent !== '');
  ok('falsches Passwort abgelehnt');
  await page.fill('#password', 'test');
  await page.click('#login button');
  await page.waitForSelector('#btn-newfolder');
  ok('Login');

  /* Ordner anlegen */
  await page.click('#btn-newfolder');
  await page.fill('#dlg input', 'Projekt Müller');
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  expect((await names()).join() === 'Projekt Müller', 'Ordner angelegt');
  await row('Projekt Müller').locator('[data-open]').click();
  // Auf den geladenen Ordner warten, nicht nur auf die Adresse: Der Upload nimmt
  // state.folderId, und das setzt erst load() nach dem hashchange.
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.includes('Projekt Müller'));
  ok('Ordner geöffnet');

  /* Ordner-Upload mit Struktur */
  await page.setInputFiles('#pick-dir', path.join(dataDir, 'Karte'));
  await queueDone();
  expect(await waitNames(['Karte']), 'Ordner hochgeladen, Wurzel heißt Karte', (await names()).join());
  expect(await page.locator('#toast').innerText().then((t) => /Systemdatei/.test(t)).catch(() => false), '.DS_Store übersprungen (Hinweis)');
  const counted = await page.waitForFunction(() => /3 Dateien/.test(document.querySelector('#list .row[data-id] .c-size').textContent), null, { timeout: 10000 })
    .then(() => true, () => false);
  expect(counted, 'Ordnergröße zählt 3 Dateien', await row('Karte').locator('.c-size').innerText());
  await row('Karte').locator('[data-open]').click();
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.includes('Karte'));
  await row('A001').locator('[data-open]').click();
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.includes('A001'));
  expect((await names()).join() === 'c1.mov,c2.mov,leer.txt', 'Unterordner mit Inhalt', (await names()).join());
  expect(objects().filter((o) => o.includes('/f/')).length === 3, 'drei Objekte bei Fake-Bunny');

  /* Pause, Reload, Fortsetzen */
  await page.click('#crumbs .crumb:nth-of-type(2)');
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.endsWith('Projekt Müller'));
  await page.setInputFiles('#pick-files', path.join(dataDir, 'gross.mov'));
  for (let i = 0; i < 300 && partsOnServer() < 2; i++) await page.waitForTimeout(100);
  await page.click('#q-pause');
  ok('Pause während des Uploads');
  await page.reload();
  await page.waitForSelector('#open-uploads:not([hidden])');
  expect(/gross\.mov/.test(await page.locator('#open-uploads').innerText()), 'unterbrochener Upload wird angezeigt');
  await page.setInputFiles('#pick-files', path.join(dataDir, 'gross.mov'));
  await page.waitForFunction(() => /fortgesetzt/.test(document.getElementById('q-list').textContent), null, { timeout: 30000 })
    .then(() => ok('Upload setzt nach Reload fort (Stücke übersprungen)'), () => fail('kein „fortgesetzt“'));
  await queueDone();
  const big = objects().find((o) => o.endsWith('gross.mov'));
  expect(big && md5(big) === md5(path.join(dataDir, 'gross.mov')), 'große Datei byte-identisch');
  await page.waitForFunction(() => document.getElementById('open-uploads').hidden);
  ok('Hinweis auf unterbrochenen Upload verschwindet');

  /* Gleicher Name noch einmal */
  await page.setInputFiles('#pick-files', path.join(dataDir, 'Karte/A001/c2.mov'));
  await queueDone();
  await page.setInputFiles('#pick-files', path.join(dataDir, 'Karte/A001/c2.mov'));
  await queueDone();
  expect(await waitNames(['Karte', 'c2.mov', 'c2 2.mov', 'gross.mov']), 'zweiter Upload gleichen Namens heißt „c2 2.mov“', (await names()).join());

  /* Umbenennen */
  await row('c2.mov').click();
  await selAction('Umbenennen');
  const sel = await page.$eval('#dlg input', (i) => i.value.slice(i.selectionStart, i.selectionEnd));
  expect(sel === 'c2', 'Umbenennen markiert den Namen ohne Endung', sel);
  await page.keyboard.type('Interview');
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.getElementById('list').textContent.includes('Interview.mov'));
  ok('umbenannt in Interview.mov');

  /* Verschieben per Drag & Drop */
  await row('Interview.mov').click();
  await row('c2 2.mov').click({ modifiers: ['Meta'] });
  expect((await page.locator('#sel-count').innerText()) === '2 ausgewählt', 'Mehrfachauswahl mit Cmd');
  await row('Interview.mov').dragTo(row('Karte'));
  await page.waitForFunction(() => !document.getElementById('list').textContent.includes('Interview.mov'));
  await row('Karte').locator('[data-open]').click();
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.includes('Karte'));
  expect((await names()).join() === 'A001,c2 2.mov,Interview.mov', 'zwei Dateien per Drag & Drop verschoben', (await names()).join());

  /* Ziehen ohne vorheriges Anklicken */
  expect((await page.locator('#list .row.is-selected').count()) === 0, 'nach dem Ordnerwechsel ist nichts gewählt');
  await row('Interview.mov').dragTo(row('A001'));
  expect(await waitNames(['A001', 'c2 2.mov']), 'nicht gewählte Datei direkt per Ziehen verschoben', (await names()).join());

  /* Kopieren über den Dialog */
  await row('A001').click();
  await selAction('Kopieren nach');
  await page.waitForSelector('#dlg .picker__row');
  await page.locator('#dlg .crumb').first().click();
  await page.waitForFunction(() => [...document.querySelectorAll('#dlg .picker__row')].some((b) => b.textContent === 'Projekt Müller'));
  await dialogOk();
  await page.waitForFunction(() => /kopiert/.test(document.getElementById('toast').textContent));
  await page.goto(base + '/admin#/');
  // Die alte Liste hat auch zwei Zeilen, deshalb auf die Namen warten.
  expect(await waitNames(['A001', 'Projekt Müller']), 'A001 in die Wurzel kopiert', (await names()).join());
  const before = objects().length;

  /* Kontextmenü und Zeilensymbole */
  await row('A001').click({ button: 'right' });
  await page.waitForSelector('.ctx:not([hidden])');
  const menuItems = await page.$$eval('.ctx__item', (els) => els.map((e) => e.textContent));
  expect(menuItems.join('|') === 'Öffnen|Teilen …|Upload-Link …|Umbenennen|Kopieren nach …|Verschieben nach …|In den Papierkorb', 'Kontextmenü für einen Ordner', menuItems.join('|'));
  await page.locator('.ctx__item', { hasText: 'Umbenennen' }).click();
  await page.keyboard.type('A001b');
  await page.keyboard.press('Enter');
  expect(await waitNames(['A001b', 'Projekt Müller']), 'Umbenennen über das Kontextmenü', (await names()).join());
  await page.keyboard.press('Escape');
  await row('A001b').hover();
  await row('A001b').locator('.ibtn[data-action=rename]').click();
  await page.keyboard.type('A001');
  await page.keyboard.press('Enter');
  expect(await waitNames(['A001', 'Projekt Müller']), 'Umbenennen über das Symbol an der Zeile', (await names()).join());
  await page.keyboard.press('Escape');
  await row('Projekt Müller').click({ button: 'right' });
  await page.waitForSelector('.ctx:not([hidden])');
  await page.keyboard.press('Escape');
  expect(await page.locator('.ctx').isHidden(), 'Esc schließt das Kontextmenü');
  expect((await page.locator('#sel-count').innerText()) === '1 ausgewählt', 'Rechtsklick wählt die Zeile');
  await page.keyboard.press('Escape');

  /* Papierkorb mit Rückgängig */
  await row('A001').click();
  await page.keyboard.press('Backspace');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  await page.locator('#toast button', { hasText: 'Rückgängig' }).click();
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 2);
  ok('Löschen per Backspace und Rückgängig');

  /* Papierkorb, Wiederherstellen, endgültig */
  await row('A001').click();
  await selAction('In den Papierkorb');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  await page.click('[data-nav=trash]');
  await page.waitForFunction(() => document.querySelectorAll('#list .row--trash[data-id]').length === 1);
  await row('A001').click();
  await selAction('Endgültig löschen');
  await dialogOk();
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 0);
  expect(objects().length === before, 'Kopie endgültig gelöscht, Originale bleiben bei Bunny', `${before} → ${objects().length}`);

  await page.goto(base + '/admin#/');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  await row('Projekt Müller').click();
  await page.keyboard.press('Delete');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 0);
  await page.goto(base + '/admin#/papierkorb');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  const from = await page.locator('#list .row[data-id] .c-from').innerText();
  expect(from === 'Dateien', 'Papierkorb zeigt Ursprung', from);
  await row('Projekt Müller').click();
  await selAction('Wiederherstellen');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 0);
  await page.goto(base + '/admin#/');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  ok('Wiederherstellen');

  await row('Projekt Müller').click();
  await page.keyboard.press('Delete');
  await page.goto(base + '/admin#/papierkorb');
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 1);
  await page.click('#btn-empty-trash');
  await dialogOk();
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 0);
  expect(objects().length === 0, 'Papierkorb geleert, Fake-Bunny ist leer', objects().join());

  /* Teilen */
  await page.goto(base + '/admin#/');
  await page.click('#btn-newfolder');
  await page.fill('#dlg input', 'Lieferung');
  await page.keyboard.press('Enter');
  await waitNames(['Lieferung']);
  await row('Lieferung').locator('[data-open]').click();
  // Auf den geladenen Ordner warten, nicht nur auf die Adresse: Der Upload nimmt
  // state.folderId, und das setzt erst load() nach dem hashchange.
  await page.waitForFunction(() => document.querySelector('#crumbs').textContent.includes('Lieferung'));
  await page.setInputFiles('#pick-dir', path.join(dataDir, 'Karte'));
  await queueDone();
  await page.setInputFiles('#pick-files', path.join(dataDir, 'Karte/A001/c2.mov'));
  await queueDone();
  expect(await waitNames(['Karte', 'c2.mov']), 'Lieferung befüllt', (await names()).join());

  await row('c2.mov').click();
  await selAction('Teilen');
  await page.fill('#lk-title', 'Finale Fassung');
  await page.fill('#lk-pw', 'kunde1');
  await page.click('#dlg button[type=submit]');
  await page.waitForSelector('#lk-url');
  const url1 = await page.inputValue('#lk-url');
  expect(/^https:\/\/transfer\.maxlamm\.de\/s\/[a-z0-9]{16}$/.test(url1), 'Link zum Herunterladen erstellt', url1);
  await page.locator('#dlg .btn', { hasText: 'Schließen' }).click();
  await page.waitForFunction(() => document.querySelector('#list .row[data-id] .mark') !== null);
  ok('Datei in der Liste als geteilt markiert');

  await row('Karte').click({ button: 'right' });
  await page.locator('.ctx__item', { hasText: 'Teilen' }).click();
  await page.check('#lk-never');
  await page.click('#dlg button[type=submit]');
  await page.waitForSelector('#lk-url');
  const url2 = await page.inputValue('#lk-url');
  await page.locator('#dlg .btn', { hasText: 'Schließen' }).click();
  const local = (u) => u.replace('https://transfer.maxlamm.de', base);

  const cust = await browser.newContext({ acceptDownloads: true });
  const cdnHits = [];
  await cust.route('https://dl.example/**', (route) => {
    cdnHits.push(route.request().url());
    route.fulfill({ status: 200, headers: { 'Content-Disposition': 'attachment; filename="x"' }, body: 'x' });
  });
  const cp = await cust.newPage();
  cp.setDefaultTimeout(8000);
  cp.on('pageerror', (e) => fail('Seitenfehler Kunde: ' + e.message));
  const r403 = await cp.request.get(local(url1) + '/api/list');
  expect(r403.status() === 403, 'Liste ohne Passwort: 403', String(r403.status()));
  await cp.goto(local(url1));
  await cp.fill('#password', 'falsch');
  await cp.click('#unlock button');
  await cp.waitForFunction(() => document.getElementById('unlock-msg').textContent !== '');
  ok('Kunde: falsches Passwort abgelehnt');
  await cp.fill('#password', 'kunde1');
  await cp.click('#unlock button');
  await cp.waitForSelector('#list .row[data-id]');
  expect((await cp.locator('.pub__title').innerText()).toUpperCase() === 'FINALE FASSUNG', 'Kunde sieht den Titel');
  const custNames = () => cp.$$eval('#list .row[data-id] .name', (els) => els.map((e) => e.firstChild.textContent).join());
  expect(await custNames() === 'c2.mov', 'Kunde sieht nur die geteilte Datei', await custNames());
  await cp.locator('#list .row[data-id] button', { hasText: 'Herunterladen' }).click();
  for (let i = 0; i < 50 && !cdnHits.length; i++) await cp.waitForTimeout(100);
  expect(cdnHits.length === 1 && /dl=c2\.mov/.test(cdnHits[0]) && /token=HS256-/.test(cdnHits[0]), 'Download über signierte CDN-URL', cdnHits.join(' '));

  await cp.goto(local(url2));
  await cp.waitForSelector('#list .row[data-id]');
  expect(await custNames() === 'A001', 'ein geteilter Ordner zeigt gleich seinen Inhalt', await custNames());
  expect(await cp.locator('#crumbs').isHidden(), 'ohne Pfadzeile auf oberster Ebene');
  await cp.locator('#list a.name', { hasText: 'A001' }).click();
  await cp.waitForFunction(() => document.getElementById('crumbs').textContent.includes('A001'));
  expect(await custNames() === 'c1.mov,c2.mov,leer.txt', 'Kunde öffnet Unterordner', await custNames());
  await cp.click('#dl-all');
  for (let i = 0; i < 60 && cdnHits.length < 4; i++) await cp.waitForTimeout(100);
  expect(cdnHits.length === 4, 'Alle herunterladen: drei Downloads', String(cdnHits.length));
  const forged = await cp.evaluate(async (id) => (await fetch(location.pathname + '/api/list?id=' + id)).status,
    await page.evaluate(() => Number(location.hash.match(/\d+/)[0])));
  expect(forged === 404, 'Ordner über der Freigabe nicht erreichbar', String(forged));

  await page.click('#q-clear');
  await page.goto(base + '/admin#/links');
  await page.waitForSelector('.lrow');
  const linkText = await page.locator('.links').first().innerText();
  expect(/Finale Fassung[\s\S]*1 Download/.test(linkText) && /Karte[\s\S]*3 Downloads/.test(linkText), 'Links zählen Downloads', linkText.replace(/\s+/g, ' '));
  // Passwortseite und Ordnerwechsel (nur Hash) zählen nicht, die Aufrufe des Admins auch nicht.
  expect(/Finale Fassung[\s\S]*· 1 Aufruf, zuletzt/.test(linkText) && /Karte[\s\S]*· 1 Aufruf, zuletzt/.test(linkText),
    'Links zählen Aufrufe', linkText.replace(/\s+/g, ' '));
  const shareRow = (title) => page.locator('.lrow', { has: page.locator('.lrow__name', { hasText: title }) });
  await shareRow('Finale Fassung').locator('[data-action=rename]').click();
  await page.locator('#dlg button', { hasText: 'Ändern' }).click();
  await page.fill('#lk-pw', 'kunde2');
  await page.click('#dlg button[type=submit]');
  await page.waitForFunction(() => /Gespeichert/.test(document.getElementById('toast').textContent));
  await cp.goto(local(url1));
  expect(await cp.locator('#unlock').isVisible(), 'neues Passwort sperrt alte Freigabe');
  await shareRow('Karte').locator('[data-action=pause]').click();
  await page.waitForFunction(() => /beendet/.test(document.getElementById('toast').textContent));
  const ended = await cp.goto(local(url2));
  expect(ended.status() === 410 && /Link beendet/.test(await cp.textContent('h1')), 'beendeter Link: 410', String(ended.status()));
  const missing = await cp.goto(base + '/s/abcdefghjkmnpqrs');
  expect(missing.status() === 404, 'unbekannter Link: 404', String(missing.status()));

  /* Upload-Link */
  await page.goto(base + '/admin#/');
  await waitNames(['Lieferung']);
  await row('Lieferung').locator('[data-open]').click();
  await page.waitForSelector('#btn-request:not([hidden])');
  await page.click('#btn-request');
  await page.fill('#lk-note', 'Bitte Karten von Tag 2');
  await page.click('#dlg button[type=submit]');
  await page.waitForSelector('#lk-url');
  const url3 = await page.inputValue('#lk-url');
  expect(/\/u\/[a-z0-9]{16}$/.test(url3), 'Upload-Link erstellt', url3);
  await page.locator('#dlg .btn', { hasText: 'Schließen' }).click();
  await cp.goto(local(url3));
  expect(/Bitte Karten von Tag 2/.test(await cp.innerText('.pub__note')), 'Upload-Seite zeigt die Notiz');
  await cp.setInputFiles('#pick-files', path.join(dataDir, 'Karte/A001/c1.mov'));
  await cp.waitForFunction(() => /^Fertig/.test(document.getElementById('q-title').textContent), null, { timeout: 30000 });
  ok('Externer Upload fertig');
  // Startdaten stehen seit der CSP im JSON-Block #boot, nicht mehr in window.TRANSFER.
  const foreign = await cp.evaluate(async () => {
    const cfg = JSON.parse(document.getElementById('boot').textContent);
    return (await fetch(cfg.base + '/api/preview?id=1', {
      method: 'POST', headers: { 'Content-Type': 'image/jpeg', 'X-CSRF-Token': cfg.csrf }, body: 'x' })).status;
  });
  expect(foreign === 403, 'Upload-Seite: Vorschau nur für eigene Uploads', String(foreign));
  const pBefore = objects().filter((o) => o.includes('/p/')).length;
  await cp.setInputFiles('#pick-files', path.join(dataDir, 'Bilder/foto.jpg'));
  await cp.waitForFunction(() => /^Fertig · 2/.test(document.getElementById('q-title').textContent), null, { timeout: 30000 });
  for (let i = 0; i < 100 && objects().filter((o) => o.includes('/p/')).length === pBefore; i++) await cp.waitForTimeout(100);
  expect(objects().filter((o) => o.includes('/p/')).length === pBefore + 1, 'Upload-Seite: Vorschau für eigenes Foto');
  await page.goto(base + '/admin#/');
  await waitNames(['Lieferung']);
  await row('Lieferung').locator('[data-open]').click();
  expect(await waitNames(['Karte', 'c1.mov', 'c2.mov', 'foto.jpg']), 'externe Dateien liegen im Zielordner', (await names()).join());
  const up = objects().find((o) => o.endsWith('c1.mov') && md5(o) === md5(path.join(dataDir, 'Karte/A001/c1.mov')));
  expect(!!up, 'externe Datei byte-identisch bei Fake-Bunny');
  const adminUploads = await page.request.get(base + '/admin/api/uploads');
  expect((await adminUploads.json()).uploads.length === 0, 'Upload-Seite taucht nicht in offenen Admin-Uploads auf');

  await page.goto(base + '/admin#/links');
  await page.waitForSelector('.lrow[data-kind=u]');
  await page.locator('.lrow[data-kind=u] [data-action=rename]').click();
  await page.fill('#lk-limit', '0.022');
  await page.click('#dlg button[type=submit]');
  await page.waitForFunction(() => /Gespeichert/.test(document.getElementById('toast').textContent));
  expect(/2 Dateien · 21 MB von 22 MB/.test(await page.locator('.lrow[data-kind=u]').innerText()), 'Upload-Link zählt Dateien und Menge',
    await page.locator('.lrow[data-kind=u]').innerText());
  await cp.reload();
  await cp.setInputFiles('#pick-files', path.join(dataDir, 'Karte/A001/c2.mov'));
  await cp.waitForFunction(() => /nicht übertragen/.test(document.getElementById('q-title').textContent));
  expect(/vereinbarte Menge/.test(await cp.innerText('#q-list')), 'Grenze greift auf der Upload-Seite');
  await cust.close();

  /* Vorschaubilder und Kacheln */
  await page.goto(base + '/admin#/');
  await waitNames(['Lieferung']);
  const previewsBefore = objects().filter((o) => /\/p\/[0-9a-f]{16}\.jpg$/.test(o)).length;
  await page.setInputFiles('#pick-dir', path.join(dataDir, 'Bilder'));
  await queueDone();
  await waitNames(['Bilder', 'Lieferung']);
  await row('Bilder').locator('[data-open]').click();
  await page.waitForFunction(() => document.querySelectorAll('#list .c-thumb img').length === 2, null, { timeout: 20000 })
    .then(() => ok('Vorschau für Bild und Video erzeugt'), async () => fail('Vorschaubilder fehlen: ' + await page.locator('#list .c-thumb img').count()));
  expect(objects().filter((o) => /\/p\/[0-9a-f]{16}\.jpg$/.test(o)).length === previewsBefore + 2, 'Vorschaubilder bei Fake-Bunny unter p/');
  expect(objects().every((o) => !/\/f\/[^/]+\//.test(o)), 'Keys flach, keine Ordner pro Datei', objects().filter((o) => /\/f\/[^/]+\//.test(o)).join());
  await page.click('#layout [data-layout=grid]');
  expect(await page.locator('#list.is-grid').count() === 1, 'Kachelansicht');
  await row('clip.webm').hover();
  expect(await row('clip.webm').locator('.ibtn--more').isVisible() && !(await row('clip.webm').locator('.ibtn[data-action=download]').isVisible()),
    'Kachel: nur „mehr“ statt Symbolreihe');
  await row('clip.webm').locator('.ibtn--more').click();
  await page.waitForSelector('.ctx:not([hidden])');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  const badge = await page.locator('#list .c-thumb__badge').innerText().catch(() => '');
  expect(badge === '0:03', 'Video zeigt seine Länge', badge);
  await page.click('#layout [data-layout=list]');
  await row('clip.webm').click();
  await selAction('Teilen');
  await page.click('#dlg button[type=submit]');
  await page.waitForSelector('#lk-url');
  const url4 = await page.inputValue('#lk-url');
  await page.locator('#dlg .btn', { hasText: 'Schließen' }).click();
  const cust2 = await browser.newContext();
  const cp2 = await cust2.newPage();
  cp2.setDefaultTimeout(8000);
  await cp2.goto(url4.replace('https://transfer.maxlamm.de', base));
  await cp2.waitForSelector('#list .row');
  expect(await cp2.locator('#list.is-grid .c-thumb img').count() === 1, 'Kundenseite: mit Vorschau gleich als Kacheln');
  await cp2.locator('#list .c-thumb img').click();
  await cp2.waitForSelector('#viewer:not([hidden]) img');
  await cp2.keyboard.press('Escape');
  expect(await cp2.locator('#viewer').isHidden(), 'größere Ansicht öffnet und schließt');
  await cust2.close();

  /* Rechte */
  const anon = await browser.newPage();
  const r1 = await anon.request.get(base + '/admin/api/folder');
  expect(r1.status() === 401, 'API ohne Login: 401', String(r1.status()));
  const r2 = await page.request.post(base + '/admin/api/folders', { data: { name: 'x' } });
  expect(r2.status() === 401, 'POST ohne CSRF-Token: 401', String(r2.status()));

  await browser.close();
  console.log(failed ? `\n${failed} FEHLGESCHLAGEN` : '\nALLES OK');
  process.exit(failed ? 1 : 0);
})().catch(async (e) => { console.log('FAIL ' + e.message.split('\n')[0]); await shot(); process.exit(1); });
