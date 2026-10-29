/*
 * Browser-Test gegen das Fake-S3: Login, Verbindung, Upload mit Pause und
 * Fortsetzen, Abschluss, Download-Link, Löschen. Aufruf über tests/e2e.sh.
 */
const { chromium } = require('playwright');
const fs = require('fs');
const crypto = require('crypto');

const [base, file, s3dir] = process.argv.slice(2);
const md5 = (p) => crypto.createHash('md5').update(fs.readFileSync(p)).digest('hex');
const fail = (msg) => { console.log('FAIL ' + msg); process.exitCode = 1; };

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  page.on('dialog', (d) => d.accept());
  page.on('pageerror', (e) => console.log('PAGEERROR ' + e.message));
  page.on('console', (m) => m.type() === 'error' && console.log('CONSOLE ' + m.text()));
  const log = () => page.locator('#log').innerText();
  const waitLog = (re, timeout = 60000) => page.waitForFunction(
    (src) => new RegExp(src).test(document.getElementById('log').textContent), re.source, { timeout });

  await page.goto(base + '/probe');
  await page.fill('input[name=password]', 'falsch');
  await page.click('#login button');
  await page.waitForFunction(() => document.getElementById('login-msg').textContent !== '');
  console.log('ok   falsches Passwort abgelehnt');
  await page.fill('input[name=password]', 'test');
  await page.click('#login button');
  await page.waitForSelector('#ping');
  console.log('ok   Login');

  await page.click('#ping');
  await waitLog(/Verbindung ok/);
  console.log('ok   Verbindung (Header-Signatur vom Server akzeptiert)');

  await page.setInputFiles('#file', file);
  await waitLog(/Datei gewählt/);
  await page.click('#start');
  await waitLog(/Erstes Stück ok/);
  console.log('ok   ' + (await log()).match(/Erstes Stück ok.*$/m)[0].replace(/^.*?Erstes/, 'Erstes'));
  await page.click('#pause');
  await waitLog(/Pausiert bei (\d+)\/(\d+)/);
  const paused = (await log()).match(/Pausiert bei (\d+)\/(\d+)/);
  console.log(`ok   Pause bei ${paused[1]}/${paused[2]}`);

  const key = (await log()).match(/Upload angelegt: (\S+),/)[1];

  // Neu laden wie nach einem Browser-Absturz, dann dieselbe Datei wieder wählen.
  await page.reload();
  await page.setInputFiles('#file', file);
  await waitLog(/offener Upload gefunden/);
  await page.click('#start');
  await waitLog(/Fortsetzen: (\d+) von/);
  const resumed = (await log()).match(/Fortsetzen: (\d+) von (\d+)/);
  if (Number(resumed[1]) < Number(paused[1])) fail('Fortsetzen hat Stücke verloren');
  console.log(`ok   Nach Reload fortgesetzt, ${resumed[1]} von ${resumed[2]} schon oben`);

  await waitLog(/FERTIG|ACHTUNG|FEHLER/, 120000);
  const text = await log();
  if (!/FERTIG/.test(text)) fail('kein FERTIG:\n' + text);
  const stored = `${s3dir}/objects/${key}`;
  if (md5(stored) !== md5(file)) fail('Inhalt weicht ab');
  else console.log('ok   Objekt bei Fake-Bunny identisch mit der Datei (md5)');
  const mpLeft = fs.readdirSync(`${s3dir}/mp`).length;
  if (mpLeft) fail(`${mpLeft} Multipart-Reste übrig`);

  await page.click('#download');
  const href = await page.locator('#dl a').getAttribute('href');
  if (!/^https:\/\/dl\.example\/probe\/[0-9a-f]{16}\/Gruesse-aus-Muenchen\.mov\?token=HS256-[\w-]+&dl=Gruesse%20aus%20Muenchen\.mov&expires=\d+$/.test(href)) fail('Download-URL: ' + href);
  else console.log('ok   Download-URL signiert, dl=' + decodeURIComponent(href.match(/dl=([^&]+)/)[1]));

  await page.click('#delete');
  await waitLog(/Gelöscht/);
  if (fs.existsSync(stored)) fail('Objekt nicht gelöscht');
  else console.log('ok   Löschen');

  // Ohne Login und ohne CSRF-Token darf nichts gehen.
  const anon = await browser.newPage();
  const r = await anon.request.post(base + '/api/probe/sign', { data: { key, uploadId: 'x', parts: [1] } });
  if (r.status() !== 401) fail('sign ohne Login: ' + r.status());
  const r2 = await page.request.post(base + '/api/probe/ping', { data: {} });
  if (r2.status() !== 401) fail('ping ohne CSRF: ' + r2.status());
  console.log('ok   ohne Login bzw. CSRF: 401');

  await browser.close();
  console.log(process.exitCode ? '\nFEHLGESCHLAGEN' : '\nALLES OK');
})().catch((e) => { console.log('FAIL ' + e.message); process.exit(1); });
