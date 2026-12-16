// This script has no listeners, filesystem access or user-supplied code.
// capturePolicy is serialized by the native client immediately before this file.
for (const window of workspace.stackingOrder) {
    if (window.pid !== capturePolicy.pid
        || window.resourceClass.toLowerCase() !== capturePolicy.appId) continue;
    // Native screenshot overlays share the process but must never be activated
    // or otherwise changed by an editor/toolbar policy update.
    if (window.caption !== 'Pandatask Capture'
        && window.caption !== '[Fixture] Pandatask Capture — local only') continue;
    window.keepAbove = capturePolicy.above;
    window.noBorder = true;
    window.skipTaskbar = true;
    window.skipPager = true;
    // GTK cannot position a toplevel on Wayland. Recontain only this window
    // after its new size is committed; respect this display's panel work area.
    const area = workspace.clientArea(KWin.MaximizeArea, window);
    const frame = window.frameGeometry;
    if (area.width > 0 && area.height > 0 && frame.width > 0 && frame.height > 0) {
        const width = Math.min(frame.width, area.width);
        const height = Math.min(frame.height, area.height);
        const x = Math.max(area.x, Math.min(frame.x, area.x + area.width - width));
        const y = Math.max(area.y, Math.min(frame.y, area.y + area.height - height));
        if (x !== frame.x || y !== frame.y || width !== frame.width || height !== frame.height) {
            window.frameGeometry = { x, y, width, height };
        }
    }
    if (capturePolicy.activate) workspace.activeWindow = window;
    break;
}
