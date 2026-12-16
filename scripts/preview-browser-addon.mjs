/** HTTP-only UI fixture. No installed-extension APIs or real site credentials. */
import http from 'node:http';
import { readFile } from 'node:fs/promises';
const assets = ['popup.html', 'options.html', 'style.css', 'common.js', 'capture-model.js', 'note-capture.js', 'note-composer.js', 'pending-captures.js', 'context-capture.js', 'destination-picker.js', 'quick-commands.js', 'popup.js', 'options.js'];
const types = { html: 'text/html', js: 'text/javascript', css: 'text/css' };
const receipts = new Map();
const tasks = new Map();
const notes = new Map();
const noteReceipts = new Map();
const assetReceipts = new Map();
let counter = 100;
async function readBody(req) {
  let body = '';
  for await (const chunk of req) {
    body += chunk;
    if (body.length > 8 * 1024 * 1024) throw new Error('Fixture request is too large');
  }
  return { body, parsed: JSON.parse(body) };
}
const reply = (res, status, payload) => { res.writeHead(status); res.end(JSON.stringify(payload)); };
const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  res.setHeader('Cache-Control', 'no-store');
  if (url.pathname.startsWith('/wp-json/pandatask/v1/')) {
    res.setHeader('Content-Type', 'application/json');
    if (req.method === 'GET' && url.pathname.endsWith('/users/me/boards')) {
      res.end(JSON.stringify({ boards: [{ id: 'user_1', name: 'My Private Tasks' }, { id: 'group_7', name: 'Events Team' }] }));
    } else if (req.method === 'GET' && url.pathname.endsWith('/projects')) {
      const board = url.searchParams.get('private_only') === 'false' ? 'group_7' : url.pathname.split('/')[5];
      res.end(JSON.stringify({ projects: [{ id: 11, name: '2027 Spring campaign', parent_project_id: null, board_name: board, board_display_name: 'Events Team' }, { id: 12, name: 'Sponsor follow-up', parent_project_id: 11, board_name: board }, { id: 13, name: 'Summer programme', parent_project_id: null, board_name: board }] }));
    } else if (req.method === 'GET' && url.pathname.endsWith('/categories')) {
      reply(res, 200, { categories: [{ id: 14, name: 'Research' }, { id: 15, name: 'Ideas for later' }] });
    } else if (req.method === 'GET' && url.pathname.endsWith('/users/me/tasks')) {
      reply(res, 200, { tasks: [{ id: 21, name: 'Draft the launch article' }, { id: 22, name: 'Prepare campaign proposal' }].filter((task) => task.name.toLowerCase().includes((url.searchParams.get('search') || '').toLowerCase())) });
    } else if (req.method === 'POST' && url.pathname === '/wp-json/pandatask/v1/notes') {
      try {
        const { body, parsed } = await readBody(req);
        let receipt = noteReceipts.get(parsed.capture_id);
        if (receipt && receipt.body !== body) { reply(res, 409, { message: 'Fixture capture conflict', code: 'note_capture_conflict' }); return; }
        if (!receipt) {
          const id = ++counter;
          const note = { ...parsed, id, version: 1, title: parsed.title || parsed.content.split('\n')[0].slice(0, 80) || 'Untitled note', assets: [], frontend_url: `http://127.0.0.1:${server.address().port}/fixture-note?id=${id}` };
          notes.set(id, note); receipt = { body, id }; noteReceipts.set(parsed.capture_id, receipt);
        }
        reply(res, 201, { persisted: true, note: notes.get(receipt.id) });
      } catch { reply(res, 400, { message: 'Invalid fixture capture' }); }
    } else if (/^\/wp-json\/pandatask\/v1\/notes\/\d+(?:\/assets)?$/.test(url.pathname)) {
      const id = Number(url.pathname.split('/')[5]), note = notes.get(id);
      if (!note) { reply(res, 404, { message: 'Preview note unavailable' }); return; }
      if (req.method === 'GET' && !url.pathname.endsWith('/assets')) reply(res, 200, { note });
      else if (req.method === 'POST' && url.pathname.endsWith('/assets')) {
        try {
          const { parsed } = await readBody(req);
          const key = `${id}|${parsed.asset_capture_id}`, { expected_version, ...intent } = parsed;
          const body = JSON.stringify(intent), saved = assetReceipts.get(key);
          if (saved && saved.body !== body) { reply(res, 409, { message: 'Fixture image capture conflict' }); return; }
          if (saved) { reply(res, 200, { persisted: true, note, asset: saved.asset }); return; }
          if (expected_version !== note.version) { reply(res, 409, { message: 'Fixture note version changed' }); return; }
          const asset = { id: ++counter, filename: parsed.filename, kind: parsed.kind, alt: parsed.alt };
          note.assets.push(asset); note.version++; assetReceipts.set(key, { body, asset });
          reply(res, 201, { persisted: true, note, asset });
        } catch { reply(res, 400, { message: 'Invalid fixture image' }); }
      } else reply(res, 405, {});
    } else if (req.method === 'POST' && (url.pathname.endsWith('/users/me/inbox') || url.pathname.endsWith('/tasks'))) {
      let body = '';
      for await (const chunk of req) { body += chunk; if (body.length > 1000000) { res.writeHead(413); res.end('{}'); return; } }
      const key = req.headers['idempotency-key'];
      let receipt = receipts.get(key);
      if (receipt && receipt.body !== body) { res.writeHead(409); res.end(JSON.stringify({ message: 'Fixture idempotency conflict' })); return; }
      if (!receipt) {
        let parsed;
        try { parsed = JSON.parse(body); } catch { res.writeHead(400); res.end('{}'); return; }
        const task = { id: ++counter, name: parsed.name, frontend_url: `http://127.0.0.1:${server.address().port}/fixture-task?id=${counter}` };
        tasks.set(task.id, { ...parsed, ...task });
        receipt = { body, payload: { task } };
        if (key) receipts.set(key, receipt);
      }
      res.writeHead(201); res.end(JSON.stringify(receipt.payload));
    } else { res.writeHead(404); res.end('{}'); }
    return;
  }
  if (url.pathname === '/fixture-task') { res.setHeader('Content-Type', 'text/plain; charset=utf-8'); res.end('Preview task only — no production task was created.\n' + JSON.stringify(tasks.get(Number(url.searchParams.get('id'))) || {}, null, 2)); return; }
  if (url.pathname === '/fixture-note') { res.setHeader('Content-Type', 'text/plain; charset=utf-8'); res.end('Preview note only — no production note was created.\n' + JSON.stringify(notes.get(Number(url.searchParams.get('id'))) || {}, null, 2)); return; }
  if (url.pathname === '/preview.html') {
    const popup = new URL('/popup.html', url); popup.search = url.search; popup.searchParams.set('embedded', '1');
    res.setHeader('Content-Type', 'text/html; charset=utf-8');
    res.end(`<!doctype html><html lang="en"><meta charset="utf-8"><title>Pandatask popup preview</title><style>body{margin:16px;background:#e8edf2;font:13px system-ui;color:#1b2b3c}p{margin:0 0 12px}iframe{display:block;width:500px;height:600px;max-width:100%;border:0;box-shadow:0 2px 12px #0002}</style><p>UI preview · simulated browser APIs and saves · 500 × 600 popup</p><iframe title="Pandatask Quick Capture" src="${popup.pathname + popup.search.replaceAll('&', '&amp;')}"></iframe></html>`);
    return;
  }
  if (url.pathname === '/preview-api.js') {
    res.setHeader('Content-Type', 'text/javascript');
    res.end(`
      const mode = new URL(location.href).searchParams.get('mode');
      const read = () => JSON.parse(localStorage.getItem('pandataskPreview') || '{}');
      const contextModes = ['context', 'note-context', 'note-page', 'note-link', 'note-image', 'note-setup'];
      const isContext = contextModes.includes(mode);
      const contextId = isContext ? new URL(location.href).searchParams.get('capture') || '00000000-0000-4000-8000-' + String(contextModes.indexOf(mode) + 1).padStart(12, '0') : null;
      if (!localStorage.getItem('pandataskPreview') && mode !== 'setup' && mode !== 'note-setup') localStorage.setItem('pandataskPreview', JSON.stringify({ pandataskSettings: {siteUrl: location.origin, username: 'demo', appPassword: 'NOT-A-REAL-PASSWORD'} }));
      if (isContext) {
        const values = read();
        const id = contextId;
        const key = 'pandataskContextCapture:' + id;
        if (!values[key]) { values[key] = {createdAt: Date.now(), captureKind: mode === 'context' ? 'task' : 'note', sourceUrl: 'https://example.org/right-click-source', referenceUrl: ['context', 'note-context', 'note-link', 'note-image'].includes(mode) ? 'https://example.org/linked-reference' : '', sourceTitle: 'Original right-click page', selectedText: ['context', 'note-context'].includes(mode) ? 'A quote captured with a right-click.\\nKeep the idea and its source together.' : '', selectionTruncated: false, tabId: 1, windowId: 1}; localStorage.setItem('pandataskPreview', JSON.stringify(values)); }
        if (!new URL(location.href).searchParams.has('capture')) { const next = new URL(location.href); next.searchParams.set('capture', id); location.replace(next.href); }
      }
      globalThis.browser = {
        storage: {local: {get: async () => read(), set: async (values) => localStorage.setItem('pandataskPreview', JSON.stringify({...read(), ...values})), remove: async (keys) => { const values = read(); for (const key of keys) delete values[key]; localStorage.setItem('pandataskPreview', JSON.stringify(values)); } }},
        tabs: { query: async () => [{id: 1, windowId: 1, title: mode === 'manual' ? '' : 'A good idea worth keeping', url: isContext ? 'https://example.org/right-click-source' : mode === 'manual' ? 'about:blank' : 'https://example.org/ideas'}], captureVisibleTab: async () => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aDZ8AAAAASUVORK5CYII=' },
        scripting: { executeScript: async () => { if (mode === 'restricted') throw new Error('Fixture restricted page'); return [{result: mode === 'manual' ? '' : 'A good idea worth keeping.\\nGive it somewhere to land.'}]; } },
        permissions: { request: async () => mode !== 'denied' },
        runtime: { sendMessage: async () => ({captureId: contextId}), openOptionsPage: async () => { location.href = '/options.html'; } }
      };
      const originalFetch = globalThis.fetch.bind(globalThis);
      globalThis.fetch = async (input, options) => {
        if (options?.method === 'POST' && mode === 'offline') throw new TypeError('Fixture offline');
        const response = await originalFetch(input, options);
        if (options?.method === 'POST' && mode === 'lost' && !sessionStorage.getItem('pandataskLostReceipt')) {
          sessionStorage.setItem('pandataskLostReceipt', '1'); throw new TypeError('Fixture reply lost');
        }
        return response;
      };`);
    return;
  }
  const file = url.pathname.slice(1) || 'popup.html';
  if (!assets.includes(file)) { res.writeHead(404); res.end('Not found'); return; }
  try {
    let content = await readFile(new URL(`../browser-extension/${file}`, import.meta.url), 'utf8');
    if (file.endsWith('.html')) {
      content = content.replace('<script type="module"', '<script src="preview-api.js"></script><script type="module"');
      if (url.searchParams.get('embedded') !== '1') content = content.replace('<main>', '<main><p class="notice">UI preview · simulated browser APIs and saves</p>');
    }
    res.setHeader('Content-Type', types[file.split('.').pop()]); res.end(content);
  } catch { res.writeHead(500); res.end('Preview asset unavailable'); }
});
server.listen(Number(process.env.PANDATASK_PREVIEW_PORT || 43189), '127.0.0.1', () => console.log(`Add-on UI fixture: http://127.0.0.1:${server.address().port}/popup.html`));
