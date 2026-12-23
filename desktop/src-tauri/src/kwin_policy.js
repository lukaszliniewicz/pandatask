// This script has no listeners, filesystem access or user-supplied code.
// capturePolicy is serialized by the native client immediately before this file.
let target = null;
let toolbar = null;
for (const window of workspace.stackingOrder) {
    if (window.pid !== capturePolicy.pid
        || window.resourceClass.toLowerCase() !== capturePolicy.appId) continue;
    // Native screenshot overlays share the process but must never be activated
    // or otherwise changed by a toolbar or panel policy update.
    if (window.caption === capturePolicy.caption) target = window;
    if (window.caption === capturePolicy.toolbarCaption) toolbar = window;
}
if (target) {
    target.keepAbove = capturePolicy.above;
    target.noBorder = true;
    target.skipTaskbar = true;
    target.skipPager = true;
    // GTK cannot position a toplevel on Wayland. Place a panel that has just
    // opened against the toolbar, on the toolbar's display, and otherwise only
    // recontain the window after its new size is committed. The panel's own
    // position is left alone afterwards, so it stays where it is dragged.
    const beside = capturePolicy.beside && toolbar && toolbar !== target ? toolbar : null;
    const area = workspace.clientArea(KWin.MaximizeArea, beside || target);
    const frame = target.frameGeometry;
    if (area.width > 0 && area.height > 0 && frame.width > 0 && frame.height > 0) {
        const width = Math.min(frame.width, area.width);
        const height = Math.min(frame.height, area.height);
        let x = frame.x;
        let y = frame.y;
        if (beside) {
            const gap = 8;
            const anchor = beside.frameGeometry;
            const below = anchor.y + anchor.height + gap;
            const above = anchor.y - gap - height;
            const right = anchor.x + anchor.width + gap;
            const left = anchor.x - gap - width;
            const onRight = anchor.x + anchor.width / 2 > area.x + area.width / 2;
            if (below + height <= area.y + area.height || above >= area.y) {
                y = below + height <= area.y + area.height ? below : above;
                x = onRight ? anchor.x + anchor.width - width : anchor.x;
            } else {
                // Too tall for the space over or under it: stand next to it.
                x = onRight ? left : right;
                y = anchor.y;
            }
        }
        x = Math.max(area.x, Math.min(x, area.x + area.width - width));
        y = Math.max(area.y, Math.min(y, area.y + area.height - height));
        if (x !== frame.x || y !== frame.y || width !== frame.width || height !== frame.height) {
            target.frameGeometry = { x, y, width, height };
        }
    }
    if (capturePolicy.activate) workspace.activeWindow = target;
}
