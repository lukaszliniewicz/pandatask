export const DRAFT_TTL = 24 * 60 * 60 * 1000;
export const pageUrl = (value) => {
  try {
    const url = new URL(value);
    return /^https?:$/.test(url.protocol) && !url.username && !url.password ? url.href : '';
  } catch { return ''; }
};
const escapeHtml = (value) => value.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
const paragraphs = (value) => value.trim().split(/\n\s*\n/).map((part) => `<p>${escapeHtml(part).replace(/\r?\n/g, '<br>')}</p>`).join('');

export function captureRequest(draft) {
  const name = draft.title.trim();
  if (!name || name.length > 255) throw new Error('Enter a title between 1 and 255 characters.');
  const page = pageUrl(draft.sourceUrl), reference = pageUrl(draft.referenceUrl);
  const description = (draft.note.trim() ? paragraphs(draft.note) : '') +
    (draft.includeSelection && draft.selectedText.trim() ? `<blockquote>${paragraphs(draft.selectedText)}</blockquote>` : '');
  const url = draft.includeUrl ? reference || page : '';
  const priority = draft.priority ?? 5;
  if (!Number.isInteger(priority) || priority < 1 || priority > 10) throw new Error('Choose a valid priority.');
  const deadline = draft.deadline || '';
  if (deadline && (deadline < '1900-01-01' || deadline > '2200-12-31' || !/^\d{4}-\d{2}-\d{2}$/.test(deadline) || !Number.isFinite(Date.parse(`${deadline}T00:00:00Z`)) || new Date(`${deadline}T00:00:00Z`).toISOString().slice(0, 10) !== deadline)) throw new Error('Choose a valid due date.');
  const projectId = draft.projectId ? Number(draft.projectId) : null;
  if (projectId !== null && (!Number.isSafeInteger(projectId) || projectId <= 0)) throw new Error('Choose a valid project.');
  const origin = draft.includeUrl && reference && page && reference !== page ? `<p>Source page: <a href="${escapeHtml(page)}">${escapeHtml(draft.sourceTitle || page)}</a></p>` : '';
  const body = { name, description: description + origin };
  if (draft.destination === 'inbox') {
    if (deadline || projectId) throw new Error('Choose a board to save a due date or project, or clear those details to use Inbox.');
    return { path: '/users/me/inbox', body: { ...body, capture_source: 'browser_extension', ...(priority !== 5 ? { priority } : {}),
      ...(url ? { source_url: url, source_title: draft.sourceTitle || name } : {}) } };
  }
  if (!draft.destination) throw new Error('Choose a destination.');
  return { path: `/boards/${encodeURIComponent(draft.destination)}/tasks`, body: {
    ...body, status: 'pending', priority, task_type: 'task',
    ...(deadline ? { deadline } : {}), ...(projectId ? { project_id: projectId } : {}),
    ...(url ? { attachment_type: 'link', attachment_url: url, attachment_filename: draft.sourceTitle || name } : {}),
  } };
}

export function restoreDraft(value, context, now = Date.now()) {
  return value && value.context === context && Number.isFinite(value.updatedAt) && now - value.updatedAt < DRAFT_TTL && now >= value.updatedAt ? value : null;
}

export function captureIntent(previous, request, now = Date.now()) {
  const fingerprint = JSON.stringify(request);
  if (previous?.fingerprint === fingerprint && now - previous.createdAt < DRAFT_TTL && now >= previous.createdAt) return previous;
  return { fingerprint, key: crypto.randomUUID(), createdAt: now };
}

export function captureReceipt(payload, siteUrl) {
  const task = payload.task;
  if (!task || !Number.isSafeInteger(Number(task.id)) || Number(task.id) <= 0) {
    throw new Error('The response did not confirm a created task. Your draft is kept; retry unchanged to check the result.');
  }
  const candidate = pageUrl(task.frontend_url);
  const url = candidate && new URL(candidate).origin === new URL(siteUrl).origin ? candidate : '';
  return { id: Number(task.id), url, name: typeof task.name === 'string' ? task.name : '' };
}
