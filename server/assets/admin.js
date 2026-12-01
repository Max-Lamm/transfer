/*
 * Dateiverwaltung. Ansichten über den Hash:
 *   #/          Wurzel
 *   #/f/<id>    Ordner
 *   #/links       Links zum Herunterladen und Upload-Links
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
  // Startdaten als JSON-Block in der Seite, Inline-Scripts verbietet die CSP.
  const cfg = JSON.parse(document.getElementById('boot')?.textContent || '{}');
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
      // Über das CSSOM, ein style-Attribut blockiert die CSP (style-src 'self').
      else if (k === 'style') el.style.cssText = v;
      else el.setAttribute(k, v === true ? '' : v);
    }
    for (const c of children.flat()) if (c != null && c !== false) el.append(c);
    return el;
  }

  /* Symbole: Strichzeichnungen in Textfarbe, 24er-Raster. */
  const ICONS = {
    open: '<path d="M3 6.5A1.5 1.5 0 0 1 4.5 5H9l2 2h8.5A1.5 1.5 0 0 1 21 8.5v9a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 17.5z"/>',
    download: '<path d="M12 4v11"/><path d="M7.5 10.5 12 15l4.5-4.5"/><path d="M5 20h14"/>',
    rename: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
    copy: '<rect x="8.5" y="8.5" width="11.5" height="11.5" rx="1.5"/><path d="M15.5 8.5V5.5A1.5 1.5 0 0 0 14 4H5.5A1.5 1.5 0 0 0 4 5.5V14a1.5 1.5 0 0 0 1.5 1.5h3"/>',
    move: '<path d="M13.5 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5v-11z"/><path d="M13.5 3v5.5H19"/><path d="M8.5 14.5h7"/><path d="m13 12 2.5 2.5L13 17"/>',
    trash: '<path d="M4 7h16"/><path d="M9.5 7V4.5h5V7"/><path d="m6 7 1 13h10l1-13"/><path d="M10 11v5.5M14 11v5.5"/>',
    restore: '<path d="M4.5 12a7.5 7.5 0 1 0 2.2-5.3"/><path d="M4.5 4v4.5H9"/>',
    purge: '<path d="M4 7h16"/><path d="M9.5 7V4.5h5V7"/><path d="m6 7 1 13h10l1-13"/><path d="m9.5 11.5 5 5M14.5 11.5l-5 5"/>',
    more: '<circle cx="5.5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="18.5" cy="12" r="1.2"/>',
    share: '<path d="M10 14a4 4 0 0 0 5.7 0l3.1-3.1a4 4 0 0 0-5.7-5.7L11.6 6.7"/><path d="M14 10a4 4 0 0 0-5.7 0l-3.1 3.1a4 4 0 0 0 5.7 5.7l1.5-1.5"/>',
    request: '<path d="M4 13.5h4.5l1.5 2.5h4l1.5-2.5H20"/><path d="M4 13.5 6.5 5h11l2.5 8.5V19a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1z"/><path d="M12 12V7.5M9.8 9.7 12 7.5l2.2 2.2"/>',
    external: '<path d="M14 4h6v6"/><path d="M20 4l-9 9"/><path d="M18 14v4.5a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 4 18.5v-11A1.5 1.5 0 0 1 5.5 6H10"/>',
    pause: '<rect x="7" y="5.5" width="3" height="13" rx="0.8"/><rect x="14" y="5.5" width="3" height="13" rx="0.8"/>',
    play: '<path d="M8 5.5v13l10.5-6.5z"/>',
    lock: '<rect x="5" y="10.5" width="14" height="9.5" rx="1.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/>',
    list: '<path d="M4 6h16M4 12h16M4 18h16"/>',
    grid: '<rect x="4" y="4" width="7" height="7" rx="1"/><rect x="13" y="4" width="7" height="7" rx="1"/><rect x="4" y="13" width="7" height="7" rx="1"/><rect x="13" y="13" width="7" height="7" rx="1"/>',
    video: '<rect x="3" y="6" width="13" height="12" rx="1.5"/><path d="m16 10.5 5-3v9l-5-3"/>',
    image: '<rect x="3.5" y="4.5" width="17" height="15" rx="1.5"/><circle cx="9" cy="10" r="1.6"/><path d="m4 18 5.5-5.5 4 4 2.5-2.5 4.5 4.5"/>',
    audio: '<path d="M9 18V6l10-2v12"/><circle cx="6.5" cy="18" r="2.5"/><circle cx="16.5" cy="16" r="2.5"/>',
    file: '<path d="M13.5 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5v-11z"/><path d="M13.5 3v5.5H19"/>',
  };
  function icon(name) {
    const el = h('span', { class: 'icon', 'aria-hidden': 'true' });
    el.innerHTML = `<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">${ICONS[name]}</svg>`;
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

  /** Art einer Datei nach Endung, für das Symbol ohne Vorschau. */
  function fileKind(item) {
    if (item.kind === 'folder') return 'open';
    if (/\.(mp4|m4v|mov|mxf|braw|r3d|ari|webm|mkv|avi|mts|m2ts|crm|3gp)$/i.test(item.name)) return 'video';
    if (/\.(jpe?g|png|webp|gif|heic|heif|avif|tiff?|bmp|dng|cr[23]|nef|arw|raf|psd)$/i.test(item.name)) return 'image';
    if (/\.(wav|mp3|aiff?|m4a|flac|ogg|bwf)$/i.test(item.name)) return 'audio';
    return 'file';
  }
  const fmtClock = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;

  /** Bildfläche einer Kachel: Vorschau oder Symbol, bei Videos die Länge. */
  function thumbCell(item) {
    const cell = h('span', { class: 'c-thumb' });
    if (item.thumb) cell.append(h('img', { src: item.thumb, alt: '', loading: 'lazy', draggable: 'false' }));
    else cell.append(icon(fileKind(item)));
    if (item.duration) cell.append(h('span', { class: 'c-thumb__badge' }, fmtClock(item.duration)));
    return cell;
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
    trash: [], trashDays: 30, openUploads: [], links: { shares: [], requests: [] },
    layout: readLayout(),
  };

  function readLayout() {
    try { return localStorage.getItem('transfer-layout') === 'grid' ? 'grid' : 'list'; } catch { return 'list'; }
  }
  function setLayout(layout) {
    state.layout = layout;
    try { localStorage.setItem('transfer-layout', layout); } catch { /* nur Komfort */ }
    render();
  }

  function parseHash() {
    const hash = location.hash.replace(/^#/, '') || '/';
    if (hash === '/papierkorb') return { view: 'trash', folderId: null };
    if (hash === '/links') return { view: 'links', folderId: null };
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
      } else if (view === 'links') {
        const r = await api.get('/admin/api/links');
        if (seq !== loadSeq) return;
        state.links = r;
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

  const currentItems = () => (state.view === 'trash' ? state.trash : state.view === 'links' ? [] : state.items);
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
    $('btn-request').hidden = state.folderId === null;
    $('selbar').hidden = state.view === 'links';
    if (state.view === 'links') {
      $('crumbs').replaceChildren(h('span', { class: 'crumb crumb--static' }, 'Links'));
      renderLinks();
    } else if (state.view === 'trash') {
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

  /** Kleine Markierung hinter dem Namen: geteilt bzw. Upload-Link aktiv. */
  function linkMarks(item) {
    const marks = [];
    if (item.shared) marks.push(h('a', { class: 'mark', href: '#/links', title: 'Geteilt', 'aria-label': 'Geteilt' }, icon('share')));
    if (item.request) marks.push(h('a', { class: 'mark', href: '#/links', title: 'Upload-Link aktiv', 'aria-label': 'Upload-Link aktiv' }, icon('request')));
    return marks.length ? h('span', { class: 'marks' }, ...marks) : null;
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
      h('span', {}, 'Name'), h('span', { class: 'c-size' }, 'Größe'), h('span', { class: 'c-date' }, 'Geändert'), h('span', { class: 'c-actions' }));
    list.classList.toggle('is-grid', state.layout === 'grid');
    const rows = state.items.map((item) => h('div', {
      class: rowClass(item), draggable: 'true', dataset: { id: String(item.id), kind: item.kind },
    },
      thumbCell(item),
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', checked: state.sel.has(item.id), 'aria-label': `${item.name} auswählen` })),
      h('span', { class: 'c-name' }, nameCell(item, true), linkMarks(item)),
      h('span', { class: 'c-size' }, sizeCell(item)),
      h('span', { class: 'c-date' }, fmtDate(item.updated)),
      rowActions(item)));
    list.replaceChildren(head, ...rows);
    $('hint').textContent = state.items.length
      ? 'Ziehen auf einen Ordner verschiebt, mit gedrückter Wahltaste (⌥) wird kopiert. Rechtsklick zeigt alle Aktionen.'
      : 'Leer. Dateien oder Ordner vom Rechner hierher ziehen.';
  }

  function renderTrash() {
    const list = $('list');
    list.classList.remove('is-grid');
    const head = h('div', { class: 'row row--head row--trash' },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', id: 'check-all', 'aria-label': 'Alle auswählen',
        checked: state.trash.length > 0 && state.sel.size === state.trash.length })),
      h('span', {}, 'Name'), h('span', { class: 'c-from' }, 'Ursprung'), h('span', { class: 'c-size' }, 'Größe'), h('span', { class: 'c-date' }, 'Gelöscht'), h('span', { class: 'c-actions' }));
    const rows = state.trash.map((item) => h('div', { class: rowClass(item) + ' row--trash', dataset: { id: String(item.id), kind: item.kind } },
      h('span', { class: 'c-check' }, h('input', { type: 'checkbox', checked: state.sel.has(item.id), 'aria-label': `${item.name} auswählen` })),
      h('span', { class: 'c-name' }, nameCell(item, false)),
      h('span', { class: 'c-from' }, item.from || 'Dateien'),
      h('span', { class: 'c-size' }, sizeCell(item)),
      h('span', { class: 'c-date', title: `wird am ${fmtDay(item.purgeAt)} endgültig gelöscht` }, fmtDate(item.trashed)),
      rowActions(item)));
    list.replaceChildren(head, ...rows);
    $('btn-empty-trash').disabled = !state.trash.length;
    $('hint').textContent = state.trash.length
      ? `Gelöschtes bleibt ${state.trashDays} Tage hier und wird dann endgültig entfernt, auch bei Bunny.`
      : 'Der Papierkorb ist leer.';
  }

  /**
   * Aktionen für eine Menge von Einträgen. Dieselbe Liste speist die
   * Auswahlleiste, die Symbole an der Zeile und das Kontextmenü.
   * menuOnly: nur im Kontextmenü, nicht als Symbol.
   */
  function actionsFor(items) {
    if (!items.length) return [];
    const ids = items.map((i) => i.id);
    if (state.view === 'trash') {
      return [
        { key: 'restore', label: 'Wiederherstellen', fn: () => restoreIds(ids) },
        { key: 'purge', label: 'Endgültig löschen', danger: true, fn: () => purgeIds(ids) },
      ];
    }
    const files = items.filter((i) => i.kind === 'file');
    const single = items.length === 1 ? items[0] : null;
    return [
      single && single.kind === 'folder' && { key: 'open', label: 'Öffnen', menuOnly: true, fn: () => go(single.id) },
      files.length === items.length && { key: 'download', label: files.length > 1 ? `Herunterladen (${files.length})` : 'Herunterladen', fn: () => download(files) },
      { key: 'share', label: 'Teilen …', fn: () => createShare(items) },
      single && single.kind === 'folder' && { key: 'request', label: 'Upload-Link …', menuOnly: true, fn: () => createRequest(single) },
      single && { key: 'rename', label: 'Umbenennen', fn: () => rename(single) },
      { key: 'copy', label: 'Kopieren nach …', fn: () => transfer('copy', ids) },
      { key: 'move', label: 'Verschieben nach …', fn: () => transfer('move', ids) },
      { key: 'trash', label: 'In den Papierkorb', danger: true, fn: () => trashIds(ids) },
    ].filter(Boolean);
  }

  function iconButton(a, extraClass = '') {
    return h('button', {
      class: `ibtn ${a.danger ? 'ibtn--danger' : ''} ${extraClass}`.trim(), type: 'button',
      'aria-label': a.label, dataset: { action: a.key, tip: a.label },
      onclick: (ev) => { ev.stopPropagation(); a.fn(); },
    }, icon(a.key));
  }

  /** Symbole am Zeilenende. Schmal oder ohne Maus bleibt nur „mehr“, das das Kontextmenü öffnet. */
  function rowActions(item) {
    const acts = actionsFor([item]).filter((a) => !a.menuOnly);
    const more = h('button', {
      class: 'ibtn ibtn--more', type: 'button', 'aria-label': 'Aktionen', dataset: { tip: 'Aktionen' },
      onclick: (ev) => {
        ev.stopPropagation();
        selectOnly(item.id);
        const r = ev.currentTarget.getBoundingClientRect();
        openMenu(r.right, r.bottom + 4, [item], true);
      },
    }, icon('more'));
    return h('span', { class: 'c-actions' }, ...acts.map((a) => iconButton(a)), more);
  }

  /**
   * Die Leiste bleibt immer stehen, ohne Auswahl mit einer Zusammenfassung.
   * Würde sie erst mit der Auswahl erscheinen, rutschte die Liste nach unten,
   * mitten im Ziehen auch das Ziel unter dem Mauszeiger weg.
   */
  function renderSelbar() {
    const sel = selectedItems();
    const items = currentItems();
    $('selbar').classList.toggle('is-empty', !sel.length);
    $('sel-clear').hidden = !sel.length;
    $('layout').hidden = state.view !== 'files';
    for (const b of $('layout').querySelectorAll('button')) b.classList.toggle('is-on', b.dataset.layout === state.layout);
    if (!sel.length) {
      const size = items.reduce((n, i) => n + i.size, 0);
      $('sel-count').textContent = items.length ? `${items.length} ${items.length === 1 ? 'Eintrag' : 'Einträge'} · ${fmtSize(size)}` : '';
      $('sel-actions').replaceChildren();
      return;
    }
    $('sel-count').textContent = `${sel.length} ausgewählt`;
    $('sel-actions').replaceChildren(...actionsFor(sel).filter((a) => !a.menuOnly).map((a) => iconButton(a, 'ibtn--bar')));
  }

  /** Auswahl in der vorhandenen Liste nachziehen, ohne sie neu aufzubauen (sonst bricht ein laufendes Ziehen ab). */
  function syncSelection() {
    for (const row of $('list').querySelectorAll('.row[data-id]')) {
      const on = state.sel.has(Number(row.dataset.id));
      row.classList.toggle('is-selected', on);
      const cb = row.querySelector('.c-check input');
      if (cb) cb.checked = on;
    }
    const all = $('check-all');
    if (all) all.checked = currentItems().length > 0 && state.sel.size === currentItems().length;
    renderSelbar();
  }

  function selectOnly(id) {
    state.sel = new Set([id]);
    state.anchor = id;
    syncSelection();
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
    syncSelection();
  }

  function toggle(id) {
    state.sel.has(id) ? state.sel.delete(id) : state.sel.add(id);
    state.anchor = id;
    syncSelection();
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

  async function transfer(mode, ids, target) {
    if (target === undefined) {
      const exclude = new Set(currentItems().filter((i) => i.kind === 'folder' && ids.includes(i.id)).map((i) => i.id));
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

  async function trashIds(ids) {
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

  async function restoreIds(ids) {
    try {
      const r = await api.post('/admin/api/restore', { ids });
      toast(`${r.restored} wiederhergestellt`);
      await load();
    } catch (e) { fail(e); }
  }

  async function purgeIds(ids) {
    const n = ids.length;
    if (!await confirmDialog('Endgültig löschen?', `${n} ${n === 1 ? 'Eintrag wird' : 'Einträge werden'} samt Inhalt endgültig gelöscht, auch bei Bunny. Das lässt sich nicht rückgängig machen.`, 'Endgültig löschen', true)) return;
    try {
      await api.post('/admin/api/purge', { ids });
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

  /* ---------- Links ---------- */

  const DEFAULT_DAYS = 30;
  const dayFromNow = (days) => {
    const d = new Date(Date.now() + days * 86400000);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };
  const STATE_LABEL = { active: 'Aktiv', expired: 'Abgelaufen', revoked: 'Beendet', gone: 'Ordner gelöscht' };

  /**
   * Formular für einen Link. kind 's' (Teilen) oder 'u' (Upload-Link).
   * link: bestehender Link zum Bearbeiten, sonst neu mit Vorgaben aus defaults.
   * Gibt die Felder für die API zurück oder undefined bei Abbruch.
   */
  function linkDialog(kind, link, defaults = {}) {
    return openDialog((close) => {
      const isNew = !link;
      const title = h('input', { type: 'text', id: 'lk-title', maxlength: 120, value: link ? link.title : (defaults.title || ''), autofocus: true, spellcheck: 'false' });
      const note = h('textarea', { id: 'lk-note', rows: 3, maxlength: 2000, placeholder: kind === 's' ? 'z. B. Finale Fassung, bitte bis Freitag sichern' : 'z. B. Bitte die Karten von Tag 2 hier hochladen' });
      note.value = link ? link.note : '';

      // Passwort: neu einfach ein Feld. Beim Bearbeiten erst „Ändern“ oder „Entfernen“, sonst bleibt es.
      let pwMode = isNew ? 'set' : 'keep';
      const pw = h('input', { type: 'text', id: 'lk-pw', autocomplete: 'off', maxlength: 200, placeholder: 'leer lassen für kein Passwort', spellcheck: 'false' });
      const pwBox = h('div', { class: 'field' }, h('label', { for: 'lk-pw' }, 'Passwort'));
      function renderPw() {
        if (pwMode === 'keep' && link.password) {
          pwBox.replaceChildren(h('label', {}, 'Passwort'), h('div', { class: 'field__row' },
            h('span', { class: 'muted' }, 'ist gesetzt'),
            h('button', { type: 'button', class: 'linkbtn', onclick: () => { pwMode = 'set'; renderPw(); pw.focus(); } }, 'Ändern'),
            h('button', { type: 'button', class: 'linkbtn linkbtn--danger', onclick: () => { pwMode = 'remove'; renderPw(); } }, 'Entfernen')));
        } else if (pwMode === 'remove') {
          pwBox.replaceChildren(h('label', {}, 'Passwort'), h('div', { class: 'field__row' },
            h('span', { class: 'muted' }, 'wird entfernt'),
            h('button', { type: 'button', class: 'linkbtn', onclick: () => { pwMode = 'keep'; renderPw(); } }, 'Doch behalten')));
        } else {
          pwBox.replaceChildren(h('label', { for: 'lk-pw' }, 'Passwort'), pw);
          if (!isNew && link.password) pwBox.append(h('p', { class: 'field__hint' }, 'Ein neues Passwort meldet alle ab, die das alte eingegeben haben.'));
        }
      }
      if (!isNew && !link.password) pwMode = 'set';
      renderPw();

      const never = h('input', { type: 'checkbox', id: 'lk-never', checked: link ? !link.expiresDay : false });
      const date = h('input', { type: 'date', id: 'lk-date', value: link ? (link.expiresDay || dayFromNow(DEFAULT_DAYS)) : dayFromNow(DEFAULT_DAYS) });
      const syncDate = () => { date.disabled = never.checked; };
      never.addEventListener('change', syncDate);
      syncDate();

      const limit = kind === 'u' && h('input', { type: 'number', id: 'lk-limit', min: '0', step: 'any', placeholder: 'keine',
        value: link && link.limit ? String(+(link.limit / 1e9).toFixed(3)) : '' });

      const err = h('p', { class: 'msg' });
      const form = h('form', {
        onsubmit: (ev) => {
          ev.preventDefault();
          if (!never.checked && !date.value) { err.textContent = 'Bitte ein Ablaufdatum wählen oder „unbegrenzt“.'; return; }
          const out = { title: title.value.trim(), note: note.value, expires: never.checked ? null : date.value };
          if (pwMode === 'set' && pw.value !== '') out.password = pw.value;
          else if (pwMode === 'set' && !isNew && link.password) { err.textContent = 'Neues Passwort eingeben oder „Entfernen“.'; return; }
          else if (pwMode === 'remove') out.password = '';
          if (limit) out.limitGb = limit.value;
          close(out);
        },
      },
        h('h2', {}, isNew ? (kind === 's' ? 'Teilen' : 'Upload-Link') : 'Link bearbeiten'),
        defaults.target && h('p', { class: 'dlg__target' }, defaults.target),
        h('div', { class: 'field' }, h('label', { for: 'lk-title' }, kind === 's' ? 'Titel für den Kunden' : 'Titel auf der Upload-Seite'), title),
        h('div', { class: 'field' }, h('label', { for: 'lk-note' }, 'Notiz (optional)'), note),
        pwBox,
        h('div', { class: 'field' }, h('label', { for: 'lk-date' }, 'Gültig bis'),
          h('div', { class: 'field__row' }, date, h('label', { class: 'check' }, never, 'unbegrenzt'))),
        limit && h('div', { class: 'field' }, h('label', { for: 'lk-limit' }, 'Höchstens (GB, insgesamt)'), limit),
        err,
        h('div', { class: 'dlg__btns' },
          h('button', { type: 'button', class: 'btn btn--ghost', onclick: () => close(undefined) }, 'Abbrechen'),
          h('button', { type: 'submit', class: 'btn' }, isNew ? 'Link erstellen' : 'Speichern')));
      return [form];
    });
  }

  async function copyText(text) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      return false;
    }
  }

  async function copyLink(link) {
    toast(await copyText(link.url) ? 'Link kopiert' : link.url);
  }

  /** Nach dem Erstellen: Link zeigen, kopieren, öffnen. */
  function showLink(link, text) {
    return openDialog((close) => {
      const input = h('input', { type: 'text', readonly: true, value: link.url, id: 'lk-url', onfocus: (ev) => ev.target.select() });
      const copyBtn = h('button', { type: 'button', class: 'btn', autofocus: true, onclick: async () => {
        if (await copyText(link.url)) copyBtn.textContent = 'Kopiert';
        else input.select();
      } }, 'Link kopieren');
      return [
        h('h2', {}, 'Link erstellt'), h('p', {}, text), input,
        link.password && h('p', { class: 'field__hint' }, 'Das Passwort bitte getrennt schicken.'),
        h('div', { class: 'dlg__btns' },
          h('a', { class: 'btn btn--ghost', href: link.url, target: '_blank', rel: 'noopener' }, 'Öffnen'),
          h('button', { type: 'button', class: 'btn btn--ghost', onclick: () => close() }, 'Schließen'),
          copyBtn),
      ];
    });
  }

  async function createShare(items) {
    const target = items.length === 1 ? `„${items[0].name}“` : `${items.length} Einträge: ${items.slice(0, 3).map((i) => i.name).join(', ')}${items.length > 3 ? ' …' : ''}`;
    const title = items.length === 1 ? items[0].name : (state.path.length ? state.path[state.path.length - 1].name : '');
    const fields = await linkDialog('s', null, { title, target });
    if (!fields) return;
    try {
      const { share } = await api.post('/admin/api/shares', { ids: items.map((i) => i.id), ...fields });
      if (state.view === 'files') load(true);
      await showLink(share, 'Unter diesem Link kann der Kunde herunterladen. Ordner zeigen auch, was später dazukommt.');
    } catch (e) { fail(e); }
  }

  async function createRequest(folder) {
    const fields = await linkDialog('u', null, { title: folder.name, target: `Uploads landen in „${folder.name}“` });
    if (!fields) return;
    try {
      const { request } = await api.post('/admin/api/requests', { folderId: folder.id, ...fields });
      if (state.view === 'files') load(true);
      await showLink(request, 'Unter diesem Link können Externe Dateien und Ordner hochladen. Was schon im Ordner liegt, sehen sie nicht.');
    } catch (e) { fail(e); }
  }

  async function editLink(kind, link) {
    const fields = await linkDialog(kind, link);
    if (!fields) return;
    try {
      await api.post(`/admin/api/${kind === 's' ? 'shares' : 'requests'}/${link.id}`, fields);
      toast('Gespeichert');
      await load();
    } catch (e) { fail(e); }
  }

  async function setLinkActive(kind, link, active) {
    try {
      await api.post(`/admin/api/${kind === 's' ? 'shares' : 'requests'}/${link.id}`, { active });
      toast(active ? 'Link wieder aktiv' : 'Link beendet');
      await load();
    } catch (e) { fail(e); }
  }

  async function deleteLink(kind, link) {
    if (!await confirmDialog('Link löschen?', `„${link.title}“ ist danach nicht mehr erreichbar. Die Dateien bleiben.`, 'Löschen', true)) return;
    try {
      await api.post(`/admin/api/${kind === 's' ? 'shares' : 'requests'}/${link.id}/delete`);
      await load();
    } catch (e) { fail(e); }
  }

  function linkRow(kind, link) {
    const target = kind === 's'
      ? (link.items.length ? link.items.map((i) => i.name + (i.kind === 'folder' ? '/' : '')).join(', ') : 'nichts mehr freigegeben')
        + (link.missing ? ` · ${link.missing} im Papierkorb` : '')
      : `nach ${link.folder || 'Dateien'}`;
    const views = `${link.views} ${link.views === 1 ? 'Aufruf' : 'Aufrufe'}${link.lastView ? `, zuletzt ${fmtDate(link.lastView)}` : ''}`;
    const stats = kind === 's'
      ? `${fmtSize(link.size)} · ${views} · ${link.downloads} ${link.downloads === 1 ? 'Download' : 'Downloads'}${link.lastDownload ? `, zuletzt ${fmtDate(link.lastDownload)}` : ''}`
      : `${views} · ${link.uploads} ${link.uploads === 1 ? 'Datei' : 'Dateien'} · ${fmtSize(link.bytes)}${link.limit ? ` von ${fmtSize(link.limit)}` : ''}${link.lastUpload ? `, zuletzt ${fmtDate(link.lastUpload)}` : ''}`;
    const acts = [
      { key: 'share', label: 'Link kopieren', fn: () => copyLink(link) },
      { key: 'external', label: 'Öffnen', fn: () => window.open(link.url, '_blank', 'noopener') },
      { key: 'rename', label: 'Bearbeiten', fn: () => editLink(kind, link) },
      link.state === 'revoked'
        ? { key: 'play', label: 'Wieder aktivieren', fn: () => setLinkActive(kind, link, true) }
        : { key: 'pause', label: 'Beenden', fn: () => setLinkActive(kind, link, false) },
      { key: 'trash', label: 'Löschen', danger: true, fn: () => deleteLink(kind, link) },
    ];
    const goTarget = kind === 'u' ? () => go(link.folderId) : null;
    return h('div', { class: `lrow lrow--${link.state}`, dataset: { id: String(link.id), kind } },
      h('div', { class: 'lrow__main' },
        h('div', { class: 'lrow__title' },
          h('span', { class: 'lrow__name' }, link.title),
          link.password && h('span', { class: 'lrow__lock', title: 'mit Passwort', 'aria-label': 'mit Passwort' }, icon('lock')),
          h('span', { class: `badge badge--${link.state}` }, STATE_LABEL[link.state])),
        h('div', { class: 'lrow__sub' },
          goTarget ? h('button', { type: 'button', class: 'linkbtn lrow__target', onclick: goTarget }, target) : h('span', { class: 'lrow__target' }, target)),
        h('div', { class: 'lrow__sub muted' },
          stats, ' · ', link.expires ? `bis ${fmtDay(link.expires)}` : 'unbegrenzt')),
      h('span', { class: 'c-actions' }, ...acts.map((a) => iconButton(a))));
  }

  function renderLinks() {
    const { shares, requests } = state.links;
    $('list').classList.remove('is-grid');
    const section = (title, kind, rows, empty) => h('section', { class: 'links' },
      h('h2', { class: 'links__head' }, title, h('span', { class: 'muted' }, rows.length ? ` ${rows.length}` : '')),
      rows.length ? rows.map((l) => linkRow(kind, l)) : h('p', { class: 'hint' }, empty));
    $('list').replaceChildren(
      section('Zum Herunterladen', 's', shares, 'Noch nichts geteilt. In den Dateien auswählen und „Teilen“.'),
      section('Upload-Links', 'u', requests, 'Noch keine Upload-Links. Rechtsklick auf einen Ordner, „Upload-Link …“.'));
    $('hint').textContent = '';
  }

  /* ---------- Uploads ---------- */

  let reloadTimer = 0;
  let previewTimer = 0;
  const uploader = new window.Uploader.Uploader(api, {
    sendPreview: (id, blob, meta) => window.Uploader.postPreview(`/admin/api/preview?id=${id}`, cfg.csrf, blob, meta),
    onPreview: () => {
      clearTimeout(previewTimer);
      previewTimer = setTimeout(() => { if (state.view === 'files' && !dlg.open && !dragIds) load(true); }, 1500);
    },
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
    // Nur Klassen umschalten: Ein Neuaufbau der Liste würde das gezogene Element entfernen und das Ziehen abbrechen.
    if (!state.sel.has(id)) selectOnly(id);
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

  /* ---------- Kontextmenü ---------- */

  const menu = h('div', { class: 'ctx', role: 'menu', hidden: true });
  document.body.append(menu);

  /** Menü an x/y öffnen. alignRight: rechte Kante an x (für den „mehr“-Knopf). */
  function openMenu(x, y, items, alignRight = false) {
    const acts = actionsFor(items);
    if (!acts.length) return;
    menu.replaceChildren(
      h('div', { class: 'ctx__head' }, items.length === 1 ? items[0].name : `${items.length} ausgewählt`),
      ...acts.map((a) => h('button', {
        class: `ctx__item ${a.danger ? 'ctx__item--danger' : ''}`.trim(), type: 'button', role: 'menuitem', dataset: { action: a.key },
        onclick: () => { closeMenu(); a.fn(); },
      }, icon(a.key), h('span', {}, a.label))));
    menu.hidden = false;
    const r = menu.getBoundingClientRect();
    const left = alignRight ? x - r.width : x;
    menu.style.left = `${Math.max(8, Math.min(left, innerWidth - r.width - 8))}px`;
    menu.style.top = `${Math.max(8, Math.min(y, innerHeight - r.height - 8))}px`;
    menu.querySelector('.ctx__item').focus({ preventScroll: true });
  }

  function closeMenu() {
    menu.hidden = true;
  }

  list.addEventListener('contextmenu', (ev) => {
    const row = ev.target.closest('.row[data-id]');
    if (!row) return;
    ev.preventDefault();
    const id = Number(row.dataset.id);
    // Rechtsklick auf eine nicht gewählte Zeile wählt nur diese, wie im Finder.
    if (!state.sel.has(id)) selectOnly(id);
    openMenu(ev.clientX, ev.clientY, selectedItems());
  });
  document.addEventListener('mousedown', (ev) => { if (!menu.hidden && !menu.contains(ev.target)) closeMenu(); });
  window.addEventListener('blur', closeMenu);
  window.addEventListener('resize', closeMenu);
  document.addEventListener('scroll', closeMenu, true);
  menu.addEventListener('keydown', (ev) => {
    if (ev.key !== 'ArrowDown' && ev.key !== 'ArrowUp') return;
    ev.preventDefault();
    const items = [...menu.querySelectorAll('.ctx__item')];
    const i = items.indexOf(document.activeElement);
    items[(i + (ev.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
  });

  /* ---------- Klicks und Tastatur ---------- */

  list.addEventListener('click', (ev) => {
    if (ev.target.id === 'check-all') {
      const all = currentItems().map((i) => i.id);
      state.sel = ev.target.checked ? new Set(all) : new Set();
      syncSelection();
      return;
    }
    const row = ev.target.closest('.row[data-id]');
    if (!row) return;
    const id = Number(row.dataset.id);
    if (ev.target.matches('input[type=checkbox]')) { toggle(id); return; }
    if (ev.target.closest('.c-actions')) return;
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
    if (!menu.hidden) {
      if (ev.key === 'Escape') { ev.preventDefault(); closeMenu(); }
      return;
    }
    if (dlg.open || ev.target.matches('input, textarea')) return;
    const mod = ev.metaKey || ev.ctrlKey;
    if (mod && ev.key.toLowerCase() === 'a') {
      ev.preventDefault();
      state.sel = new Set(currentItems().map((i) => i.id));
      syncSelection();
    } else if (ev.key === 'Escape' && state.sel.size) {
      state.sel.clear();
      syncSelection();
    } else if ((ev.key === 'Backspace' || ev.key === 'Delete') && state.sel.size && state.view === 'files') {
      ev.preventDefault();
      trashIds([...state.sel]);
    } else if (ev.key === 'Enter' && state.sel.size === 1 && state.view === 'files') {
      const item = selectedItems()[0];
      if (item.kind === 'folder') go(item.id);
      else rename(item);
    }
  });

  $('sel-clear').addEventListener('click', () => { state.sel.clear(); syncSelection(); });
  for (const b of $('layout').querySelectorAll('button')) {
    b.append(icon(b.dataset.layout));
    b.addEventListener('click', () => setLayout(b.dataset.layout));
  }
  $('btn-newfolder').addEventListener('click', newFolder);
  $('btn-request').addEventListener('click', () => {
    const cur = state.path[state.path.length - 1];
    if (cur) createRequest(cur);
  });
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

  window.addEventListener('hashchange', () => { closeMenu(); load(); });
  load();
  loadOpenUploads();
})();
