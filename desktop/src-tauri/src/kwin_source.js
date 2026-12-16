// No listeners, activation, clipboard access or writes to window properties.
(() => {
  let window = workspace.activeWindow;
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
  }
  let result = null;
  if (window && window.pid > 1 && window.pid !== sourceRequest.pid
      && String(window.desktopFileName) !== sourceRequest.appId
      && !window.deleted && !window.popupWindow && !window.inputMethod) {
    result = { reference: { id: String(window.internalId), pid: window.pid } };
    if (sourceRequest.details) {
      const app = String(window.desktopFileName || window.resourceClass || '');
      const caption = String(window.caption || '');
      result.application = app.length <= 4096 && !app.includes('/') ? app : null;
      result.caption = caption.length <= 4096 ? caption : null;
    }
  }
  callDBus(sourceRequest.destination, sourceRequest.path, '__PANDATASK_SOURCE_INTERFACE__', 'Record', JSON.stringify(result));
})();
