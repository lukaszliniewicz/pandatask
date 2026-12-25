// No listeners, activation, clipboard access or writes to window properties.
(() => {
  let window = workspace.activeWindow;
  let reason = window ? null : 'no_window';
  if (sourceRequest.reference) {
    const wanted = sourceRequest.reference;
    const windows = workspace.stackingOrder;
    window = null;
    for (let i = 0; i < Math.min(windows.length, 512); i++) {
      const candidate = windows[i];
      if (String(candidate.internalId) === wanted.id && candidate.pid === wanted.pid) {
        window = candidate;
        break;
      }
    }
    if (!window) reason = 'window_gone';
  }
  let result = null;
  if (window) {
    if (window.pid > 1 && window.pid !== sourceRequest.pid
        && String(window.desktopFileName) !== sourceRequest.appId
        && !window.deleted && !window.popupWindow && !window.inputMethod) {
      result = { reference: { id: String(window.internalId), pid: window.pid } };
      if (sourceRequest.details) {
        const app = String(window.desktopFileName || window.resourceClass || '');
        const caption = String(window.caption || '');
        result.application = app.length <= 4096 && !app.includes('/') ? app : null;
        result.caption = caption.length <= 4096 ? caption : null;
      }
      reason = null;
    } else if (window.pid === sourceRequest.pid
        || String(window.desktopFileName) === sourceRequest.appId) {
      reason = 'own_window';
    } else {
      reason = sourceRequest.reference ? 'window_gone' : 'no_window';
    }
  }
  // Where our own toolbar stands, so that it can return there after it was hidden.
  const reply = result || { unavailable: reason || 'no_window' };
  const all = workspace.stackingOrder;
  for (let i = 0; i < Math.min(all.length, 512); i++) {
    if (all[i].pid === sourceRequest.pid && String(all[i].caption) === sourceRequest.toolbar) {
      const frame = all[i].frameGeometry;
      const area = workspace.clientArea(KWin.MaximizeArea, all[i]);
      reply.toolbar = { x: Math.round(frame.x), y: Math.round(frame.y),
        // Its buttons unfold to the right unless the screen ends there.
        left: frame.x + frame.width > area.x + area.width };
    }
  }
  callDBus(sourceRequest.destination, sourceRequest.path, '__PANDATASK_SOURCE_INTERFACE__', 'Record', JSON.stringify(reply));
})();
