const commands = [
  { id: 'priority', token: '/p', label: 'Set priority' },
  { id: 'board', token: '/sb', label: 'Search boards' },
  { id: 'project', token: '/sp', label: 'Search projects' },
  { id: 'deadline', token: '/d', label: 'Set due date' },
  { id: 'category', token: '/c', label: 'Choose category' },
  { id: 'instructions', token: '/i', aliases: ['/ai'], label: 'Keep agent instructions' },
  { id: 'task', token: '/st', label: 'Search tasks' },
];
const labels = { command: 'Quick command', priority: 'Choose priority', board: 'Choose board', project: 'Choose project', deadline: 'Choose due date', category: 'Choose category', instructions: 'Keep agent instructions', task: 'Link a task' };
const placeholders = { command: 'Type a command', priority: 'Low, Normal, High or Urgent', board: 'Type a board name', project: 'Type a project name', deadline: 'today, tomorrow, week or YYYY-MM-DD', category: 'Type a category name', instructions: 'Tell an agent how to organize this', task: 'Type at least two letters of a task name' };
const isoDay = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

function dates(query) {
  if (/^\d{4}-\d{2}-\d{2}$/.test(query)) {
    const time = Date.parse(`${query}T00:00:00Z`);
    return query >= '1900-01-01' && query <= '2200-12-31' && Number.isFinite(time) && new Date(time).toISOString().slice(0, 10) === query ? [{ id: query, label: `Use ${query}` }] : [];
  }
  return [{ days: 0, label: 'Today' }, { days: 1, label: 'Tomorrow' }, { days: 7, label: 'In one week' }].map(({ days, label }) => {
    const date = new Date(); date.setDate(date.getDate() + days);
    const id = isoDay(date);
    return { id, label: `${label} · ${id}` };
  }).concat({ id: '', label: 'No due date' }).filter((option) => option.label.toLocaleLowerCase().includes(query.toLocaleLowerCase()));
}

/** Keyboard commands use the same task fields and save path as the visible form. */
export function bindCommands({ editors, panel, input, list, hint, canOpen, options, apply, needsBoard, commandLabel, allowedCommands = () => ['priority', 'board', 'project', 'deadline'] }) {
  let source = null, mode = 'command', choices = [], active = 0, generation = 0, busy = false, nextMode = null, nextQuery = '';
  const doc = input.ownerDocument;
  const highlight = () => {
    for (const [index, item] of [...list.children].entries()) item.setAttribute('aria-selected', String(index === active));
    if (choices[active]) {
      input.setAttribute('aria-activedescendant', list.children[active].id);
      list.children[active].scrollIntoView?.({ block: 'nearest' });
    } else input.removeAttribute('aria-activedescendant');
  };
  const close = ({ literal = false, restoreFocus = true } = {}) => {
    ++generation;
    const origin = source; source = null; nextMode = null; busy = false;
    panel.hidden = true; input.disabled = false;
    input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant');
    if (!origin) return;
    let caret = origin.caret;
    if (literal && mode === 'command' && origin.literal !== false) {
      origin.editor.setRangeText(input.value, caret, caret, 'end');
      caret += input.value.length;
      origin.editor.dispatchEvent(new doc.defaultView.Event('input', { bubbles: true }));
    }
    if (restoreFocus && origin.editor.isConnected && !origin.editor.matches(':disabled')) {
      origin.editor.focus(); origin.editor.setSelectionRange(caret, caret);
    }
  };
  const render = async () => {
    const request = ++generation, query = input.value.trim();
    choices = []; active = 0; list.replaceChildren(); input.removeAttribute('aria-activedescendant');
    hint.textContent = nextMode ? 'Choose a board first. Inbox supports priority, but due dates and projects need a board.' : '↑ ↓ to choose · Enter to confirm · Esc to return';
    try {
      let items;
      if (mode === 'command') {
        const token = query.split(/\s/)[0].toLocaleLowerCase();
        items = commands.filter((command) => allowedCommands().includes(command.id)).filter((command) => [command.token, ...(command.aliases || [])].some((alias) => alias.startsWith(token)) || command.label.toLocaleLowerCase().includes(query.toLocaleLowerCase())).map((command) => ({ ...command, label: `${command.token}  ${command.label}` }));
      } else if (mode === 'deadline') items = dates(query.toLocaleLowerCase());
      else {
        const values = await options(mode, Boolean(nextMode), query);
        items = values.filter((option) => option.label.toLocaleLowerCase().includes(query.toLocaleLowerCase()));
      }
      if (!source || request !== generation) return;
      choices = items;
      for (const [index, option] of choices.entries()) {
        const item = doc.createElement('li');
        item.id = `${list.id}-${index}`; item.setAttribute('role', 'option'); item.textContent = option.label;
        item.addEventListener('mousedown', (event) => event.preventDefault());
        item.addEventListener('click', () => { active = index; void choose(); });
        list.append(item);
      }
      if (!choices.length) {
        const empty = doc.createElement('li'); empty.textContent = mode === 'deadline' ? 'Enter a real date as YYYY-MM-DD, or try tomorrow.' : 'No matches';
        empty.setAttribute('role', 'presentation'); list.append(empty);
      }
      input.setAttribute('aria-expanded', 'true');
      panel.scrollIntoView?.({ block: 'nearest' });
      highlight();
    } catch (error) {
      if (source && request === generation) hint.textContent = error.message || 'Choices could not be loaded.';
    }
  };
  const show = (type, query = '') => {
    mode = type; panel.hidden = false; input.disabled = false; input.value = query;
    (commandLabel || doc.getElementById('command-label')).textContent = labels[mode]; input.placeholder = placeholders[mode];
    input.focus(); input.setSelectionRange(query.length, query.length);
    panel.scrollIntoView?.({ block: 'nearest' });
    void render();
  };
  async function choose() {
    if (busy || !choices[active]) return;
    const option = choices[active];
    if (mode === 'command') {
      const argument = input.value.trim().split(/\s+/).slice(1).join(' ');
      if (option.id === 'project' && needsBoard()) {
        nextMode = option.id; nextQuery = argument; show('board');
      } else show(option.id, argument);
      return;
    }
    if (mode === 'deadline' && option.id && needsBoard()) {
      nextMode = 'deadline'; nextQuery = option.id; show('board'); return;
    }
    busy = true; input.disabled = true;
    hint.textContent = 'Saving this choice…';
    const request = generation;
    try {
      await apply(mode, option.id);
      if (!source || request !== generation) return;
      if (nextMode === 'deadline') { await apply('deadline', nextQuery); if (source && request === generation) close(); }
      else if (nextMode) { const next = nextMode; nextMode = null; busy = false; show(next, nextQuery); }
      else close();
    } catch (error) {
      if (source && request === generation) { busy = false; input.disabled = false; hint.textContent = error.message || 'The change could not be saved.'; input.focus(); }
    }
  }
  for (const editor of editors) editor.addEventListener('keydown', (event) => {
    if (event.key !== '/' || event.isComposing || event.ctrlKey || event.altKey || event.metaKey || !canOpen() || editor.matches(':disabled')) return;
    const caret = editor.selectionStart;
    if (caret !== editor.selectionEnd || (caret > 0 && !/\s/.test(editor.value[caret - 1]))) return;
    event.preventDefault(); event.stopPropagation();
    source = { editor, caret }; nextMode = null; show('command', '/');
  });
  input.addEventListener('input', (event) => { if (!event.isComposing) void render(); });
  input.addEventListener('keydown', (event) => {
    if (event.isComposing) return;
    if (!['Escape', 'Enter', 'ArrowDown', 'ArrowUp'].includes(event.key)) return;
    event.preventDefault(); event.stopPropagation();
    if (event.key === 'Escape') close({ literal: true });
    else if (event.key === 'Enter') { if (!event.ctrlKey && !event.metaKey && !event.altKey) void choose(); }
    else if (choices.length) { active = (active + (event.key === 'ArrowDown' ? 1 : choices.length - 1)) % choices.length; highlight(); }
  });
  doc.addEventListener('focusin', (event) => { if (source && !panel.contains(event.target)) close({ restoreFocus: false }); });
  return {
    close,
    open: (type = 'command') => {
      if (!canOpen() || (type !== 'command' && !allowedCommands().includes(type))) return;
      const editor = editors[0];
      source = { editor, caret: editor.selectionEnd ?? editor.value.length, literal: false };
      nextMode = null; show(type);
    },
    get isOpen() { return Boolean(source); },
  };
}
