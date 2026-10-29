/*
 * Upload-Warteschlange: S3-Multipart direkt zu Bunny.
 *
 * Vier Stücke laufen gleichzeitig, quer über die Dateien der Warteschlange.
 * Eine große Datei bekommt alle vier, viele kleine laufen nebeneinander.
 * Der Server signiert Stücke im Schwung (50 auf einmal) und schließt jede
 * Datei ab. Abbruch: Bricht die Seite weg, findet der Server den offenen
 * Upload über den Fingerabdruck wieder, sobald dieselbe Datei erneut in
 * denselben Ordner gezogen wird.
 */
window.Uploader = (() => {
  'use strict';

  const PARALLEL = 4;
  const SIGN_BATCH = 50;
  const RETRIES = 5;

  /** Dateien, die beim Kopieren von Karten und Platten mitkommen, aber niemand will. */
  const JUNK = /^(\.DS_Store|Thumbs\.db|desktop\.ini|\._.*|\.Spotlight-V100|\.Trashes|\.fseventsd)$/i;
  const isJunk = (relPath) => relPath.split('/').some((p) => JUNK.test(p) || p.startsWith('.'));

  let seq = 0;

  class Uploader {
    /**
     * base: Upload-Endpunkte, im Admin /admin/api/uploads, auf der Upload-Seite /api/uploads.
     * sendPreview(nodeId, jpegBlob, meta): schickt die Vorschau zum Server, onPreview danach.
     */
    constructor(api, { onChange, onFileDone, onPreview, sendPreview, base = '/admin/api/uploads' }) {
      this.api = api;
      this.base = base;
      this.sendPreview = sendPreview || null;
      this.onPreview = onPreview || (() => {});
      this.previewQueue = [];
      this.previewRunning = false;
      this.onChange = onChange || (() => {});
      this.onFileDone = onFileDone || (() => {});
      this.items = [];
      this.paused = false;
      this.running = 0;
      this.samples = [];
      window.addEventListener('online', () => this.retryFailed());
      window.addEventListener('beforeunload', (ev) => {
        if (this.active()) { ev.preventDefault(); ev.returnValue = ''; }
      });
    }

    /** entries: [{file, relPath}] in Ordner parentId (null = Wurzel). Gibt die Zahl übersprungener Systemdateien zurück. */
    add(entries, parentId, folderLabel) {
      let skipped = 0;
      for (const { file, relPath } of entries) {
        if (isJunk(relPath)) { skipped++; continue; }
        this.items.push({
          key: ++seq, file, relPath, parentId, folderLabel,
          state: 'waiting', error: '', name: relPath.split('/').pop(),
          server: null, done: new Set(), pending: [], inflight: new Map(), xhrs: new Set(), urls: new Map(),
        });
      }
      this.changed();
      this.ensureWorkers();
      return skipped;
    }

    active() {
      return this.items.some((i) => ['waiting', 'preparing', 'uploading', 'completing'].includes(i.state));
    }

    pause() {
      this.paused = true;
      for (const item of this.items) this.abortXhrs(item);
      this.changed();
    }

    resume() {
      this.paused = false;
      this.samples = [];
      this.changed();
      this.ensureWorkers();
    }

    async cancel(item) {
      const wasServer = item.server && item.state !== 'done';
      item.state = 'canceled';
      item.pending = [];
      this.abortXhrs(item);
      this.items = this.items.filter((i) => i !== item);
      this.changed();
      if (wasServer) {
        try { await this.api.post(`${this.base}/${item.server.id}/abort`); } catch { /* bleibt als offener Upload stehen */ }
      }
    }

    retry(item) {
      if (item.state !== 'error') return;
      item.state = 'waiting';
      item.error = '';
      item.urls.clear();
      this.changed();
      this.ensureWorkers();
    }

    retryFailed() {
      this.items.filter((i) => i.state === 'error').forEach((i) => this.retry(i));
    }

    clearDone() {
      this.items = this.items.filter((i) => i.state !== 'done');
      this.changed();
    }

    /* ---------- Fortschritt ---------- */

    partBytes(item, n) {
      const size = item.server.partSize;
      return Math.min(size, item.file.size - (n - 1) * size);
    }

    bytesDone(item) {
      if (item.state === 'done') return item.file.size;
      if (!item.server) return 0;
      let b = 0;
      for (const n of item.done) b += this.partBytes(item, n);
      for (const v of item.inflight.values()) b += v;
      return b;
    }

    stats() {
      let total = 0, done = 0, files = 0, filesDone = 0;
      for (const i of this.items) {
        total += i.file.size; done += this.bytesDone(i); files++;
        if (i.state === 'done') filesDone++;
      }
      // Tempo über die letzten 15 Sekunden.
      const now = performance.now();
      this.samples.push([now, done]);
      while (this.samples.length > 2 && now - this.samples[0][0] > 15000) this.samples.shift();
      const [t0, b0] = this.samples[0];
      const rate = now - t0 > 2000 ? ((done - b0) / (now - t0)) * 1000 : 0;
      return { total, done, files, filesDone, rate, eta: rate > 0 ? (total - done) / rate : 0 };
    }

    changed() {
      if (this.raf) return;
      this.raf = requestAnimationFrame(() => { this.raf = 0; this.onChange(this); });
    }

    /* ---------- Ablauf ---------- */

    ensureWorkers() {
      while (!this.paused && this.running < PARALLEL && this.items.some((i) => i.state === 'waiting' || i.pending.length)) {
        this.running++;
        this.worker().finally(() => { this.running--; this.changed(); });
      }
    }

    async worker() {
      while (!this.paused) {
        const job = await this.nextJob();
        if (!job) return;
        await this.uploadPart(job.item, job.n);
      }
    }

    async nextJob() {
      for (;;) {
        if (this.paused) return null;
        const up = this.items.find((i) => i.state === 'uploading' && i.pending.length);
        if (up) return { item: up, n: up.pending.shift() };
        const wait = this.items.find((i) => i.state === 'waiting');
        if (!wait) return null;
        await this.prepare(wait);
      }
    }

    async prepare(item) {
      item.state = 'preparing';
      this.changed();
      try {
        const r = await this.api.post(this.base, {
          parentId: item.parentId, relPath: item.relPath, size: item.file.size,
          type: item.file.type, lastModified: item.file.lastModified,
        });
        if (item.state === 'canceled') return;
        if (r.done) { this.finish(item, r.node); return; }
        item.server = r;
        item.done = new Set(r.doneParts);
        item.pending = [];
        for (let n = 1; n <= r.partCount; n++) if (!item.done.has(n)) item.pending.push(n);
        item.resumed = r.resumed && item.done.size > 0;
        item.state = 'uploading';
        if (!item.pending.length) await this.complete(item);
        // Andere Worker haben sich womöglich beendet, während hier vorbereitet wurde.
        this.ensureWorkers();
      } catch (e) {
        this.fail(item, e);
      }
      this.changed();
    }

    async ensureUrl(item, n) {
      const u = item.urls.get(n);
      if (u && u.until > Date.now() + 60000) return u.url;
      const want = [n, ...item.pending.filter((p) => !item.urls.has(p)).slice(0, SIGN_BATCH - 1)];
      const r = await this.api.post(`${this.base}/${item.server.id}/sign`, { parts: want });
      const until = Date.now() + r.expiresIn * 1000;
      for (const [k, url] of Object.entries(r.urls)) item.urls.set(Number(k), { url, until });
      return item.urls.get(n).url;
    }

    put(item, n, url) {
      return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        item.xhrs.add(xhr);
        const settle = (fn, arg) => { item.xhrs.delete(xhr); item.inflight.delete(n); fn(arg); };
        xhr.open('PUT', url);
        xhr.upload.onprogress = (ev) => { item.inflight.set(n, ev.loaded); this.changed(); };
        xhr.onload = () => {
          if (xhr.status >= 200 && xhr.status < 300) return settle(resolve);
          const err = new Error(`Bunny antwortet ${xhr.status}`);
          err.status = xhr.status;
          settle(reject, err);
        };
        xhr.onerror = () => settle(reject, Object.assign(new Error('Verbindung unterbrochen'), { status: 0 }));
        xhr.onabort = () => settle(reject, Object.assign(new Error('abgebrochen'), { aborted: true }));
        const start = (n - 1) * item.server.partSize;
        xhr.send(item.file.slice(start, start + item.server.partSize));
      });
    }

    async uploadPart(item, n) {
      for (let attempt = 1; ; attempt++) {
        if (item.state !== 'uploading') return;
        if (this.paused) { item.pending.unshift(n); return; }
        try {
          const url = await this.ensureUrl(item, n);
          if (this.paused || item.state !== 'uploading') {
            if (item.state === 'uploading') item.pending.unshift(n);
            return;
          }
          await this.put(item, n, url);
          item.done.add(n);
          this.changed();
          if (item.done.size === item.server.partCount && item.state === 'uploading') await this.complete(item);
          return;
        } catch (e) {
          if (e.aborted || this.paused) {
            if (item.state === 'uploading') item.pending.unshift(n);
            return;
          }
          if (e.status === 403) item.urls.delete(n);
          if (attempt >= RETRIES) {
            this.fail(item, e);
            return;
          }
          await new Promise((r) => setTimeout(r, Math.min(30000, 1000 * 2 ** attempt)));
        }
      }
    }

    async complete(item) {
      item.state = 'completing';
      this.changed();
      try {
        const r = await this.api.post(`${this.base}/${item.server.id}/complete`);
        this.finish(item, r.node);
      } catch (e) {
        this.fail(item, e);
      }
    }

    finish(item, node) {
      item.state = 'done';
      item.finalName = node.name;
      item.pending = [];
      this.changed();
      this.onFileDone(item, node);
      if (this.sendPreview && node && node.id && item.file.size > 0 && previewKind(item.file)) {
        this.previewQueue.push({ file: item.file, nodeId: node.id });
        this.runPreviews();
      }
    }

    /** Vorschaubilder nacheinander, damit sie die Uploads nicht ausbremsen. Fehler bleiben still. */
    async runPreviews() {
      if (this.previewRunning) return;
      this.previewRunning = true;
      while (this.previewQueue.length) {
        const { file, nodeId } = this.previewQueue.shift();
        try {
          const p = await makePreview(file);
          if (p) {
            await this.sendPreview(nodeId, p.blob, { w: p.w, h: p.h, duration: p.duration });
            this.onPreview(nodeId);
          }
        } catch { /* keine Vorschau, die Ansicht zeigt ein Symbol */ }
      }
      this.previewRunning = false;
    }

    fail(item, e) {
      if (item.state === 'canceled') return;
      item.state = 'error';
      item.error = e.message;
      item.pending = [];
      this.abortXhrs(item);
      this.changed();
    }

    abortXhrs(item) {
      for (const x of [...item.xhrs]) x.abort();
    }
  }

  /* ---------- Vorschaubilder ---------- */

  /*
   * Der Browser liest Bild oder Video lokal und zeichnet es verkleinert auf
   * ein Canvas. Was er nicht dekodieren kann (RAW, ProRes in Chrome …),
   * läuft in den Timeout oder einen Fehler und bekommt keine Vorschau.
   */
  const PREVIEW_SIDE = 640;
  const IMAGE_EXT = /\.(jpe?g|png|webp|gif|heic|heif|avif|bmp|tiff?)$/i;
  const VIDEO_EXT = /\.(mp4|m4v|mov|webm|mkv|avi|mts|m2ts|3gp)$/i;

  function previewKind(file) {
    if (IMAGE_EXT.test(file.name) || /^image\//.test(file.type)) return file.size <= 200e6 ? 'image' : null;
    if (VIDEO_EXT.test(file.name) || /^video\//.test(file.type)) return 'video';
    return null;
  }

  function timeout(promise, ms) {
    return Promise.race([promise, new Promise((_, rej) => setTimeout(() => rej(new Error('Zeit')), ms))]);
  }

  function drawScaled(source, w, h) {
    const scale = Math.min(1, PREVIEW_SIDE / Math.max(w, h));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(w * scale));
    canvas.height = Math.max(1, Math.round(h * scale));
    canvas.getContext('2d').drawImage(source, 0, 0, canvas.width, canvas.height);
    return new Promise((res) => canvas.toBlob(res, 'image/jpeg', 0.8));
  }

  async function imagePreview(file) {
    const url = URL.createObjectURL(file);
    try {
      const img = new Image();
      img.src = url;
      await img.decode();
      if (!img.naturalWidth) return null;
      return { blob: await drawScaled(img, img.naturalWidth, img.naturalHeight), w: img.naturalWidth, h: img.naturalHeight };
    } finally {
      URL.revokeObjectURL(url);
    }
  }

  async function videoPreview(file) {
    const url = URL.createObjectURL(file);
    const v = document.createElement('video');
    v.muted = true;
    v.playsInline = true;
    v.preload = 'auto';
    try {
      await new Promise((res, rej) => {
        v.onloadeddata = res;
        v.onerror = () => rej(new Error('Video nicht lesbar'));
        v.src = url;
      });
      if (!v.videoWidth) return null;
      const d = Number.isFinite(v.duration) ? v.duration : 0;
      // Nicht das erste Bild, das ist oft schwarz (Abblende, Klappe).
      const t = d > 2 ? Math.min(d * 0.2, 5) : 0;
      if (t > 0) await new Promise((res) => { v.onseeked = res; v.currentTime = t; });
      return { blob: await drawScaled(v, v.videoWidth, v.videoHeight), w: v.videoWidth, h: v.videoHeight, duration: d || null };
    } finally {
      v.removeAttribute('src');
      v.load();
      URL.revokeObjectURL(url);
    }
  }

  async function makePreview(file) {
    const kind = previewKind(file);
    if (!kind) return null;
    const p = await timeout(kind === 'image' ? imagePreview(file) : videoPreview(file), 20000);
    return p && p.blob ? p : null;
  }

  /** Vorschau als JPEG zum Server, für Admin und Upload-Seite gleich. */
  async function postPreview(url, csrf, blob, meta) {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries(meta)) if (v) q.set(k, String(Math.round(v * 100) / 100));
    const res = await fetch(`${url}${url.includes('?') ? '&' : '?'}${q}`, {
      method: 'POST', headers: { 'Content-Type': 'image/jpeg', 'X-CSRF-Token': csrf }, body: blob,
    });
    if (!res.ok) throw new Error(`Vorschau: ${res.status}`);
  }

  /* ---------- Dateien aus Drag & Drop und Auswahl ---------- */

  /** Liest Dateien samt Ordnerstruktur aus einem Drop. */
  async function fromDataTransfer(dt) {
    const entries = [...dt.items].map((i) => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
    if (!entries.length) return [...dt.files].map((file) => ({ file, relPath: file.name }));
    const out = [];
    async function walk(entry, prefix) {
      if (entry.isFile) {
        const file = await new Promise((res, rej) => entry.file(res, rej));
        out.push({ file, relPath: prefix + file.name });
      } else if (entry.isDirectory) {
        const reader = entry.createReader();
        // readEntries liefert in Häppchen (Chrome: 100), bis ein leeres kommt.
        for (;;) {
          const batch = await new Promise((res, rej) => reader.readEntries(res, rej));
          if (!batch.length) break;
          for (const child of batch) await walk(child, prefix + entry.name + '/');
        }
      }
    }
    for (const e of entries) await walk(e, '');
    return out;
  }

  function fromInput(input) {
    return [...input.files].map((file) => ({ file, relPath: file.webkitRelativePath || file.name }));
  }

  return { Uploader, fromDataTransfer, fromInput, isJunk, postPreview };
})();
