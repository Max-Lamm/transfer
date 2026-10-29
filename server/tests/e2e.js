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

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ acceptDownloads: true });
  // Kurz halten: Hängt ein Schritt, soll der Test schnell mit Meldung abbrechen.
  page.setDefaultTimeout(8000);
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
  await page.waitForFunction(() => location.hash.startsWith('#/f/'));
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
  await page.waitForFunction(() => document.querySelectorAll('#list .row[data-id]').length === 2);
  expect((await names()).join() === 'A001,Projekt Müller', 'A001 in die Wurzel kopiert', (await names()).join());
  const before = objects().length;

  /* Kontextmenü und Zeilensymbole */
  await row('A001').click({ button: 'right' });
  await page.waitForSelector('.ctx:not([hidden])');
  const menuItems = await page.$$eval('.ctx__item', (els) => els.map((e) => e.textContent));
  expect(menuItems.join('|') === 'Öffnen|Umbenennen|Kopieren nach …|Verschieben nach …|In den Papierkorb', 'Kontextmenü für einen Ordner', menuItems.join('|'));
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

  /* Rechte */
  const anon = await browser.newPage();
  const r1 = await anon.request.get(base + '/admin/api/folder');
  expect(r1.status() === 401, 'API ohne Login: 401', String(r1.status()));
  const r2 = await page.request.post(base + '/admin/api/folders', { data: { name: 'x' } });
  expect(r2.status() === 401, 'POST ohne CSRF-Token: 401', String(r2.status()));

  await browser.close();
  console.log(failed ? `\n${failed} FEHLGESCHLAGEN` : '\nALLES OK');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.log('FAIL ' + e.message); process.exit(1); });
