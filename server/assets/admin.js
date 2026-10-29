/*
 * Dateiverwaltung. Ansichten über den Hash:
 *   #/          Wurzel
 *   #/f/<id>    Ordner
 *   #/papierkorb
 *
 * Auswahl wie im Finder: Klick wählt, Cmd/Strg-Klick ergänzt, Shift-Klick
 * wählt einen Bereich. Ziehen auf einen Ordner verschiebt, mit gedrückter
 * Wahltaste (Alt) wird kopiert. Dateien vom Rechner in die Liste ziehen
 * lädt hoch, auf eine Ordnerzeile gezogen in diesen Ordner.
 */
(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const cfg = window.TRANSFER || {};
  const DRAG_TYPE = 'application/x-transfer-ids';

  /* ---------- Hilfen ---------- */

  const api = {
    async req(method, path, body) {
      const res = await fetch(path, {
        method,
        headers: method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf } : {},
        body: method === 'POST' ? JSON.stringify(body || {}) : undefined,
      });
      if (res.status === 401) { location.reload(); throw new Error('Nicht mehr angemeldet'); }
      const data = await res.json().catch(() => ({}));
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
  const fmtDate = (iso) => new Date(iso).toLocaleString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  const fmtDay = (iso) => new Date(iso).toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' });
  function fmtDuration(s) {
    if (s < 90) return `${Math.max(1, Math.round(s))} s`;
    if (s < 5400) return `${Math.round(s / 60)} min`;
    return `${Math.floor(s / 3600)} h ${Math.round((s % 3600) / 60)} min`;
  }

  /* ---------- Toast ---------- */

  let toastTimer = 0;
  function toast(msg, action) {
    const el = $('toast');
    el.replaceChildren(h('span', {}, msg));
    if (action) el.append(h('button', { class: 'linkbtn', onclick: () => { el.hidden = true; action.fn(); } }, action.label));
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, action ? 8000 : 4000);
  }
  const fail = (e) => toast(e.message || String(e));

  /* ---------- Dialoge ---------- */

  const dlg = $('dlg');
  function openDialog(build) {
    return new Promise((resolve) => {
      let done = false;
      const close = (value) => { if (done) return; done = true; dlg.close(); resolve(value); };
      dlg.replaceChildren(...build(close));
      dlg.onclose = () => close(undefined);
      dlg.showModal();
      const first = dlg.querySelector('[autofocus]');
      if (first) first.focus();
      // Wie im Finder: beim Umbenennen den Namen ohne Endung markieren.
      if (first && first.dataset.selectEnd) first.setSelectionRange(0, Number(first.dataset.selectEnd));
    });
  }

  function promptName(title, value = '', okLabel = 'OK') {
    return openDialog((close) => {
      const dot = value.lastIndexOf('.');
      const input = h('input', {
        type: 'text', value, autofocus: true, maxlength: 200, spellcheck: 'false',
        dataset: { selectEnd: String(dot > 0 ? dot : value.length) },
      });
      const form = h('form', { onsubmit: (ev) => { ev.preventDefault(); const v = input.value.trim(); if (v) close(v); } },
        h('h2', {}, title), input,
        h('div', { class: 'dlg__btns' },
          h('button', { type: 'button', class: 'btn btn--ghost', onclick: () => close(undefined) }, 'Abbrechen'),
          h('button', { type: 'submit', class: 'btn' }, okLabel)));
      return [form];
    });
  }

  function confirmDialog(title, text, okLabel, danger = false) {
    return openDialog((close) => [
      h('h2', {}, title), h('p', {}, text),
      h('div', { class: 'dlg__btns' },
        h('button', { class: 'btn btn--ghost', onclick: () => close(false), autofocus: true }, 'Abbrechen'),
        h('button', { class: danger ? 'btn btn--danger-solid' : 'btn', onclick: () => close(true) }, okLabel)),
    ]).then((v) => v === true);
  }

  /** Ordner wählen. Gibt die Ordner-ID zurück (null = Wurzel) oder undefined bei Abbruch. */
  function pickFolder(title, okLabel, excludeIds) {
    return openDialog((close) => {
      let current = state.folderId;
      const crumbs = h('div', { class: 'crumbs crumbs--small' });
      const list = h('div', { class: 'picker' });
      async function show(id) {
        current = id;
        list.replaceChildren(h('p', { class: 'hint' }, 'Lade …'));
        try {
          const r = await api.get(`/admin/api/folders?id=${id ?? ''}`);
          crumbs.replaceChildren(...crumbNodes(r.path, (fid) => show(fid)));
          const rows = r.items.map((f) => h('button', {
            type: 'button', class: 'picker__row', disabled: excludeIds.has(f.id),
            onclick: () => show(f.id),
          }, f.name));
          list.replaceChildren(...(rows.length ? rows : [h('p', { class: 'hint' }, 'Keine Unterordner')]));
        } catch (e) {
          list.replaceChildren(h('p', { class: 'msg' }, e.message));
        }
      }
      show(current);
      return [
        h('h2', {}, title), crumbs, list,
        h('div', { class: 'dlg__btns' },
          h('button', { class: 'btn btn--ghost', onclick: () => close(undefined) }, 'Abbrechen'),
          h('button', { class: 'btn', autofocus: true, onclick: () => close(current) }, okLabel)),
      ];
    });
  }

  /* ---------- Zustand und Laden ---------- */

  const state = {
    view: 'files', folderId: null, path: [], items: [], sel: new Set(), anchor: null,
    trash: [], trashDays: 30, openUploads: [],
  };

  function parseHash() {
    const hash = location.hash.replace(/^#/, '') || '/';
    if (hash === '/papierkorb') return { view: 'trash', folderId: null };
    const m = hash.match(/^\/f\/(\d+)$/);
    return { view: 'files', folderId: m ? Number(m[1]) : null };
  }

  // Nach Uploads und Aktionen laden oft zwei Anfragen kurz hintereinander.
  // Kommt die ältere Antwort zuletzt an, darf sie den neueren Stand nicht überschreiben.
  let loadSeq = 0;

  async function load(keepSelection = false) {
    const seq = ++loadSeq;
    const { view, folderId } = parseHash();
    const changed = view !== state.view || folderId !== state.folderId;
    state.view = view;
    state.folderId = folderId;
    if (changed || !keepSelection) { state.sel.clear(); state.anchor = null; }
    try {
      if (view === 'trash') {
        const r = await api.get('/admin/api/trash');
        if (seq !== loadSeq) return;
        state.trash = r.items;
        state.trashDays = r.days;
      } else {
        const r = await api.get(`/admin/api/folder?id=${folderId ?? ''}`);
        if (seq !== loadSeq) return;
        state.path = r.path;
        state.items = r.items;
      }
      const ids = new Set(currentItems().map((i) => i.id));
      for (const id of [...state.sel]) if (!ids.has(id)) state.sel.delete(id);
    } catch (e) {
      if (seq !== loadSeq) return;
      if (view === 'files' && folderId !== null) { location.hash = '#/'; return; }
      fail(e);
    }
    render();
  }

  async function loadOpenUploads() {
    try {
      state.openUploads = (await api.get('/admin/api/uploads')).uploads;
    } catch { state.openUploads = []; }
    renderOpenUploads();
  }

  const currentItems = () => (state.view === 'trash' ? state.trash : state.items);
  const selectedItems = () => currentItems().filter((i) => state.sel.has(i.id));

  /* ---------- Darstellung ---------- */

  function crumbNodes(path, onPick) {
    const nodes = [h('button', { class: 'crumb', type: 'button', dataset: { folder: '' }, onclick: () => onPick(null) }, 'Dateien')];
    for (const p of path) {
      nodes.push(h('span', { class: 'crumb__sep' }, '/'));
      nodes.push(h('button', { class: 'crumb', type: 'button', dataset: { folder: String(p.id) }, onclick: () => onPick(p.id) }, p.name));
    }
    return nodes;
  }

  function render() {
    document.querySelectorAll('[data-nav]').forEach((a) => a.classList.toggle('is-active', a.dataset.nav === state.view));
    $('actions-files').hidden = state.view !== 'files';
    $('actions-trash').hidden = state.view !== 'trash';
    if (state.view === 'trash') {
      $('crumbs').replaceChildren(h('span', { class: 'crumb crumb--static' }, 'Papierkorb'));
      renderTrash();
    } else {
      $('crumbs').replaceChildren(...crumbNodes(state.path, (id) => go(id)));
      renderFiles();
    }
    renderSelbar();
    renderOpenUploads();
  }

  function go(folderId) {
    location.hash = folderId === null ? '#/' : `#/f/${folderId}`;
  }

  function rowClass(item) {
    return ['row', state.sel.has(item.id) && 'is-selected', item.kind === 'folder' && 'row--folder'].filter(Boolean).join(' ');
  }

  function nameCell(item, clickable) {
    if (item.kind === 'folder') {
      return clickable
        ? h('button', { class: 'name name--folder', type: 'button', dataset: { open: String(item.id) } }, item.name, h('span', { class: 'name__slash' }, '/'))
        : h('span', { class: 'name name--folder' }, item.name, h('span', { class: 'name__slash' }, '/'));
    }
    return h('span', { class: 'name' }, item.name);
  }

  function sizeCell(item) {
    if (item.kind !== 'folder') return fmtSize(item.size);
    return item.files ? `${fmtSize(item.size)} · ${item.files} ${item.files === 1 ? 'Datei' : 'Dateien'}` : 'leer';
  }

  function renderFiles() {
    const list = $('list');
    const head = h('div', { class: 'row row--head' },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', 'aria-label': 'Alle auswählen', id: 'check-all',
        checked: state.items.length > 0 && state.sel.size === state.items.length })),
      h('span', {}, 'Name'), h('span', { class: 'c-size' }, 'Größe'), h('span', { class: 'c-date' }, 'Geändert'));
    const rows = state.items.map((item) => h('div', {
      class: rowClass(item), draggable: 'true', dataset: { id: String(item.id), kind: item.kind },
    },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', checked: state.sel.has(item.id), 'aria-label': `${item.name} auswählen` })),
      h('span', { class: 'c-name' }, nameCell(item, true)),
      h('span', { class: 'c-size' }, sizeCell(item)),
      h('span', { class: 'c-date' }, fmtDate(item.updated))));
    list.replaceChildren(head, ...rows);
    $('hint').textContent = state.items.length
      ? 'Ziehen auf einen Ordner verschiebt, mit gedrückter Wahltaste (⌥) wird kopiert.'
      : 'Leer. Dateien oder Ordner vom Rechner hierher ziehen.';
  }

  function renderTrash() {
    const list = $('list');
    const head = h('div', { class: 'row row--head row--trash' },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', id: 'check-all', 'aria-label': 'Alle auswählen',
        checked: state.trash.length > 0 && state.sel.size === state.trash.length })),
      h('span', {}, 'Name'), h('span', { class: 'c-from' }, 'Ursprung'), h('span', { class: 'c-size' }, 'Größe'), h('span', { class: 'c-date' }, 'Gelöscht'));
    const rows = state.trash.map((item) => h('div', { class: rowClass(item) + ' row--trash', dataset: { id: String(item.id), kind: item.kind } },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', checked: state.sel.has(item.id), 'aria-label': `${item.name} auswählen` })),
      h('span', { class: 'c-name' }, nameCell(item, false)),
      h('span', { class: 'c-from' }, item.from || 'Dateien'),
      h('span', { class: 'c-size' }, sizeCell(item)),
      h('span', { class: 'c-date', title: `wird am ${fmtDay(item.purgeAt)} endgültig gelöscht` }, fmtDate(item.trashed))));
    list.replaceChildren(head, ...rows);
    $('btn-empty-trash').disabled = !state.trash.length;
    $('hint').textContent = state.trash.length
      ? `Gelöschtes bleibt ${state.trashDays} Tage hier und wird dann endgültig entfernt, auch bei Bunny.`
      : 'Der Papierkorb ist leer.';
  }

  function renderSelbar() {
    const sel = selectedItems();
    $('selbar').hidden = !sel.length;
    if (!sel.length) return;
    const files = sel.filter((i) => i.kind === 'file');
    $('sel-count').textContent = `${sel.length} ausgewählt`;
    const b = (label, fn, cls = 'linkbtn') => h('button', { class: cls, type: 'button', onclick: fn }, label);
    const actions = state.view === 'trash'
      ? [b('Wiederherstellen', restoreSelected), b('Endgültig löschen', purgeSelected, 'linkbtn linkbtn--danger')]
      : [
        files.length === sel.length && b(files.length > 1 ? `Herunterladen (${files.length})` : 'Herunterladen', () => download(files)),
        sel.length === 1 && b('Umbenennen', () => rename(sel[0])),
        b('Kopieren nach …', () => transfer('copy')),
        b('Verschieben nach …', () => transfer('move')),
        b('In den Papierkorb', trashSelected, 'linkbtn linkbtn--danger'),
      ];
    $('sel-actions').replaceChildren(...actions.filter(Boolean));
  }

  function renderOpenUploads() {
    const box = $('open-uploads');
    const local = new Set(uploader.items.filter((i) => i.server).map((i) => i.server.id));
    const open = state.openUploads.filter((u) => !local.has(u.id));
    box.hidden = state.view !== 'files' || !open.length;
    if (box.hidden) return;
    box.replaceChildren(
      h('p', {}, h('strong', {}, open.length === 1 ? 'Ein Upload ist unterbrochen. ' : `${open.length} Uploads sind unterbrochen. `),
        'Zum Fortsetzen dieselbe Datei (bzw. denselben Ordner) wieder in denselben Zielordner ziehen. Bereits übertragene Stücke werden übersprungen.'),
      h('ul', {}, open.map((u) => h('li', {},
        h('span', { class: 'name' }, u.relPath), ' ',
        h('span', { class: 'muted' }, `${fmtSize(u.size)} · in ${u.folder || 'Dateien'}`), ' ',
        h('button', { class: 'linkbtn', onclick: () => discardOpenUpload(u) }, 'Verwerfen')))));
  }

  /* ---------- Auswahl ---------- */

  function selectClick(id, ev) {
    const ids = currentItems().map((i) => i.id);
    if (ev.shiftKey && state.anchor !== null && ids.includes(state.anchor)) {
      const [a, b] = [ids.indexOf(state.anchor), ids.indexOf(id)].sort((x, y) => x - y);
      if (!(ev.metaKey || ev.ctrlKey)) state.sel.clear();
      ids.slice(a, b + 1).forEach((i) => state.sel.add(i));
    } else if (ev.metaKey || ev.ctrlKey) {
      state.sel.has(id) ? state.sel.delete(id) : state.sel.add(id);
      state.anchor = id;
    } else {
      state.sel.clear();
      state.sel.add(id);
      state.anchor = id;
    }
    render();
  }

  function toggle(id) {
    state.sel.has(id) ? state.sel.delete(id) : state.sel.add(id);
    state.anchor = id;
    render();
  }

  /* ---------- Aktionen ---------- */

  async function newFolder() {
    const name = await promptName('Neuer Ordner', '', 'Anlegen');
    if (!name) return;
    try {
      await api.post('/admin/api/folders', { parentId: state.folderId, name });
      await load(true);
    } catch (e) { fail(e); }
  }

  async function rename(item) {
    const name = await promptName('Umbenennen', item.name, 'Umbenennen');
    if (!name || name === item.name) return;
    try {
      await api.post('/admin/api/rename', { id: item.id, name });
      await load(true);
    } catch (e) { fail(e); }
  }

  async function transfer(mode, ids = [...state.sel], target) {
    if (target === undefined) {
      const exclude = new Set(selectedItems().filter((i) => i.kind === 'folder').map((i) => i.id));
      target = await pickFolder(mode === 'copy' ? 'Kopieren nach' : 'Verschieben nach', mode === 'copy' ? 'Hierher kopieren' : 'Hierher verschieben', exclude);
      if (target === undefined) return;
    }
    try {
      const r = await api.post(`/admin/api/${mode}`, { ids, targetId: target });
      if (mode === 'copy') toast(`${r.copied} ${r.copied === 1 ? 'Eintrag' : 'Einträge'} kopiert`);
      else if (r.moved) toast(`${r.moved} verschoben`);
      await load(mode === 'copy');
    } catch (e) { fail(e); }
  }

  async function trashSelected() {
    const ids = [...state.sel];
    if (!ids.length) return;
    try {
      await api.post('/admin/api/trash', { ids });
      toast(`${ids.length} in den Papierkorb gelegt`, {
        label: 'Rückgängig',
        fn: async () => {
          try { await api.post('/admin/api/restore', { ids }); await load(); } catch (e) { fail(e); }
        },
      });
      await load();
    } catch (e) { fail(e); }
  }

  async function restoreSelected() {
    try {
      const r = await api.post('/admin/api/restore', { ids: [...state.sel] });
      toast(`${r.restored} wiederhergestellt`);
      await load();
    } catch (e) { fail(e); }
  }

  async function purgeSelected() {
    const n = state.sel.size;
    if (!await confirmDialog('Endgültig löschen?', `${n} ${n === 1 ? 'Eintrag wird' : 'Einträge werden'} samt Inhalt endgültig gelöscht, auch bei Bunny. Das lässt sich nicht rückgängig machen.`, 'Endgültig löschen', true)) return;
    try {
      await api.post('/admin/api/purge', { ids: [...state.sel] });
      await load();
    } catch (e) { fail(e); }
  }

  async function emptyTrash() {
    if (!await confirmDialog('Papierkorb leeren?', 'Alles im Papierkorb wird endgültig gelöscht, auch bei Bunny. Das lässt sich nicht rückgängig machen.', 'Papierkorb leeren', true)) return;
    try {
      await api.post('/admin/api/purge', { all: true });
      await load();
    } catch (e) { fail(e); }
  }

  /** Mehrere Downloads über unsichtbare iframes. Ein Link nach dem anderen würde den vorigen abbrechen. */
  async function download(files) {
    for (const f of files) {
      try {
        const { url } = await api.post('/admin/api/download', { id: f.id });
        const frame = h('iframe', { src: url, hidden: true });
        document.body.append(frame);
        setTimeout(() => frame.remove(), 60000);
        await new Promise((r) => setTimeout(r, 700));
      } catch (e) { fail(e); }
    }
  }

  async function discardOpenUpload(u) {
    if (!await confirmDialog('Upload verwerfen?', `Die bereits übertragenen Teile von „${u.relPath}“ werden bei Bunny gelöscht.`, 'Verwerfen', true)) return;
    try {
      await api.post(`/admin/api/uploads/${u.id}/abort`);
      await loadOpenUploads();
    } catch (e) { fail(e); }
  }

  /* ---------- Uploads ---------- */

  let reloadTimer = 0;
  const uploader = new window.Uploader.Uploader(api, {
    onChange: renderQueue,
    onFileDone: () => {
      clearTimeout(reloadTimer);
      reloadTimer = setTimeout(() => {
        if (state.view === 'files' && !dlg.open) load(true);
        if (!uploader.active()) loadOpenUploads();
      }, 600);
    },
  });

  function startUpload(entries, folderId, folderLabel) {
    if (!entries.length) return;
    const skipped = uploader.add(entries, folderId, folderLabel);
    if (skipped) toast(`${skipped} Systemdatei${skipped === 1 ? '' : 'en'} (.DS_Store, ._ usw.) übersprungen`);
    $('queue').classList.remove('is-collapsed');
  }

  const STATE_TEXT = { waiting: 'Wartet', preparing: 'Wird vorbereitet', completing: 'Wird abgeschlossen', done: 'Fertig' };

  function renderQueue() {
    const q = $('queue');
    const items = uploader.items;
    q.hidden = !items.length;
    if (!items.length) return;
    const s = uploader.stats();
    const running = uploader.active();
    $('q-title').textContent = running ? `Uploads · ${s.filesDone} von ${s.files}` : `Uploads fertig · ${s.filesDone} von ${s.files}`;
    $('q-stat').textContent = running
      ? `${fmtSize(s.done)} von ${fmtSize(s.total)}` + (uploader.paused ? ' · pausiert' : s.rate ? ` · ${fmtSize(s.rate)}/s · noch ${fmtDuration(s.eta)}` : '')
      : fmtSize(s.total);
    $('q-bar').value = s.total ? s.done / s.total : 1;
    $('q-pause').hidden = !running;
    $('q-pause').textContent = uploader.paused ? 'Fortsetzen' : 'Pause';
    $('q-clear').hidden = !items.some((i) => i.state === 'done');

    // Laufende und fehlerhafte zuerst, höchstens 150 Zeilen.
    const order = { uploading: 0, completing: 0, preparing: 1, error: 2, waiting: 3, done: 4 };
    const shown = [...items].sort((a, b) => order[a.state] - order[b.state]).slice(0, 150);
    $('q-list').replaceChildren(...shown.map((item) => {
      const pct = item.file.size ? uploader.bytesDone(item) / item.file.size : 1;
      const dir = item.relPath.includes('/') ? item.relPath.slice(0, item.relPath.lastIndexOf('/')) : '';
      const where = [item.folderLabel, dir].filter(Boolean).join(' / ');
      let status = STATE_TEXT[item.state] || '';
      if (item.state === 'uploading') status = `${Math.floor(pct * 100)} %` + (item.resumed ? ' · fortgesetzt' : '');
      if (item.state === 'done' && item.finalName !== item.name) status = `Fertig als „${item.finalName}“`;
      return h('li', { class: `qitem qitem--${item.state}` },
        h('div', { class: 'qitem__top' },
          h('span', { class: 'qitem__name', title: item.relPath }, item.name),
          h('span', { class: 'qitem__size' }, fmtSize(item.file.size))),
        h('div', { class: 'qitem__bar' }, h('span', { style: `width:${(pct * 100).toFixed(1)}%` })),
        h('div', { class: 'qitem__meta' },
          h('span', { class: 'muted' }, where || 'Dateien'),
          h('span', {},
            item.state === 'error' ? [h('span', { class: 'msg' }, item.error), ' ', h('button', { class: 'linkbtn', onclick: () => uploader.retry(item) }, 'Erneut')] : status,
            item.state !== 'done' && h('button', { class: 'linkbtn qitem__x', 'aria-label': 'Abbrechen', title: 'Abbrechen', onclick: () => uploader.cancel(item) }, '×'))));
    }), ...(items.length > shown.length ? [h('li', { class: 'qitem muted' }, `… und ${items.length - shown.length} weitere`)] : []));
  }

  $('q-pause').addEventListener('click', () => (uploader.paused ? uploader.resume() : uploader.pause()));
  $('q-clear').addEventListener('click', () => uploader.clearDone());
  $('q-toggle').addEventListener('click', () => {
    const c = $('queue').classList.toggle('is-collapsed');
    $('q-toggle').textContent = c ? '+' : '–';
  });

  /* ---------- Drag & Drop ---------- */

  const list = $('list');
  const drop = $('drop');
  let dragIds = null;
  let dropTarget = null;

  const folderRowAt = (el) => el && el.closest && el.closest('.row--folder[data-id], .crumb[data-folder]');
  const targetId = (el) => (el.classList.contains('crumb') ? (el.dataset.folder === '' ? null : Number(el.dataset.folder)) : Number(el.dataset.id));
  const targetName = (el) => (el.classList.contains('crumb') ? el.textContent : el.querySelector('.name').firstChild.textContent);
  const currentName = () => (state.path.length ? state.path[state.path.length - 1].name : 'Dateien');

  function setDropTarget(el) {
    if (dropTarget === el) return;
    if (dropTarget) dropTarget.classList.remove('is-drop');
    dropTarget = el;
    if (el) el.classList.add('is-drop');
  }

  list.addEventListener('dragstart', (ev) => {
    const row = ev.target.closest('.row[data-id]');
    if (!row || state.view !== 'files') return;
    const id = Number(row.dataset.id);
    if (!state.sel.has(id)) { state.sel.clear(); state.sel.add(id); state.anchor = id; render(); }
    dragIds = [...state.sel];
    ev.dataTransfer.setData(DRAG_TYPE, JSON.stringify(dragIds));
    ev.dataTransfer.effectAllowed = 'copyMove';
    const n = dragIds.length;
    const ghost = h('div', { class: 'drag-ghost' }, n === 1 ? selectedItems()[0].name : `${n} Einträge`);
    document.body.append(ghost);
    ev.dataTransfer.setDragImage(ghost, 12, 12);
    setTimeout(() => ghost.remove(), 0);
  });
  list.addEventListener('dragend', () => { dragIds = null; setDropTarget(null); });

  document.addEventListener('dragover', (ev) => {
    if (state.view !== 'files') return;
    const isFiles = ev.dataTransfer.types.includes('Files') && !dragIds;
    if (!isFiles && !dragIds) return;
    const row = folderRowAt(ev.target);
    const valid = row && !(dragIds && dragIds.includes(targetId(row)));
    ev.preventDefault();
    if (dragIds) {
      setDropTarget(valid ? row : null);
      ev.dataTransfer.dropEffect = valid ? (ev.altKey ? 'copy' : 'move') : 'none';
    } else {
      setDropTarget(valid ? row : null);
      ev.dataTransfer.dropEffect = 'copy';
      drop.hidden = false;
      $('drop-text').textContent = `Loslassen zum Hochladen nach „${valid ? targetName(row) : currentName()}“`;
    }
  });
  document.addEventListener('dragleave', (ev) => {
    if (!ev.relatedTarget) { drop.hidden = true; setDropTarget(null); }
  });
  document.addEventListener('drop', async (ev) => {
    if (state.view !== 'files') return;
    ev.preventDefault();
    drop.hidden = true;
    const row = folderRowAt(ev.target);
    const valid = row && !(dragIds && dragIds.includes(targetId(row)));
    setDropTarget(null);
    if (dragIds) {
      const ids = dragIds;
      dragIds = null;
      if (valid && targetId(row) !== state.folderId) await transfer(ev.altKey ? 'copy' : 'move', ids, targetId(row));
      return;
    }
    if (!ev.dataTransfer.types.includes('Files')) return;
    const folderId = valid ? targetId(row) : state.folderId;
    const label = valid ? [...state.path.map((p) => p.name), targetName(row)].join(' / ') : state.path.map((p) => p.name).join(' / ');
    try {
      startUpload(await window.Uploader.fromDataTransfer(ev.dataTransfer), folderId, label);
    } catch (e) { fail(e); }
  });

  /* ---------- Klicks und Tastatur ---------- */

  list.addEventListener('click', (ev) => {
    if (ev.target.id === 'check-all') {
      const all = currentItems().map((i) => i.id);
      state.sel = ev.target.checked ? new Set(all) : new Set();
      render();
      return;
    }
    const row = ev.target.closest('.row[data-id]');
    if (!row) return;
    const id = Number(row.dataset.id);
    if (ev.target.matches('input[type=checkbox]')) { toggle(id); return; }
    if (ev.target.closest('[data-open]')) { go(id); return; }
    selectClick(id, ev);
  });

  list.addEventListener('dblclick', (ev) => {
    const row = ev.target.closest('.row[data-id]');
    if (!row || state.view !== 'files') return;
    const item = state.items.find((i) => i.id === Number(row.dataset.id));
    if (item.kind === 'folder') go(item.id);
    else download([item]);
  });

  document.addEventListener('keydown', (ev) => {
    if (dlg.open || ev.target.matches('input, textarea')) return;
    const mod = ev.metaKey || ev.ctrlKey;
    if (mod && ev.key.toLowerCase() === 'a') {
      ev.preventDefault();
      state.sel = new Set(currentItems().map((i) => i.id));
      render();
    } else if (ev.key === 'Escape' && state.sel.size) {
      state.sel.clear();
      render();
    } else if ((ev.key === 'Backspace' || ev.key === 'Delete') && state.sel.size && state.view === 'files') {
      ev.preventDefault();
      trashSelected();
    } else if (ev.key === 'Enter' && state.sel.size === 1 && state.view === 'files') {
      const item = selectedItems()[0];
      if (item.kind === 'folder') go(item.id);
      else rename(item);
    }
  });

  $('sel-clear').addEventListener('click', () => { state.sel.clear(); render(); });
  $('btn-newfolder').addEventListener('click', newFolder);
  $('btn-empty-trash').addEventListener('click', emptyTrash);
  $('btn-pick-files').addEventListener('click', () => $('pick-files').click());
  $('btn-pick-dir').addEventListener('click', () => $('pick-dir').click());
  for (const id of ['pick-files', 'pick-dir']) {
    $(id).addEventListener('change', (ev) => {
      startUpload(window.Uploader.fromInput(ev.target), state.folderId, state.path.map((p) => p.name).join(' / '));
      ev.target.value = '';
    });
  }
  $('logout').addEventListener('click', async () => {
    if (uploader.active() && !await confirmDialog('Abmelden?', 'Es laufen noch Uploads. Sie werden unterbrochen und lassen sich später fortsetzen.', 'Abmelden')) return;
    try { await api.post('/admin/logout'); } finally { location.reload(); }
  });

  window.addEventListener('hashchange', () => load());
  load();
  loadOpenUploads();
})();
