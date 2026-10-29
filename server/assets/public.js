/*
 * Kundenseiten: Passwort, Download-Seite (/s/<slug>) und Upload-Seite (/u/<slug>).
 * Die Download-Seite navigiert über den Hash wie die Verwaltung: #/ und #/f/<id>.
 */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const cfg = window.TRANSFER || {};

  const api = {
    async req(method, path, body) {
      const res = await fetch(cfg.base + path, {
        method,
        headers: method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf } : {},
        body: method === 'POST' ? JSON.stringify(body || {}) : undefined,
      });
      const data = await res.json().catch(() => ({}));
      // Passwort neu gesetzt oder Link beendet: Die Seite zeigt dann den passenden Stand.
      if (res.status === 403 || res.status === 410) { location.reload(); throw new Error(data.error || 'Nicht mehr verfügbar'); }
      if (!res.ok) throw new Error(data.error || `Fehler ${res.status}`);
      return data;
    },
    get(path) { return this.req('GET', path); },
    post(path, body) { return this.req('POST', path, body); },
  };

  function h(tag, attrs = {}, ...children) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (v === false || v == null) continue;
      if (k === 'class') el.className = v;
      else if (k === 'dataset') Object.assign(el.dataset, v);
      else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else el.setAttribute(k, v === true ? '' : v);
    }
    for (const c of children.flat()) if (c != null && c !== false) el.append(c);
    return el;
  }

  function fmtSize(b) {
    if (b < 1000) return `${b} B`;
    const u = ['KB', 'MB', 'GB', 'TB'];
    let i = -1;
    do { b /= 1000; i++; } while (b >= 1000 && i < u.length - 1);
    return `${b.toLocaleString('de-DE', { maximumFractionDigits: b < 10 ? 1 : 0 })} ${u[i]}`;
  }
  function fmtDuration(s) {
    if (s < 90) return `${Math.max(1, Math.round(s))} s`;
    if (s < 5400) return `${Math.round(s / 60)} min`;
    return `${Math.floor(s / 3600)} h ${Math.round((s % 3600) / 60)} min`;
  }

  let toastTimer = 0;
  function toast(msg) {
    const el = $('toast');
    if (!el) return;
    el.replaceChildren(h('span', {}, msg));
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 5000);
  }

  /* ---------- Passwort ---------- */

  const unlock = $('unlock');
  if (unlock) {
    unlock.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const msg = $('unlock-msg');
      const btn = unlock.querySelector('button');
      msg.textContent = '';
      btn.disabled = true;
      try {
        await api.post('/unlock', { password: $('password').value });
        location.reload();
      } catch (e) {
        msg.textContent = e.message;
        $('password').select();
      } finally {
        btn.disabled = false;
      }
    });
  }

  /* ---------- Download-Seite ---------- */

  if ($('share')) {
    const dlIcon = () => {
      const el = h('span', { class: 'icon', 'aria-hidden': 'true' });
      el.innerHTML = DL;
      return el;
    };
    const DL = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11"/><path d="M7.5 10.5 12 15l4.5-4.5"/><path d="M5 20h14"/></svg>';
    let items = [];
    let seq = 0;

    const folderId = () => {
      const m = location.hash.match(/^#\/f\/(\d+)$/);
      return m ? Number(m[1]) : null;
    };

    async function load() {
      const my = ++seq;
      try {
        const r = await api.get(`/api/list?id=${folderId() ?? ''}`);
        if (my !== seq) return;
        items = r.items;
        render(r.path);
      } catch (e) {
        if (my !== seq) return;
        if (folderId() !== null) { location.hash = '#/'; return; }
        toast(e.message);
      }
    }

    function render(path) {
      const crumbs = [h('a', { class: 'crumb', href: '#/' }, 'Übersicht')];
      for (const p of path) crumbs.push(h('span', { class: 'crumb__sep' }, '/'), h('a', { class: 'crumb', href: `#/f/${p.id}` }, p.name));
      $('crumbs').replaceChildren(...crumbs);
      $('crumbs').hidden = !path.length;

      const files = items.filter((i) => i.kind === 'file');
      const btn = $('dl-all');
      btn.hidden = files.length < 2;
      btn.textContent = `Alle ${files.length} Dateien herunterladen`;
      $('crumbs').parentElement.hidden = !path.length && btn.hidden;

      $('list').replaceChildren(...items.map((item) => {
        const isFolder = item.kind === 'folder';
        return h('div', { class: 'row row--pub' + (isFolder ? ' row--folder' : ''), dataset: { id: String(item.id) } },
          h('span', { class: 'c-name' }, isFolder
            ? h('a', { class: 'name name--folder', href: `#/f/${item.id}` }, item.name, h('span', { class: 'name__slash' }, '/'))
            : h('span', { class: 'name' }, item.name)),
          h('span', { class: 'c-size' }, isFolder ? (item.files ? `${fmtSize(item.size)} · ${item.files} ${item.files === 1 ? 'Datei' : 'Dateien'}` : 'leer') : fmtSize(item.size)),
          h('span', { class: 'c-actions' }, isFolder
            ? h('a', { class: 'btn btn--ghost btn--small', href: `#/f/${item.id}` }, 'Öffnen')
            : h('button', { class: 'btn btn--ghost btn--small', type: 'button', 'aria-label': `${item.name} herunterladen`, onclick: () => download([item]) },
              dlIcon(), 'Herunterladen')));
      }));
      $('hint').textContent = !items.length ? 'Hier ist gerade nichts.'
        : files.length > 1 ? 'Mehrere Dateien auf einmal: Der Browser fragt eventuell, ob er mehrere Downloads erlauben soll.' : '';
    }

    /** Mehrere Downloads über unsichtbare iframes. Ein Link nach dem anderen würde den vorigen abbrechen. */
    async function download(files) {
      for (const f of files) {
        try {
          const { url } = await api.post('/api/download', { id: f.id });
          if (files.length === 1) { location.href = url; return; }
          const frame = h('iframe', { src: url, hidden: true });
          document.body.append(frame);
          setTimeout(() => frame.remove(), 60000);
          await new Promise((r) => setTimeout(r, 700));
        } catch (e) { toast(e.message); }
      }
    }

    $('dl-all').addEventListener('click', () => download(items.filter((i) => i.kind === 'file')));
    window.addEventListener('hashchange', load);
    load();
  }

  /* ---------- Upload-Seite ---------- */

  if ($('request')) {
    const STATE_TEXT = { waiting: 'Wartet', preparing: 'Wird vorbereitet', completing: 'Wird abgeschlossen', done: 'Fertig' };
    const leftEl = $('left');
    let left = leftEl ? Number(leftEl.dataset.left) : null;
    const showLeft = () => { if (leftEl) leftEl.textContent = `noch ${fmtSize(left)} frei`; };

    const uploader = new window.Uploader.Uploader(api, {
      base: '/api/uploads',
      onChange: renderQueue,
      onFileDone: (item) => { if (left !== null) { left = Math.max(0, left - item.file.size); showLeft(); } },
    });

    function add(entries) {
      if (!entries.length) return;
      const skipped = uploader.add(entries, null, '');
      if (skipped) toast(`${skipped} Systemdatei${skipped === 1 ? '' : 'en'} (.DS_Store usw.) übersprungen`);
    }

    function renderQueue() {
      const items = uploader.items;
      $('upl').hidden = !items.length;
      if (!items.length) return;
      const s = uploader.stats();
      const running = uploader.active();
      const failed = items.filter((i) => i.state === 'error').length;
      $('q-title').textContent = running ? `Wird hochgeladen · ${s.filesDone} von ${s.files}`
        : failed ? `${failed} ${failed === 1 ? 'Datei' : 'Dateien'} nicht übertragen` : `Fertig · ${s.files} ${s.files === 1 ? 'Datei' : 'Dateien'} übertragen`;
      $('q-stat').textContent = running
        ? `${fmtSize(s.done)} von ${fmtSize(s.total)}` + (uploader.paused ? ' · pausiert' : s.rate ? ` · ${fmtSize(s.rate)}/s · noch ${fmtDuration(s.eta)}` : '')
        : fmtSize(s.total);
      $('q-bar').value = s.total ? s.done / s.total : 1;
      $('q-pause').hidden = !running;
      $('q-pause').textContent = uploader.paused ? 'Fortsetzen' : 'Pause';
      $('upl').classList.toggle('is-done', !running && !failed);

      const order = { uploading: 0, completing: 0, preparing: 1, error: 2, waiting: 3, done: 4 };
      const shown = [...items].sort((a, b) => order[a.state] - order[b.state]).slice(0, 200);
      $('q-list').replaceChildren(...shown.map((item) => {
        const pct = item.file.size ? uploader.bytesDone(item) / item.file.size : 1;
        const dir = item.relPath.includes('/') ? item.relPath.slice(0, item.relPath.lastIndexOf('/')) : '';
        let status = STATE_TEXT[item.state] || '';
        if (item.state === 'uploading') status = `${Math.floor(pct * 100)} %` + (item.resumed ? ' · fortgesetzt' : '');
        return h('li', { class: `qitem qitem--${item.state}` },
          h('div', { class: 'qitem__top' },
            h('span', { class: 'qitem__name', title: item.relPath }, item.name),
            h('span', { class: 'qitem__size' }, fmtSize(item.file.size))),
          h('div', { class: 'qitem__bar' }, h('span', { style: `width:${(pct * 100).toFixed(1)}%` })),
          h('div', { class: 'qitem__meta' },
            h('span', { class: 'muted' }, dir),
            h('span', {},
              item.state === 'error' ? [h('span', { class: 'msg' }, item.error), ' ', h('button', { class: 'linkbtn', onclick: () => uploader.retry(item) }, 'Erneut')] : status,
              item.state !== 'done' && h('button', { class: 'linkbtn qitem__x', 'aria-label': 'Abbrechen', title: 'Abbrechen', onclick: () => uploader.cancel(item) }, '×'))));
      }), ...(items.length > shown.length ? [h('li', { class: 'qitem muted' }, `… und ${items.length - shown.length} weitere`)] : []));
    }

    $('q-pause').addEventListener('click', () => (uploader.paused ? uploader.resume() : uploader.pause()));
    $('btn-pick-files').addEventListener('click', () => $('pick-files').click());
    $('btn-pick-dir').addEventListener('click', () => $('pick-dir').click());
    for (const id of ['pick-files', 'pick-dir']) {
      $(id).addEventListener('change', (ev) => { add(window.Uploader.fromInput(ev.target)); ev.target.value = ''; });
    }

    const drop = $('drop');
    document.addEventListener('dragover', (ev) => {
      if (!ev.dataTransfer.types.includes('Files')) return;
      ev.preventDefault();
      ev.dataTransfer.dropEffect = 'copy';
      drop.hidden = false;
    });
    document.addEventListener('dragleave', (ev) => { if (!ev.relatedTarget) drop.hidden = true; });
    document.addEventListener('drop', async (ev) => {
      ev.preventDefault();
      drop.hidden = true;
      if (!ev.dataTransfer.types.includes('Files')) return;
      try { add(await window.Uploader.fromDataTransfer(ev.dataTransfer)); } catch (e) { toast(e.message); }
    });
  }
})();
