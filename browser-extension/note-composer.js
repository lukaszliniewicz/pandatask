import { apiRequest, browserCall } from './common.js';
import { createPendingCaptureStore, isPendingCaptureStale, pendingCaptureAgeDays } from './pending-captures.js';
import { capturePendingNote, noteCaptureRequest, noteCaptureReceipt, prepareCaptureRepair, clipNoteText } from './note-capture.js';
import { completeContextCapture } from './context-capture.js';
import { bindCommands } from './quick-commands.js';

export function createNoteComposer({ settings, boards, source, onBusyChange }) {
  const $ = (id) => document.getElementById(id);
  const store = createPendingCaptureStore();
  const account = JSON.stringify([settings.siteUrl, settings.username]);
  const form = $('note-form'), fields = $('note-fields');
  let captureId = crypto.randomUUID(), record = null, currentSource = { ...source };
  let assets = [], busy = false, frozen = false, changed = false, taskLabel = '';
  let writes = Promise.resolve(), generation = 0, projects = [], categories = [], taskChoices = [];
  let projectLabel = '', categoryLabel = '', organizationDestination = null, organizationLoading = null;
  const message = (text, error = false) => { $('note-status').textContent = text; $('note-status').classList.toggle('error', error); };
  const queue = (action) => { const next = writes.then(action); writes = next.catch(() => {}); return next; };
  const setBusy = (value) => {
    busy = value; fields.disabled = value || frozen;
    $('note-save').disabled = value || Boolean(record?.payload.failure?.definitive); $('note-reset').disabled = value;
    $('note-save').textContent = frozen ? 'Retry note capture' : 'Save note';
    $('capture-task-mode').disabled = value; $('capture-note-mode').disabled = value;
    onBusyChange?.(value);
    renderAssets(); renderContext();
  };
  const privateBoard = boards.find((board) => /^user_[0-9]+$/.test(board.id))?.id;
  const boardOptions = [{ id: 'private', label: 'Only me — organize later' }, ...boards.filter((board) => !/^user_[0-9]+$/.test(board.id)).map((board) => ({ id: board.id, label: board.name }))];
  const snapshot = () => ({
    ...currentSource, content: $('note-content').value, title: $('note-title').value,
    instructions: $('note-instructions').value, destination: $('note-board').value,
    categoryId: $('note-category').value, projectId: $('note-project').value, taskId: $('note-task').value, taskLabel, projectLabel, categoryLabel,
    includeUrl: $('note-include-url').checked, includeSelection: $('note-include-selection').checked,
  });
  const draftRecord = () => ({ account, captureId, payload: { ...(record?.payload.kind==='assets'?{kind:'assets',savedNoteId:record.payload.savedNoteId,completedAssets:0}:{}), phase: 'draft', draft: snapshot(), assets } });
  const hasContent = () => changed || assets.length > 0;
  const saveDraft = () => {
    if (!frozen && hasContent()) $('note-draft-status').textContent = 'Keeping draft on this device…';
    return queue(async () => {
    if (frozen || !hasContent()) return;
    record = draftRecord(); await store.put(record);
    $('note-draft-status').textContent = 'Draft kept on this device. After 30 days it is flagged in the unfinished list, not deleted.';
    });
  };
  const flush = async () => { await saveDraft(); };
  const sourceUI = () => {
    $('note-frame-url').hidden = !currentSource.frameUrl || currentSource.frameUrl === currentSource.sourceUrl;
    $('note-frame-url').textContent = currentSource.frameUrl ? `Selected passage from embedded page: ${currentSource.frameUrl}` : '';
    $('note-source-url').textContent = currentSource.sourceUrl || 'No web link. You can still save a note.';
    $('note-reference-url').hidden = !currentSource.referenceUrl || currentSource.referenceUrl === currentSource.sourceUrl;
    $('note-reference-url').textContent = currentSource.referenceUrl ? `Also keep the clicked link or image: ${currentSource.referenceUrl}` : '';
    $('note-include-url').disabled = !currentSource.sourceUrl && !currentSource.frameUrl && !currentSource.referenceUrl;
    $('note-selection').hidden = !currentSource.selectedText?.trim();
    $('note-selection-preview').textContent = currentSource.selectedText || '';
    $('note-selected-text').value = currentSource.selectedText || '';
    $('note-selection-count').textContent = `· ${Array.from(currentSource.selectedText || '').length.toLocaleString()} characters`;
    $('note-selection-warning').hidden = !currentSource.selectionTruncated;
    $('note-source-details').hidden = !currentSource.sourceUrl && !currentSource.frameUrl && !currentSource.referenceUrl;
    const url = currentSource.referenceUrl || currentSource.sourceUrl;
    let host = '';
    try { host = new URL(url).hostname; } catch { /* Manual notes have no web source. */ }
    $('note-source-summary').textContent = $('note-include-url').checked && url ? `· ${host}${currentSource.referenceUrl && currentSource.referenceUrl !== currentSource.sourceUrl ? ' · 2 links' : ''}` : '· no links included';
    $('note-selection-status').textContent = $('note-include-selection').checked ?
      'This passage will be saved with its source, separately from your note.' :
      'This passage will not be saved. Your note and included links will still be kept.';
  };
  const renderContext = () => {
    const onlyAssets=record?.payload.kind==='assets';
    for(const field of ['note-content','note-title','note-instructions','note-board','note-category','note-project','note-task','note-include-url','note-include-selection','note-details-command','note-audience']) $(field).disabled=onlyAssets || (field==='note-include-url' && !currentSource.sourceUrl && !currentSource.frameUrl && !currentSource.referenceUrl);
    const destination = $('note-board').value;
    $('note-audience').textContent = destination === 'private' ? 'Only me' : boardOptions.find((choice) => choice.id === destination)?.label || `Saved board: ${destination}`;
    $('note-audience').classList.toggle('shared', destination !== 'private');
    $('note-audience-hint').textContent = destination === 'private' ? 'Only you. Linking a project or task keeps this private.' : 'Everyone with access to this board can read the note and its images.';
    const chips = $('note-context-chips'); chips.replaceChildren();
    for (const [field, label] of [
      ['note-title', `Title: ${$('note-title').value}`],
      ['note-project', `Project: ${projectLabel || `#${$('note-project').value}`}`],
      ['note-task', `Task: ${taskLabel || `#${$('note-task').value}`}`],
      ['note-category', `Category: ${categoryLabel || `#${$('note-category').value}`}`],
      ['note-instructions', 'AI instructions'],
    ]) {
      if (!$(field).value) continue;
      const chip = document.createElement('span'), text = document.createElement('span'), remove = document.createElement('button');
      chip.className = 'context-chip'; text.textContent = label;
      text.title = field === 'note-instructions' ? `${$(field).value}\nKept separately. Saving does not run an agent.` : label;
      remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', `Remove ${label}`); remove.disabled = busy || frozen;
      remove.addEventListener('click', () => {
        if (busy || frozen) return;
        $(field).value = ''; changed = true; renderContext();
        void saveDraft().catch((error) => message(error.message, true));
      });
      chip.append(text, remove); chips.append(chip);
    }
  };
  const renderRecovery = () => {
    const savedId = record?.payload.savedNoteId;
    const failure = record?.payload.failure;
    $('note-recovery').hidden = !savedId && !failure;
    $('note-recovery-message').textContent = savedId ? `Note #${savedId} is saved. Accepted content and images are kept.` : 'The server rejected this request. You can reopen it for repair.';
    $('note-repair').hidden = !failure?.definitive;
    $('note-repair').disabled = busy;
    $('note-skip-images').hidden = !savedId || !failure?.definitive;
    $('note-skip-images').disabled = busy;
    $('note-open-accepted').hidden = !savedId;
    if (savedId) {
      $('note-open-accepted').hidden = true;
      void apiRequest(settings,`/notes/${savedId}`).then(({note})=>{const receipt=noteCaptureReceipt(note,settings.siteUrl);if(record?.payload.savedNoteId===savedId && receipt.url){$('note-open-accepted').href=receipt.url;$('note-open-accepted').hidden=false;}}).catch(()=>{});
    }
  };
  const renderAssets = () => {
    const list = $('note-image-list'); list.replaceChildren();
    for (const asset of assets) {
      const item = document.createElement('li'), group = document.createElement('div'), label = document.createElement('span'), remove = document.createElement('button');
      group.className = 'note-image-preview';
      const extension = /\.(png|jpe?g|webp)$/i.exec(asset.filename || '')?.[1]?.toLowerCase();
      if (extension) {
        const image = document.createElement('img');
        image.src = `data:image/${extension === 'jpg' ? 'jpeg' : extension};base64,${asset.content_base64}`;
        image.alt = asset.alt || ''; group.append(image);
      }
      label.textContent = asset.filename;
      const altLabel = document.createElement('label'), altInput = document.createElement('input');
      altLabel.textContent = 'Alternative text'; altInput.type = 'text'; altInput.maxLength = 1000; altInput.value = asset.alt || ''; altInput.disabled = frozen || busy;
      altInput.addEventListener('input', () => {asset.alt=altInput.value;changed=true;void saveDraft().catch((error)=>message(error.message,true));});
      altLabel.append(altInput);group.append(label,altLabel);
      remove.type = 'button'; remove.textContent = 'Remove'; remove.disabled = frozen || busy;
      remove.addEventListener('click', () => { assets = assets.filter((row) => row !== asset); changed = true; renderAssets(); void saveDraft().catch((error) => message(error.message, true)); });
      item.append(group, remove); list.append(item);
    }
    renderRecovery();
  };
  async function loadOrganization(force = false) {
    if (!force && organizationDestination === $('note-board').value && organizationLoading) return organizationLoading;
    organizationDestination = $('note-board').value;
    organizationLoading = fetchOrganization();
    return organizationLoading;
  }
  async function fetchOrganization() {
    const request = ++generation, destination = $('note-board').value;
    const board = destination === 'private' ? privateBoard : destination;
    const savedProject = $('note-project').value, savedCategory = $('note-category').value;
    projects = [{ id: '', label: 'No project' }]; categories = [{ id: '', label: 'No category' }];
    $('note-organization-status').textContent = 'Loading organization choices…';
    $('note-organization-retry').hidden = true;
    if (!board) { $('note-organization-status').textContent = 'You can save privately without a project or category.'; return; }
    const results = await Promise.allSettled([
      apiRequest(settings, `/boards/${encodeURIComponent(board)}/projects?private_only=${destination === 'private' ? 'false' : 'true'}`),
      apiRequest(settings, `/boards/${encodeURIComponent(board)}/categories`),
    ]);
    if (request !== generation) return;
    let warning = '';
    if (results[0].status === 'fulfilled' && Array.isArray(results[0].value.projects)) {
      projects = projects.concat(results[0].value.projects.filter((project) => Number.isSafeInteger(Number(project.id)) && Number(project.id) > 0 && typeof project.name === 'string' && (destination === 'private' || project.board_name === board)).map((project) => ({ id: String(project.id), label: `${project.board_display_name ? `${project.board_display_name} · ` : ''}${project.name}` })));
    } else warning = 'Projects could not be loaded. ';
    if (results[1].status === 'fulfilled' && Array.isArray(results[1].value.categories)) {
      categories = categories.concat(results[1].value.categories.filter((category) => Number.isSafeInteger(Number(category.id)) && Number(category.id) > 0 && typeof category.name === 'string').map((category) => ({ id: String(category.id), label: category.name })));
    } else warning += 'Categories could not be loaded. ';
    if (savedProject && !projects.some((project) => project.id === savedProject)) {
      projects.push({ id: savedProject, label: `Saved project #${savedProject} — verify before saving` });
      warning += 'The saved project is not in the current choices. ';
    }
    if (savedCategory && !categories.some((category) => category.id === savedCategory)) categories.push({ id: savedCategory, label: `Saved category #${savedCategory} — verify before saving` });
    $('note-organization-status').textContent = warning ? `${warning}You can choose No project and No category, or retry.` : '';
    $('note-organization-retry').hidden = !warning;
    renderContext();
  }
  async function listPending() {
    const list = $('note-pending-list'); list.replaceChildren();
    try {
      const pending = await store.list(account);
      $('note-pending').hidden = pending.length === 0;
      for (const saved of pending) {
        const item = document.createElement('li'), open = document.createElement('button'), age = document.createElement('span'), discard = document.createElement('button');
        open.type = 'button'; open.textContent = saved.payload.draft?.title || clipNoteText(saved.payload.draft?.content || '',70) || saved.payload.noteRequest?.title || 'Unfinished note';
        open.addEventListener('click', () => { if (!busy) void resume(saved).catch((error) => message(error.message, true)); });
        const ageDays = pendingCaptureAgeDays(saved), stale = isPendingCaptureStale(saved);
        age.className = stale ? 'error small' : 'muted small';
        age.textContent = stale ? `Kept for ${ageDays} days. Delete it or resume and save it.` : ageDays >= 1 ? `Kept for ${ageDays} day${ageDays === 1 ? '' : 's'}` : '';
        discard.type = 'button'; discard.textContent = stale ? 'Delete' : 'Discard';
        discard.addEventListener('click', async () => {
          if (busy || !globalThis.confirm('Discard this device’s unfinished capture? Any part already saved on the server will remain.')) return;
          try { await store.remove(account, saved.captureId); if (saved.captureId === captureId) resetFields(); await listPending(); }
          catch { message('The capture could not be removed.', true); }
        });
        item.append(open, age, discard); list.append(item);
      }
    } catch { message('Draft storage is unavailable. Keep this popup open; saving is disabled until storage works.', true); }
  }
  async function resume(saved, { keepCurrent = true } = {}) {
    const draft = saved.payload.draft;
    if (!draft) throw new Error('This unfinished capture needs its original client to resume.');
    setBusy(true);
    try {
    if (keepCurrent) await flush();
    commands.close({ restoreFocus: false });
    record = saved; captureId = saved.captureId; assets = saved.payload.assets || [];
    currentSource = { sourceUrl: draft.sourceUrl, sourceTitle: draft.sourceTitle, referenceUrl: draft.referenceUrl, frameUrl:draft.frameUrl, selectedText: draft.selectedText, selectionTruncated: draft.selectionTruncated, tabId: draft.tabId, windowId: draft.windowId, capturedAt: draft.capturedAt, contextCaptureId: draft.contextCaptureId };
    for (const [field, key] of [['note-content', 'content'], ['note-title', 'title'], ['note-instructions', 'instructions'], ['note-category', 'categoryId'], ['note-project', 'projectId'], ['note-task', 'taskId']]) $(field).value = draft[key] || '';
    $('note-board').value = draft.destination || 'private';
    $('note-include-url').checked = draft.includeUrl; $('note-include-selection').checked = draft.includeSelection;
    $('note-success').hidden = true; form.hidden = false; changed = true;
    taskLabel = draft.taskLabel || ''; projectLabel = draft.projectLabel || ''; categoryLabel = draft.categoryLabel || '';
    organizationDestination = null; organizationLoading = null;
    frozen = saved.payload.phase === 'pending'; sourceUI(); renderAssets(); renderContext();
    if (frozen) $('note-draft-status').textContent = 'Unconfirmed capture kept on this device. After 30 days it is flagged in your unfinished notes, not deleted.';
    message(frozen ? 'An unconfirmed capture is kept unchanged. Retry sends the same request.' : 'Draft restored.');
    } finally { setBusy(false); }
  }
  function resetFields() {
    captureId = crypto.randomUUID(); record = null; assets = []; frozen = false; changed = false; taskLabel = ''; projectLabel = ''; categoryLabel = '';
    organizationDestination = null; organizationLoading = null;
    currentSource = { ...source, selectedText: '', selectionTruncated: false, confirmedReceipt: null }; $('note-content').value = ''; $('note-title').value = ''; $('note-instructions').value = '';
    $('note-task').value = ''; $('note-project').value = ''; $('note-category').value = ''; $('note-board').value = 'private';
    $('note-include-url').checked = true; $('note-include-selection').checked = true;
    form.hidden = false; $('note-success').hidden = true; sourceUI(); renderAssets(); setBusy(busy); renderContext();
    $('note-draft-status').textContent = 'Note drafts stay on this device until saved or discarded.';
  }
  async function reset() {
    if (busy) return;
    setBusy(true);
    try { await flush(); resetFields(); await listPending(); message('Ready for a new note. Your unfinished captures remain available below.'); }
    catch (error) { message(error.message, true); }
    finally { setBusy(false); }
  }
  async function addDataUrl(dataUrl, filename, kind = 'image') {
    const match = /^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$/.exec(dataUrl);
    if (!match || match[2].length > Math.ceil(5 * 1024 * 1024 / 3) * 4) throw new Error('Choose a PNG, JPEG or WebP image up to 5 MiB.');
    if (assets.length >= 20) throw new Error('A note can contain up to 20 images.');
    assets.push({ asset_capture_id: crypto.randomUUID(), filename, kind, alt: kind === 'screenshot' ? `Screenshot of ${currentSource.sourceTitle || 'the source page'}` : '', content_base64: match[2] });
    changed = true; renderAssets(); await saveDraft();
  }
  async function addFiles(files) {
    if (busy || frozen) return; setBusy(true);
    try {
      for (const file of files) {
        if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) throw new Error('Choose a PNG, JPEG or WebP image up to 5 MiB.');
        const dataUrl = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = () => reject(new Error('The image could not be read.')); reader.readAsDataURL(file); });
        await addDataUrl(dataUrl, file.name);
      }
    } catch (error) { message(error.message, true); }
    finally { setBusy(false); renderAssets(); }
  }
  $('note-add-image').addEventListener('click', () => { if (!busy && !frozen) $('note-images').click(); });
  $('note-images').addEventListener('change', (event) => { void addFiles(event.target.files); event.target.value = ''; });
  $('note-content').addEventListener('paste', (event) => { if (event.clipboardData?.files?.length) void addFiles(event.clipboardData.files); });
  $('note-screenshot').addEventListener('click', async () => {
    if (busy || frozen) return; setBusy(true);
    try {
      const [tab] = await browserCall('tabs', 'query', { active: true, currentWindow: true });
      if (!Number.isSafeInteger(currentSource.tabId) || tab?.id !== currentSource.tabId || tab.url !== currentSource.sourceUrl) throw new Error('Return to the original source page before taking a screenshot.');
      const data = await browserCall('tabs', 'captureVisibleTab', tab.windowId, { format: 'png' });
      await addDataUrl(data, 'page-screenshot.png', 'screenshot'); message('Screenshot kept in this draft.');
    } catch (error) { message(error.message || 'The browser could not capture this page.', true); }
    finally { setBusy(false); renderAssets(); }
  });
  $('note-organization-retry').addEventListener('click', () => { if (!busy && !frozen) void loadOrganization(true).catch((error) => message(error.message, true)); });
  $('note-audience').addEventListener('click', () => commands.open('board'));
  $('note-details-command').addEventListener('click', () => commands.open());
  $('note-repair').addEventListener('click', async () => {
    if(busy || !record?.payload.failure?.definitive)return;
    setBusy(true);
    try {
      const repaired=prepareCaptureRepair(record,{captureId:crypto.randomUUID()});
      await queue(()=>store.replace(account,record.captureId,repaired));
      record=repaired;captureId=repaired.captureId;assets=repaired.payload.assets || [];frozen=false;changed=true;
      message(repaired.payload.savedNoteId ? 'Edit or remove the remaining images, then save. The original note is kept.' : 'Review this rejected capture before saving a new request.');
      $('note-draft-status').textContent='Repaired draft kept on this device.';
      await listPending();
    }catch(error){message(error.message,true);}finally{setBusy(false);renderAssets();renderContext();}
  });
  $('note-skip-images').addEventListener('click', async () => {
    if(busy || !record?.payload.savedNoteId || !record.payload.failure?.definitive)return;
    setBusy(true);
    try {
      const saved=(await apiRequest(settings,`/notes/${record.payload.savedNoteId}`)).note;
      const receipt=noteCaptureReceipt(saved,settings.siteUrl);
      await completeContextCapture(currentSource.contextCaptureId,{account,...receipt});
      await queue(()=>store.remove(account,record.captureId));
      form.hidden=true;$('note-success').hidden=false;$('note-receipt').textContent=`“${receipt.title}” · Note #${receipt.id} · Version ${receipt.version}`;
      $('open-note').hidden=!receipt.url;if(receipt.url)$('open-note').href=receipt.url;
      record=null;assets=[];changed=false;frozen=false;await listPending();message('Saved note kept. Remaining images were skipped.');
    }catch(error){message(error.message,true);}finally{setBusy(false);renderAssets();renderContext();}
  });
  $('note-reset').addEventListener('click', () => { void reset(); });
  $('note-another').addEventListener('click', () => { void reset(); });
  form.addEventListener('input', () => {
    if (busy || frozen) return; changed = true; sourceUI();
    void saveDraft().catch(() => message('Draft storage failed. Keep this popup open until it can be saved.', true));
  });
  globalThis.addEventListener('pagehide', () => { void flush().catch(() => {}); });
  form.addEventListener('submit', async (event) => {
    event.preventDefault(); if (busy || commands.isOpen) return;
    setBusy(true); message('Saving note…');
    try {
      if (!frozen) {
        const draft = snapshot();
        record = record?.payload.kind === 'assets' ? {...record,payload:{...record.payload,phase:'pending',draft,assets}} : { account, captureId, payload: { phase: 'pending', draft, noteRequest: noteCaptureRequest(draft, captureId), assets } };
      }
      const apiClient = { get: (path) => apiRequest(settings, `/${path}`), post: (path, body) => apiRequest(settings, `/${path}`, { method: 'POST', body, timeoutMs: 30000 }) };
      const note = await capturePendingNote({ apiClient, store: { put: (row) => queue(() => store.put(row)), remove: (...args) => queue(() => store.remove(...args)) }, record,
        onDurable: (saved) => { record = saved; frozen = true; $('note-draft-status').textContent = 'Capture kept on this device until the save is confirmed.'; },
        onConfirmed: (saved) => completeContextCapture(currentSource.contextCaptureId, { account, ...noteCaptureReceipt(saved, settings.siteUrl) }),
      });
      const receipt = noteCaptureReceipt(note, settings.siteUrl);
      form.hidden = true; $('note-success').hidden = false;
      $('note-receipt').textContent = `“${receipt.title}” · Note #${receipt.id} · Version ${receipt.version}`;
      $('open-note').hidden = !receipt.url; if (receipt.url) $('open-note').href = receipt.url;
      record = null; assets = []; changed = false; frozen = false; await listPending(); message('Saved to Pandatask.');
    } catch (error) {
      const recovery = record?.payload.savedNoteId ? `Note #${record.payload.savedNoteId} was saved. ${record.payload.failure?.definitive ? 'Repair the rejected request below.' : 'Retry to finish attaching its images.'} ` : frozen ? 'The save was not confirmed. Your unchanged capture is kept for retry. ' : '';
      message(`${recovery}${error.message || 'Saving failed.'}`, true);
    }
    finally { setBusy(false); renderAssets(); renderContext(); $('note-save').textContent = frozen ? 'Retry note capture' : 'Save note'; }
  });
  const commands = bindCommands({
    editors: [$('note-content')], panel: $('note-command-panel'), input: $('note-command-query'), list: $('note-command-options'), hint: $('note-command-hint'), commandLabel: $('note-command-label'),
    canOpen: () => !busy && !frozen && !form.hidden, needsBoard: () => false,
    allowedCommands: () => ['board', 'project', 'category', 'instructions', 'task'],
    options: async (mode, _boardRequired, query) => {
      if (mode === 'board') return boardOptions;
      if (mode === 'project' || mode === 'category') await loadOrganization();
      if (mode === 'category') return categories;
      if (mode === 'instructions') return query ? [{ id: query, label: `Keep: ${query}` }] : [];
      if (mode === 'task') {
        if (query.length < 2) return [{ id: '', label: 'No linked task' }];
        const data = await apiRequest(settings, `/users/me/tasks?search=${encodeURIComponent(query)}&status_filter=all&archived=0&include_templates=false&limit=20&fields=id,name`);
        const values = [{ id: '', label: 'No linked task' }, ...(Array.isArray(data.tasks) ? data.tasks : []).filter((task) => Number.isSafeInteger(Number(task.id)) && Number(task.id) > 0 && typeof task.name === 'string').map((task) => ({ id: String(task.id), label: task.name }))];
        taskChoices = values;
        return values;
      }
      return projects;
    },
    apply: async (mode, value) => {
      if (mode === 'board') { $('note-board').value = value; $('note-category').value = ''; organizationDestination = null; organizationLoading = null; }
      else if (mode === 'project') { $('note-project').value = value; projectLabel = projects.find((choice) => choice.id === value)?.label || ''; }
      else $(mode === 'task' ? 'note-task' : mode === 'category' ? 'note-category' : 'note-instructions').value = value;
      if (mode === 'task') taskLabel = taskChoices.find((choice) => choice.id === value)?.label || '';
      if (mode === 'category') categoryLabel = categories.find((choice) => choice.id === value)?.label || '';
      changed = true; renderContext(); await saveDraft();
    },
  });
  form.addEventListener('keydown', (event) => { if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.isComposing) { event.preventDefault(); if (!busy && !commands.isOpen) form.requestSubmit(); } });
  $('note-content').value = ''; changed = Boolean(source.selectedText?.trim());
  sourceUI(); setBusy(true); renderContext();
  void (async () => {
    try {
      const pending = await store.list(account);
      const matching = pending.find((saved) => {
        const draft = saved.payload.draft;
        if (!draft) return false;
        if (source.contextCaptureId) return draft.contextCaptureId === source.contextCaptureId;
        return !draft.contextCaptureId && (draft.sourceUrl || '') === (source.sourceUrl || '') &&
          (draft.selectedText || '') === (source.selectedText || '') &&
          (draft.referenceUrl || '') === (source.referenceUrl || '');
      });
      if (matching) await resume(matching, { keepCurrent: false });
      else if (source.confirmedReceipt?.account === account) {
        const receipt = noteCaptureReceipt({ ...source.confirmedReceipt, frontend_url: source.confirmedReceipt.url }, settings.siteUrl);
        form.hidden = true; $('note-success').hidden = false; changed = false;
        $('note-receipt').textContent = `“${receipt.title}” · Note #${receipt.id} · Version ${receipt.version}`;
        $('open-note').hidden = !receipt.url; if (receipt.url) $('open-note').href = receipt.url;
        message('This capture was already saved to Pandatask.');
      } else await saveDraft();
      await listPending();
    } catch (error) { message(error.message, true); }
    finally { setBusy(false); if (!$('note-mode').hidden && !form.hidden) $('note-content').focus(); }
  })();
  return { flush, closeCommands: () => commands.close({ restoreFocus: false }), get busy() { return busy; }, focus: () => $('note-content').focus() };
}
