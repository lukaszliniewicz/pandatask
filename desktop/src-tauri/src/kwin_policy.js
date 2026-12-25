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
    // opened against the toolbar, on the toolbar's display, return a toolbar
    // that was hidden to its place, and otherwise only recontain the window
    // after its new size is committed. The panel's own position is left alone
    // afterwards, so it stays where it is dragged.
    const beside = capturePolicy.beside && toolbar && toolbar !== target ? toolbar : null;
    const frame = target.frameGeometry;
    // The toolbar shows only its middle. The rest may hang over a screen edge.
    const empty = capturePolicy.toolbarMargin;
    const margin = target === toolbar ? empty : 0;
    const place = capturePolicy.place;
    // The display it stood on may be gone by now.
    const screen = place ? workspace.screens.find((candidate) => {
        const { x, y, width, height } = candidate.geometry;
        const middleX = place.x + frame.width / 2;
        const middleY = place.y + frame.height / 2;
        return middleX >= x && middleX < x + width && middleY >= y && middleY < y + height;
    }) : null;
    const area = screen
        ? workspace.clientArea(KWin.MaximizeArea, screen, workspace.currentDesktop)
        : workspace.clientArea(KWin.MaximizeArea, beside || target);
    if (area.width > 0 && area.height > 0 && frame.width > 0 && frame.height > 0) {
        const width = Math.min(frame.width, area.width + 2 * margin);
        const height = Math.min(frame.height, area.height);
        let x = screen ? place.x : frame.x;
        let y = screen ? place.y : frame.y;
        if (beside) {
            const gap = 8;
            const around = beside.frameGeometry;
            const anchor = { x: around.x + empty, y: around.y, width: around.width - 2 * empty, height: around.height };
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
        x = Math.max(area.x - margin, Math.min(x, area.x + area.width - width + margin));
        y = Math.max(area.y, Math.min(y, area.y + area.height - height));
        if (x !== frame.x || y !== frame.y || width !== frame.width || height !== frame.height) {
            target.frameGeometry = { x, y, width, height };
        }
    }
    if (capturePolicy.activate) workspace.activeWindow = target;
    // Our toolbar had the keyboard only for a moment. Give it back, unless
    // another window has it by now.
    const source = capturePolicy.returnTo;
    if (source && toolbar && workspace.activeWindow === toolbar) {
        const window = workspace.stackingOrder.find((candidate) =>
            String(candidate.internalId) === source.id && candidate.pid === source.pid);
        if (window && !window.deleted && !window.minimized) workspace.activeWindow = window;
    }
}
