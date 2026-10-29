/*
 * Machbarkeitstest: S3-Multipart aus dem Browser direkt zu Bunny Storage.
 * Der Server legt den Upload an, signiert die Stücke und schließt ab.
 * Fortsetzen: UploadId liegt im localStorage, der Server liefert per
 * ListParts, welche Stücke schon da sind.
 */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const cfg = window.PROBE || {};
  const MB = 1024 * 1024;

  async function api(path, body = {}) {
    const res = await fetch(path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf || '' },
      body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  }

  /* ---------- Login ---------- */

  const loginForm = $('login');
  if (loginForm) {
    loginForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        await api('/login', { password: loginForm.password.value });
        location.reload();
      } catch (e) {
        $('login-msg').textContent = e.message;
      }
    });
    return;
  }

  /* ---------- Protokoll ---------- */

  const logEl = $('log');
  function log(msg) {
    const t = new Date().toLocaleTimeString('de-DE');
    logEl.textContent += `[${t}] ${msg}\n`;
    logEl.scrollTop = logEl.scrollHeight;
  }
  $('copy').addEventListener('click', () => {
    navigator.clipboard.writeText(`UA: ${navigator.userAgent}\n` + logEl.textContent)
      .then(() => log('Protokoll kopiert.'), () => log('Kopieren nicht möglich, bitte von Hand markieren.'));
  });
  const fmt = (b) => b >= 1024 * MB ? (b / 1024 / MB).toFixed(2) + ' GB' : (b / MB).toFixed(1) + ' MB';

  $('ping').addEventListener('click', async () => {
    try {
      const r = await api('/api/probe/ping');
      log(`Verbindung ok. Objekte unter probe/: ${r.objects.length}` +
        r.objects.map((o) => `\n    ${o.key} (${fmt(o.size)})`).join(''));
    } catch (e) {
      log(`Verbindung FEHLER: ${e.message}`);
    }
  });

  /* ---------- Upload ---------- */

  let st = null;       // laufender Upload
  let last = null;     // zuletzt fertiger Upload (für Download/Löschen)
  const fileInput = $('file');
  const fp = (f) => `probe:${f.name}:${f.size}:${f.lastModified}`;

  fileInput.addEventListener('change', () => {
    const f = fileInput.files[0];
    $('start').disabled = !f;
    const saved = f && localStorage.getItem(fp(f));
    $('abort').disabled = !saved;
    if (f) {
      log(`Datei gewählt: ${f.name}, ${fmt(f.size)}` + (saved ? ' (offener Upload gefunden, Start setzt fort)' : ''));
    }
  });

  function setRunning(running) {
    $('start').disabled = running || !fileInput.files[0];
    $('pause').disabled = !running;
    $('abort').disabled = running || !st;
    fileInput.disabled = running;
  }

  function progress() {
    if (!st) return;
    let bytes = 0;
    for (const n of st.done) bytes += partBytes(n);
    for (const v of st.inflight.values()) bytes += v;
    $('bar').value = bytes / st.file.size;
    const secs = (performance.now() - st.t0) / 1000;
    const sessionBytes = bytes - st.bytesAtStart;
    const rate = secs > 0 ? sessionBytes / secs : 0;
    const left = rate > 0 ? (st.file.size - bytes) / rate : 0;
    $('stat').textContent = `${fmt(bytes)} von ${fmt(st.file.size)} · Stücke ${st.done.size}/${st.partCount}` +
      ` · ${(rate / MB).toFixed(1)} MB/s` + (left > 0 ? ` · noch ca. ${Math.ceil(left / 60)} min` : '');
  }

  function partBytes(n) {
    const start = (n - 1) * st.partSize;
    return Math.min(st.partSize, st.file.size - start);
  }

  async function ensureUrls(n) {
    const u = st.urls.get(n);
    if (u && u.until > Date.now() + 60_000) return u.url;
    // Ein Schwung: dieses Stück plus die nächsten offenen ohne URL.
    const want = [n];
    for (let i = n + 1; i <= st.partCount && want.length < 50; i++) {
      if (!st.done.has(i) && !st.urls.has(i)) want.push(i);
    }
    const r = await api('/api/probe/sign', { key: st.key, uploadId: st.uploadId, parts: want });
    const until = Date.now() + r.expiresIn * 1000;
    for (const [k, url] of Object.entries(r.urls)) st.urls.set(Number(k), { url, until });
    return st.urls.get(n).url;
  }

  function putPart(n, url) {
    return new Promise((resolve, reject) => {
      const xhr = new XMLHttpRequest();
      st.xhrs.add(xhr);
      xhr.open('PUT', url);
      xhr.upload.onprogress = (ev) => { st.inflight.set(n, ev.loaded); progress(); };
      xhr.onload = () => {
        st.xhrs.delete(xhr);
        st.inflight.delete(n);
        if (xhr.status >= 200 && xhr.status < 300) {
          // Ohne Expose-Headers wäre getResponseHeader('ETag') null plus Konsolenwarnung.
          const m = xhr.getAllResponseHeaders().match(/^etag:\s*(.+)$/mi);
          resolve(m ? m[1].trim() : null);
        } else {
          const err = new Error(`HTTP ${xhr.status} ${xhr.responseText.slice(0, 300)}`);
          err.status = xhr.status;
          reject(err);
        }
      };
      xhr.onerror = () => {
        st.xhrs.delete(xhr);
        st.inflight.delete(n);
        const err = new Error('Netzwerk- oder CORS-Fehler (Status 0)');
        err.status = 0;
        reject(err);
      };
      xhr.onabort = () => {
        st.xhrs.delete(xhr);
        st.inflight.delete(n);
        const err = new Error('abgebrochen');
        err.aborted = true;
        reject(err);
      };
      const start = (n - 1) * st.partSize;
      xhr.send(st.file.slice(start, start + st.partSize));
    });
  }

  async function uploadPart(n) {
    for (let attempt = 1; ; attempt++) {
      if (st.paused) return;
      const t = performance.now();
      try {
        const url = await ensureUrls(n);
        const etag = await putPart(n, url);
        st.done.add(n);
        if (st.etagChecked === false) {
          st.etagChecked = true;
          log(`Erstes Stück ok (#${n}, ${fmt(partBytes(n))}, ${((performance.now() - t) / 1000).toFixed(1)} s). ` +
            `CORS-Preflight für PUT: ok. ETag im Browser lesbar: ${etag ? 'ja' : 'nein (egal, Server nutzt ListParts)'}`);
        }
        progress();
        return;
      } catch (e) {
        if (e.aborted || st.paused) return;
        if (e.status === 403) st.urls.delete(n);   // URL abgelaufen oder Signatur falsch
        log(`Stück #${n} Versuch ${attempt} fehlgeschlagen: ${e.message}`);
        if (attempt >= 4) throw e;
        await new Promise((r) => setTimeout(r, 1000 * 3 ** (attempt - 1)));
      }
    }
  }

  $('start').addEventListener('click', async () => {
    const file = fileInput.files[0];
    if (!file) return;
    const key = fp(file);
    let meta = JSON.parse(localStorage.getItem(key) || 'null');
    st = {
      file, done: new Set(), inflight: new Map(), urls: new Map(), xhrs: new Set(),
      paused: false, etagChecked: false, t0: performance.now(), bytesAtStart: 0,
    };
    setRunning(true);
    try {
      if (meta) {
        const r = await api('/api/probe/parts', { key: meta.key, uploadId: meta.uploadId });
        for (const p of r.parts) {
          // Nur vollständige Stücke zählen, ein abgerissenes wird neu geschickt.
          const expected = Math.min(meta.partSize, file.size - (p.n - 1) * meta.partSize);
          if (p.size === expected) st.done.add(p.n);
        }
        log(`Fortsetzen: ${st.done.size} von ${meta.partCount} Stücken schon bei Bunny, lade den Rest.`);
      } else {
        meta = await api('/api/probe/create', { name: file.name, size: file.size, type: file.type });
        localStorage.setItem(key, JSON.stringify(meta));
        log(`Upload angelegt: ${meta.key}, ${meta.partCount} Stücke à ${fmt(meta.partSize)}`);
      }
      Object.assign(st, meta);
      st.bytesAtStart = [...st.done].reduce((s, n) => s + partBytes(n), 0);

      const queue = [];
      for (let n = 1; n <= st.partCount; n++) if (!st.done.has(n)) queue.push(n);
      const workers = Array.from({ length: Number($('parallel').value) }, async () => {
        while (queue.length && !st.paused) await uploadPart(queue.shift());
      });
      await Promise.all(workers);
      if (st.paused) {
        log(`Pausiert bei ${st.done.size}/${st.partCount} Stücken. Zum Fortsetzen dieselbe Datei wählen und Start.`);
        return;
      }

      const secs = (performance.now() - st.t0) / 1000;
      log(`Alle Stücke oben in ${(secs / 60).toFixed(1)} min, Ø ${((file.size - st.bytesAtStart) / MB / secs).toFixed(1)} MB/s. Schließe ab …`);
      const r = await api('/api/probe/complete', { key: st.key, uploadId: st.uploadId, partCount: st.partCount, size: file.size });
      log(r.ok
        ? `FERTIG. Objekt hat ${fmt(r.size)} (${r.size} Bytes), stimmt mit der Datei überein. Abschluss dauerte ${r.completeMs} ms.`
        : `ACHTUNG: Größe weicht ab, Bunny meldet ${r.size}, erwartet ${r.expected}.`);
      localStorage.removeItem(key);
      last = { key: st.key, name: file.name };
      st = null;
      ['download', 'nosig', 'delete'].forEach((id) => { $(id).disabled = false; });
    } catch (e) {
      log(`FEHLER: ${e.message}`);
    } finally {
      setRunning(false);
    }
  });

  $('pause').addEventListener('click', () => {
    if (!st) return;
    st.paused = true;
    for (const x of [...st.xhrs]) x.abort();
    log('Pause gedrückt, laufende Stücke abgebrochen.');
  });

  $('abort').addEventListener('click', async () => {
    const file = fileInput.files[0];
    const meta = file && JSON.parse(localStorage.getItem(fp(file)) || 'null');
    if (!meta || !confirm('Offenen Upload verwerfen? Die Stücke bei Bunny werden gelöscht.')) return;
    try {
      await api('/api/probe/abort', { key: meta.key, uploadId: meta.uploadId });
      localStorage.removeItem(fp(file));
      st = null;
      log('Upload verworfen.');
    } catch (e) {
      log(`Verwerfen FEHLER: ${e.message}`);
    }
    setRunning(false);
  });

  /* ---------- Download ---------- */

  $('download').addEventListener('click', async () => {
    try {
      const r = await api('/api/probe/download', { key: last.key, name: last.name });
      $('dl').innerHTML = '';
      const a = document.createElement('a');
      a.href = r.url;
      a.textContent = `Herunterladen (${r.filename})`;
      $('dl').append(a);
      log(`Download-Link erzeugt, erwarteter Dateiname: ${r.filename}`);
    } catch (e) {
      log(`Download FEHLER: ${e.message}`);
    }
  });

  $('nosig').addEventListener('click', () => {
    window.open(`https://${cfg.cdnHost}/${last.key}`, '_blank', 'noopener');
    log('Gegenprobe ohne Token geöffnet, erwartet: 403 von Bunny.');
  });

  $('delete').addEventListener('click', async () => {
    if (!confirm('Testdatei bei Bunny löschen?')) return;
    try {
      await api('/api/probe/delete', { key: last.key });
      log(`Gelöscht: ${last.key}`);
      ['download', 'nosig', 'delete'].forEach((id) => { $(id).disabled = true; });
      $('dl').textContent = '';
    } catch (e) {
      log(`Löschen FEHLER: ${e.message}`);
    }
  });
})();
