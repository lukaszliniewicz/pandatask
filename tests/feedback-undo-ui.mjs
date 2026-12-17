import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const webpack = require('webpack');
const sass = require('sass');
const { chromium } = require('playwright');
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-feedback-undo-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/feedback-undo.jsx'),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'] },
	module: { rules: [{
		test: /\.[jt]sx?$/,
		exclude: /node_modules/,
		use: { loader: require.resolve('babel-loader'), options: {
			babelrc: false,
			configFile: false,
			presets: [require.resolve('@babel/preset-react'), require.resolve('@babel/preset-typescript')],
		} },
	}, { test: /\.scss$/, type: 'asset/source' }, { test: /\.css$/, type: 'asset/source' }] },
});
await new Promise((resolve, reject) => compiler.run((error, stats) => {
	compiler.close(() => {});
	if (error || stats.hasErrors()) reject(error || new Error(stats.toString({ all: false, errors: true })));
	else resolve();
}));
const css = sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: ['legacy-js-api'] }).css;
await fs.writeFile(path.join(output, 'fixture.css'), css);
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask feedback and undo acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><header><h1>Host page title</h1></header><div id="root"></div><script src="fixture.js"></script></html>`);
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Cache-Control', 'no-store');
	response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
	try { response.end(await fs.readFile(path.join(output, filename))); }
	catch { response.writeHead(404).end(); }
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const errors = [];
// Every wait for something that should happen uses this: a busy CI runner can
// be several times slower than a workstation. Checks that something does NOT
// happen keep their short fixed pauses: a slow runner can only make those pass.
const WAIT = 20000;
// PANDATASK_UI_CPU_THROTTLE=4 (or higher) slows the page's CPU as a busy CI
// runner does, to find waits that only hold on a fast machine.
const cpuThrottle = Number(process.env.PANDATASK_UI_CPU_THROTTLE || 0);
const throttle = async (target) => {
	if (cpuThrottle > 1) await (await target.context().newCDPSession(target)).send('Emulation.setCPUThrottlingRate', { rate: cpuThrottle });
};

const liveText = (page) => page.evaluate(() => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' '));
const waitLive = async (page, text) => {
	await page.waitForFunction((expected) => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' ').includes(expected), text, { timeout: WAIT });
};
const isActive = (locator) => locator.evaluate((el) => el === document.activeElement);
// Focus reaches its final target within a few polls; the focus watch separately
// proves it never rested on <body> on the way.
const becomesActive = async (locator, timeout = WAIT) => {
	const end = Date.now() + timeout;
	while (Date.now() < end) {
		if (await isActive(locator)) return true;
		await new Promise((resolve) => setTimeout(resolve, 50));
	}
	return isActive(locator);
};
const activeInfo = (page) => page.evaluate(() => {
	const el = document.activeElement;
	return { tag: el?.tagName, text: el?.textContent?.trim(), label: el?.getAttribute('aria-label'), taskId: el?.closest?.('[data-task-id]')?.getAttribute('data-task-id'), className: el?.className };
});
// Undo by keyboard is Ctrl+Z (Cmd+Z on Apple platforms; the browser here is
// Linux Chromium), from wherever focus is unless it is in an editable field.
const UNDO_KEY = 'Control+z';
const shot = async (page, name) => {
	await page.screenshot({ path: path.join(output, name) });
};
// Records every moment focus rests on <body> or nowhere: on each animation frame
// and after each focusout. A screen reader announces that drop, so it must
// never happen between an action and its final focus target.
const startFocusWatch = (page) => page.evaluate(() => {
	window.focusLost = [];
	// Armed by the first focus, so the page's own start-up (nothing focused yet) is not counted.
	let armed = false;
	const sample = (why) => {
		const active = document.activeElement;
		if (armed && (!active || active === document.body || active === document.documentElement)) window.focusLost.push(`${why}; history: ${history.join(' > ')}`);
	};
	const describe = (node) => node ? `${node.tagName}.${String(node.className).split(' ')[0]}[${node.getAttribute?.('aria-label') || (node.textContent || '').trim().slice(0, 30)}]` : 'none';
	let lastFocused = 'start';
	const history = [];
	const note = (type, node) => { history.push(`${type} ${describe(node)}${node?.isConnected === false ? ' (gone)' : ''}`); if (history.length > 6) history.shift(); };
	document.addEventListener('focusin', (event) => { armed = true; lastFocused = describe(event.target); note('in', event.target); }, true);
	document.addEventListener('focusout', (event) => { lastFocused = describe(event.target); note('out', event.target); window.setTimeout(() => sample(`after focusout of ${lastFocused}`), 0); }, true);
	const frame = () => { sample(`frame, last focus ${lastFocused}; history: ${history.join(' > ')}`); window.requestAnimationFrame(frame); };
	window.requestAnimationFrame(frame);
});
const assertFocusNeverLost = async (page, label) => {
	const lost = await page.evaluate(() => { const log = window.focusLost.splice(0); return log; });
	assert.deepEqual(lost, [], `${label}: focus rested on <body> or nowhere: ${[...new Set(lost)].slice(0, 2).join(' | ')}`);
};
// Ctrl+Z picks among the toasts React has rendered: wait for each toast a
// step raises before pressing, or the press reaches an older one.
const toastShown = (target, text) => target.locator('.pandat69-ui-toast', { hasText: text }).last().waitFor({ timeout: WAIT });
// A keyboard drag announces where the card is over: press one arrow at a
// time and read each announcement, rather than pressing on a timer.
const dragOver = async (target, key, text) => {
	for (let i = 0; i < 10; i += 1) {
		const before = await liveText(target);
		if (before.includes(text)) return;
		await target.keyboard.press(key);
		await target.waitForFunction((previous) => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' ') !== previous, before, { timeout: 3000 }).catch(() => {});
	}
	assert.ok((await liveText(target)).includes(text), `The keyboard drag reached: ${text}`);
};
const menuItem = (page, name) => page.getByRole('menuitemradio', { name }).or(page.getByRole('menuitem', { name }));

let page;
try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await throttle(page);
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'Feedback and undo fixture' }).waitFor({ timeout: WAIT });

	// The announcer exists in the DOM before any message, and the visible
	// toast region is the non-live one.
	const announcerOnLoad = await page.evaluate(() => document.querySelectorAll('[aria-live="polite"][aria-atomic="true"]').length > 0);
	assert.equal(announcerOnLoad, true, 'A polite atomic live region exists before the first toast.');
	const visibleRegionLive = await page.evaluate(() => document.querySelector('.pandat69-ui-toast-region')?.getAttribute('role') ?? null);
	assert.equal(visibleRegionLive, null, 'The visible toast region carries no live role.');

	const openSection = page.locator('section[aria-label="Open tasks"]');
	await startFocusWatch(page);

	// Status change: toast, Undo by keyboard, focus back on the status control.
	const row1 = openSection.locator('[data-task-id="1"]');
	const statusTrigger1 = row1.locator('button[aria-label^="Status:"]');
	await statusTrigger1.click();
	await menuItem(page, 'In progress').click();
	await waitLive(page, 'Moved “Prepare the newsletter” to In progress.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'in-progress');
	assert.equal(await becomesActive(statusTrigger1), true, 'A status change keeps focus on its row control.');
	await waitLive(page, 'Moved “Prepare the newsletter” to In progress. Undo with Ctrl+Z.');
	const statusToast = page.locator('.pandat69-ui-toast', { hasText: 'Moved “Prepare the newsletter”' });
	assert.match(await statusToast.innerText(), /Undo\s*with Ctrl\+Z/, 'The toast shows the Undo shortcut.');
	assert.equal(await statusToast.getByRole('button', { name: 'Undo' }).getAttribute('aria-keyshortcuts'), 'Control+Z');
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'pending');
	await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label')?.startsWith('Status:'), null, { timeout: WAIT });
	assert.equal((await activeInfo(page)).taskId, '1', 'Undo returns focus to the restored row control.');
	await assertFocusNeverLost(page, 'Status change and Undo');

	// Archive: no row left, focus on the neighbour row, Undo restores it.
	const row2 = openSection.locator('[data-task-id="2"]');
	await row2.getByRole('button', { name: 'Task actions' }).click();
	await page.getByRole('menuitem', { name: 'Archive' }).click();
	await waitLive(page, 'Archived “Book the village hall”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(2).archived), 1);
	await page.waitForFunction(() => !document.querySelector('section[aria-label="Open tasks"] [data-task-id="2"]'), null, { timeout: WAIT });
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '3', null, { timeout: WAIT });
	assert.equal((await activeInfo(page)).taskId, '3', 'Archiving moves focus to the neighbour row.');
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Book the village hall”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(2).archived), 0);
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '2', null, { timeout: WAIT });
	assert.match((await activeInfo(page)).className, /pandat69-compact-title/, 'Undo focuses the restored row title.');
	await assertFocusNeverLost(page, 'Archive and Undo');

	// The same message again is announced again (clear, then set).
	await openSection.locator('[data-task-id="2"]').getByRole('button', { name: 'Task actions' }).click();
	await page.getByRole('menuitem', { name: 'Archive' }).click();
	await waitLive(page, 'Archived “Book the village hall”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(2).archived), 1);
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Book the village hall”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(2).archived), 0);

	// Unarchive: toast with Undo, focus on the next archived row.
	const archivedSection = page.locator('section[aria-label="Archived tasks"]');
	await archivedSection.locator('[data-task-id="6"]').getByRole('button', { name: 'Task actions' }).click();
	await page.getByRole('menuitem', { name: 'Restore' }).click();
	await waitLive(page, 'Unarchived “Archived circular”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(6).archived), 0);
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '7', null, { timeout: WAIT });
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Archived circular”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(6).archived), 1);
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '6', null, { timeout: WAIT });

	// Complete: the toast offers Reopen (reopening needs a reason), and the
	// reopen dialog completes the round trip.
	await page.locator('section[aria-label="Open tasks"] [data-task-id="1"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'Done').click();
	const completeDialog = page.getByRole('dialog', { name: 'Complete task' });
	await completeDialog.waitFor({ timeout: WAIT });
	assert.notEqual((await activeInfo(page)).tag, 'BODY', 'The completion dialog takes focus.');
	// Task 1 has three unchecked checklist items, so the dialog lists
	// them and the primary action becomes "Complete anyway" (I-09).
	await completeDialog.getByRole('button', { name: 'Complete anyway' }).waitFor({ timeout: WAIT });
	assert.match(await completeDialog.textContent(), /3 checklist items are still open\./, 'The completion dialog lists the open checklist items.');
	await completeDialog.getByRole('button', { name: 'Complete anyway' }).click();
	await completeDialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Completed “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'done');
	// Focus settles within a few polls after the dialog closes and the row leaves the list.
	await page.waitForFunction(() => document.activeElement && document.activeElement !== document.body, null, { timeout: WAIT });
	await page.waitForTimeout(300);
	assert.notEqual((await activeInfo(page)).tag, 'BODY', 'Focus is not dropped to the page body after completion.');
	await waitLive(page, 'Completed “Prepare the newsletter”. Reopen with Ctrl+Z.');
	// Raised inside the completion dialog, which then closed: the message is
	// handed to the page's own announcer, and the toast now belongs to the
	// page, so it shows the shortcut.
	await page.waitForFunction(() => [...document.querySelectorAll('[data-pandatask-live-layer] > [role="status"]')]
		.some((region) => region.textContent.includes('Completed “Prepare the newsletter”. Reopen with Ctrl+Z.')), null, { timeout: WAIT });
	assert.equal(await page.locator('.pandat69-ui-toast', { hasText: 'Completed “Prepare the newsletter”.' }).locator('.pandat69-ui-toast-shortcut').count(), 1,
		'A toast raised in a dialog that has closed offers the shortcut on the page.');
	const reopenButton = page.locator('.pandat69-ui-toast').getByRole('button', { name: 'Reopen' });
	await reopenButton.focus();
	await page.keyboard.press('Enter');
	const reopenDialog = page.getByRole('dialog', { name: /Reopen:/ });
	await reopenDialog.waitFor({ timeout: WAIT });
	await reopenDialog.getByLabel('Reason').fill('Completed too soon.');
	await reopenDialog.getByRole('button', { name: 'Reopen task' }).click();
	await reopenDialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Reopened “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'pending');
	assert.equal(await page.locator('.pandat69-ui-toast').getByRole('button', { name: 'Undo' }).count(), 0, 'Reopening offers no Undo.');
	await assertFocusNeverLost(page, 'Complete, Reopen from the toast, and reopen');

	// Completing a second task and cancelling the reopen dialog: focus lands on a
	// row or the board heading, never on the vanished toast, <body> or the container.
	await page.locator('section[aria-label="Open tasks"] [data-task-id="2"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'Done').click();
	const completeAgain = page.getByRole('dialog', { name: 'Complete task' });
	await completeAgain.waitFor({ timeout: WAIT });
	await completeAgain.getByRole('button', { name: 'Complete task' }).click();
	await completeAgain.waitFor({ state: 'detached' });
	await waitLive(page, 'Completed “Book the village hall”.');
	await page.waitForFunction(() => document.activeElement && document.activeElement !== document.body, null, { timeout: WAIT });
	await page.keyboard.press(UNDO_KEY);
	await page.getByRole('dialog', { name: /Reopen:/ }).waitFor({ timeout: WAIT });
	await page.keyboard.press('Escape');
	await page.getByRole('dialog', { name: /Reopen:/ }).waitFor({ state: 'detached' });
	await page.waitForFunction(() => {
		const active = document.activeElement;
		return active && active !== document.body && !active.classList.contains('pandat69-container') && !active.closest('.pandat69-ui-toast');
	}, null, { timeout: WAIT });

	await assertFocusNeverLost(page, 'Complete, Reopen from the toast, then cancel the reopen dialog');

	// Checklist delete: no dialog, Undo restores the item at its position.
	const checklist = page.locator('section[aria-label="Checklist"]');
	const deleteEmail = checklist.getByRole('button', { name: 'Delete checklist item: Send test email', exact: true });
	await deleteEmail.focus();
	await page.keyboard.press('Enter');
	await waitLive(page, 'Deleted checklist item “Send test email”.');
	assert.equal(await page.locator('dialog[open]').count(), 0, 'Checklist delete shows no dialog.');
	assert.deepEqual(await page.evaluate(() => window.feedbackFixture.getTask(1).checklist.map((item) => item.id)), ['c1', 'c3']);
	await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'Delete checklist item: Schedule delivery', null, { timeout: WAIT });
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Send test email”.');
	assert.deepEqual(await page.evaluate(() => window.feedbackFixture.getTask(1).checklist.map((item) => item.id)), ['c1', 'c2', 'c3']);
	await page.waitForFunction(() => document.activeElement?.getAttribute('aria-label') === 'Delete checklist item: Send test email', null, { timeout: WAIT });

	// An Undo that cannot be carried out (the checklist changed elsewhere
	// in the meantime, so the restore is refused) says what happened and
	// what to do instead, with no empty "Try again" (I-22).
	const deleteLinksItem = checklist.getByRole('button', { name: 'Delete checklist item: Check links', exact: true });
	await deleteLinksItem.focus();
	await page.keyboard.press('Enter');
	await waitLive(page, 'Deleted checklist item “Check links”.');
	assert.deepEqual(await page.evaluate(() => window.feedbackFixture.getTask(1).checklist.map((item) => item.id)), ['c2', 'c3']);
	const versionAfterDelete = await page.evaluate(() => window.feedbackFixture.getTask(1).checklist_version);
	await page.evaluate(() => window.feedbackFixture.serverPatch(1, { checklist_version: 999 }));
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, "Couldn't restore “Check links”: the checklist has changed since. Add it again from the checklist.");
	assert.doesNotMatch(await page.locator('.pandat69-ui-toast', { hasText: 'Check links' }).last().innerText(), /Try again/, 'A refused Undo offers no retry it cannot carry out.');
	await page.evaluate((version) => {
		window.feedbackFixture.serverPatch(1, { checklist_version: version });
	}, versionAfterDelete);
	await page.evaluate(() => window.feedbackFixture.refetch());

	// Kanban keyboard move onto another card: toast, Undo, focus on the
	// moved card's drag handle (the card itself is not focusable, I-21).
	const kanban = page.locator('section[aria-label="Kanban"]');
	const card3Handle = kanban.locator('[data-task-id="3"] .pandat69-kanban-drag-handle');
	await card3Handle.focus();
	await page.keyboard.press('Space');
	await dragOver(page, 'ArrowLeft', 'over the task Prepare the newsletter');
	await page.keyboard.press('Space');
	await waitLive(page, 'Moved “Review the budget” under “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).parent_task_id), 1);
	await page.waitForFunction(() => document.activeElement?.classList?.contains('pandat69-kanban-drag-handle') && document.activeElement?.closest?.('[data-task-id="3"]'), null, { timeout: WAIT });
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Review the budget”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).parent_task_id), 0);
	await page.waitForFunction(() => document.activeElement?.classList?.contains('pandat69-kanban-drag-handle') && document.activeElement?.closest?.('[data-task-id="3"]'), null, { timeout: WAIT });

	// The same move in Kanban focus mode, undone from the toast's button. The
	// viewport sits under <body> and every board behind it is inert, so focus
	// must come back inside the viewport and never rest on <body> (I-02).
	await page.getByRole('button', { name: 'Kanban focus mode', exact: true }).click();
	const viewport = page.locator('[data-pandatask-kanban-viewport="active"]');
	await viewport.waitFor({ timeout: WAIT });
	await page.evaluate(() => { window.focusLost = []; });
	await viewport.locator('[data-task-id="3"] .pandat69-kanban-drag-handle').focus();
	await page.keyboard.press('Space');
	await dragOver(page, 'ArrowLeft', 'over the task Prepare the newsletter');
	await page.keyboard.press('Space');
	await waitLive(page, 'Moved “Review the budget” under “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).parent_task_id), 1);
	await page.locator('.pandat69-ui-toast', { hasText: 'Moved “Review the budget” under' }).getByRole('button', { name: 'Undo' }).click();
	await waitLive(page, 'Restored “Review the budget”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).parent_task_id), 0);
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-pandatask-kanban-viewport="active"]'), null, { timeout: WAIT });
	await assertFocusNeverLost(page, 'Kanban focus mode move and Undo from the toast');
	// With nothing focused when the toast appeared, Undo from its button
	// still lands in the viewport, not on an inert board behind it.
	await page.evaluate(() => {
		window.probeUndone = false;
		document.activeElement?.blur();
		window.feedbackFixture.toast('Probe moved.', { onUndo: () => { window.probeUndone = true; } });
	});
	await page.locator('.pandat69-ui-toast', { hasText: 'Probe moved.' }).getByRole('button', { name: 'Undo' }).click();
	assert.equal(await page.evaluate(() => window.probeUndone === true), true);
	assert.equal(await page.evaluate(() => Boolean(document.activeElement?.closest?.('[data-pandatask-kanban-viewport="active"]'))), true, 'Undo with no control to return to lands in the Kanban viewport.');
	// The heading fallback, even scoped to the board behind, lands there too.
	const fallbackInViewport = await page.evaluate(() => {
		document.activeElement?.blur();
		window.feedbackFixture.focusHeadingIfFocusLost(document.querySelector('main.pandat69-container'));
		return Boolean(document.activeElement?.closest?.('[data-pandatask-kanban-viewport="active"]'));
	});
	assert.equal(fallbackInViewport, true, 'The heading fallback lands in the Kanban viewport, not on the inert board.');
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('[data-pandatask-kanban-viewport="active"]'), null, { timeout: WAIT });
	await page.evaluate(() => { window.probeUndone = false; window.focusLost = []; });

	// Board move through the lifecycle hook: Undo moves back, keeping the project.
	await page.getByRole('button', { name: 'Move Review the budget to the other board' }).click();
	await waitLive(page, 'Moved “Review the budget”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).board_name), 'other');
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Review the budget”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).board_name), 'fixture');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).project_id), 7);

	// A move that reset values or added the board owner cannot be undone by a
	// move back: the toast says what changed and offers no Undo (I-01).
	await page.evaluate(() => window.feedbackFixture.serverPatch(3, { status: 'in-progress' }));
	await page.getByRole('button', { name: 'Move Review the budget to my board, resetting values' }).click();
	await waitLive(page, 'Moved “Review the budget”. Its status was reset to Pending and the board’s owner was added to the people assigned.');
	const resetToast = page.locator('.pandat69-ui-toast', { hasText: 'Its status was reset to Pending' });
	assert.equal(await resetToast.getByRole('button').count(), 0, 'A move that reset values offers no Undo.');
	const movesBefore = await page.evaluate(() => window.feedbackFixture.requests.filter((request) => request.path === 'tasks/3/move').length);
	await page.keyboard.press(UNDO_KEY);
	await page.waitForTimeout(300);
	assert.equal(await page.evaluate(() => window.feedbackFixture.requests.filter((request) => request.path === 'tasks/3/move').length), movesBefore, 'Ctrl+Z does not move it back either.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(3).board_name), 'user_8');
	await page.evaluate(() => window.feedbackFixture.serverPatch(3, { board_name: 'fixture', status: 'in-progress', assigned_users: [] }));
	await page.evaluate(() => window.feedbackFixture.refetch());

	// Ctrl+Z in an editable field is the field's own text undo, never the toast's.
	const search = page.getByRole('searchbox', { name: 'Search tasks' });
	// Registered after the toast provider's listener, so it sees whether
	// that listener took the key (preventDefault) or left it to the field.
	await page.evaluate(() => {
		window.probeUndone = false;
		window.addEventListener('keydown', (event) => { if (event.key === 'z') window.lastUndoKeyTaken = event.defaultPrevented; });
	});
	await page.getByRole('button', { name: 'Show probe toast' }).click();
	await search.click();
	await search.pressSequentially('abc');
	await page.keyboard.press(UNDO_KEY);
	await page.waitForTimeout(200);
	assert.equal(await page.evaluate(() => window.probeUndone === true), false, 'Ctrl+Z in a text field does not run Undo.');
	assert.equal(await page.evaluate(() => window.lastUndoKeyTaken), false, 'Ctrl+Z in a text field is left to the field’s own undo.');
	await toastShown(page, 'Probe done.');
	assert.equal(await page.locator('.pandat69-ui-toast', { hasText: 'Probe done.' }).count(), 1);
	await page.getByRole('button', { name: 'Show probe toast' }).focus();
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.probeUndone === true, null, { timeout: WAIT });
	assert.equal(await page.evaluate(() => window.lastUndoKeyTaken), true, 'Ctrl+Z outside a field is taken by Undo.');
	await search.fill('');

	// The same in a field inside a host page's open shadow root: the
	// document listener sees the host element, so the composed path (and
	// the deepest active element) must find the field (I-22).
	await page.evaluate(() => { window.probeUndone = false; });
	await page.getByRole('button', { name: 'Show probe toast' }).click();
	await toastShown(page, 'Probe done.');
	await page.evaluate(() => window.feedbackFixture.focusShadowField());
	await page.keyboard.type('shadowtext');
	await page.keyboard.press(UNDO_KEY);
	await page.waitForTimeout(250);
	assert.equal(await page.evaluate(() => window.probeUndone === true), false, 'Ctrl+Z in a shadow-root field does not run Undo.');
	assert.equal(await page.evaluate(() => window.lastUndoKeyTaken), false, 'Ctrl+Z in a shadow-root field is left to the field’s own undo.');
	await page.getByRole('button', { name: 'Show probe toast' }).focus();
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.probeUndone === true, null, { timeout: WAIT });

	// The heading fallback stays inside the member's board: never the host
	// page's own heading, at once (no wait on <body>) and without scrolling.
	const fallback = await page.evaluate(async () => {
		const board = document.querySelector('main.pandat69-container');
		const scrollBefore = window.scrollY;
		const lost = document.createElement('button');
		board.append(lost);
		lost.focus({ preventScroll: true });
		lost.remove();
		window.feedbackFixture.focusHeadingIfFocusLost(board);
		const now = document.activeElement?.textContent;
		// Armed while focus is still held: it lands the moment the focused
		// control goes, and does nothing while the member is elsewhere.
		const held = document.createElement('button');
		board.append(held);
		held.focus({ preventScroll: true });
		window.feedbackFixture.focusHeadingIfFocusLost(board);
		held.remove();
		await new Promise((resolve) => setTimeout(resolve, 0));
		const afterRemoval = document.activeElement?.textContent;
		const searchBox = document.querySelector('input[type="search"]');
		const other = document.createElement('button');
		board.append(other);
		searchBox.focus({ preventScroll: true });
		window.feedbackFixture.focusHeadingIfFocusLost(board);
		other.remove();
		await new Promise((resolve) => setTimeout(resolve, 0));
		return { now, afterRemoval, member: document.activeElement === searchBox, scrolled: window.scrollY !== scrollBefore };
	});
	assert.equal(fallback.now, 'Feedback and undo fixture', 'Lost focus lands on the board heading at once, not the host page heading.');
	assert.equal(fallback.afterRemoval, 'Feedback and undo fixture', 'A watched loss lands on the board heading.');
	assert.equal(fallback.member, true, 'The fallback leaves focus the member placed elsewhere.');
	assert.equal(fallback.scrolled, false, 'The fallback does not scroll the page.');
	await page.evaluate(() => { window.focusLost = []; });

	// No focus theft: a completion whose row leaves the list only after a slow
	// refetch, and an Undo whose request is slow, leave focus in the search
	// field the member moved to meanwhile.
	await openSection.locator('[data-task-id="3"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'Done').click();
	const slowComplete = page.getByRole('dialog', { name: 'Complete task' });
	await slowComplete.waitFor({ timeout: WAIT });
	await page.waitForFunction(() => {
		const button = [...document.querySelectorAll('dialog[open] button')].find((item) => item.textContent.trim() === 'Complete task');
		return button && button.getAttribute('aria-disabled') !== 'true' && button.getAttribute('aria-busy') !== 'true';
	}, null, { timeout: WAIT });
	// Only the refetch after completion is slow.
	await page.evaluate(() => { window.feedbackFixture.latency.get = 900; });
	await slowComplete.getByRole('button', { name: 'Complete task' }).click();
	await slowComplete.waitFor({ state: 'detached', timeout: WAIT });
	await search.click();
	await search.pressSequentially('bud');
	await page.waitForFunction(() => !document.querySelector('section[aria-label="Open tasks"] [data-task-id="3"]'), null, { timeout: WAIT });
	await page.waitForTimeout(200);
	assert.equal(await isActive(search), true, 'Focus moved to the search field stays there when the completed row leaves.');
	assert.equal(await search.inputValue(), 'bud');
	await page.evaluate(() => { window.feedbackFixture.latency.get = 20; window.feedbackFixture.latency.post = 700; });
	const status7 = page.locator('section[aria-label="Archived tasks"] [data-task-id="7"] button[aria-label^="Status:"]');
	await search.fill('');
	await status7.click();
	await menuItem(page, 'In progress').click();
	await waitLive(page, 'Moved “Second archived circular” to In progress.');
	await page.keyboard.press(UNDO_KEY);
	await search.click();
	await search.pressSequentially('get');
	await waitLive(page, 'Restored “Second archived circular”.');
	await page.waitForTimeout(400);
	assert.equal(await isActive(search), true, 'Focus moved to the search field stays there when a slow Undo lands.');
	assert.equal(await search.inputValue(), 'get');
	await page.evaluate(() => { window.feedbackFixture.latency.post = 25; });
	await search.fill('');

	// A status Undo after the task was completed elsewhere: the server refuses
	// (only a reopen leaves Done), and the toast says so with no "Try again".
	await status7.click();
	await menuItem(page, 'In progress').click();
	await waitLive(page, 'Moved “Second archived circular” to In progress.');
	await page.evaluate(() => window.feedbackFixture.serverPatch(7, { status: 'done' }));
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, '“Second archived circular” has been completed since. Reopen it first to change its status.');
	assert.doesNotMatch(await liveText(page), /Try again/);
	await page.evaluate(() => window.feedbackFixture.serverPatch(7, { status: 'pending' }));
	await page.evaluate(() => window.feedbackFixture.refetch());

	// Board Focus mode makes the page behind it inert; the toast layer stays
	// live: archiving is announced and Undo works by click and by Ctrl+Z.
	const focusBoard = page.locator('section[aria-label="Focus mode board"]');
	await focusBoard.getByRole('button', { name: 'Focus mode', exact: true }).click();
	await page.waitForFunction(() => document.querySelector('.pandat69-viewport-shell')?.parentElement === document.body, null, { timeout: WAIT });
	await page.evaluate(() => { window.focusLost = []; });
	assert.equal(await page.evaluate(() => Boolean(document.getElementById('root').inert)), true, 'The page behind Focus mode is inert.');
	assert.equal(await page.evaluate(() => Boolean(document.querySelector('[aria-live="polite"][aria-atomic="true"]').closest('[inert]'))), false, 'The announcer is not inert in Focus mode.');
	await focusBoard.locator('[data-task-id="50"]').getByRole('button', { name: 'Task actions' }).click();
	await page.getByRole('menuitem', { name: 'Archive' }).click();
	await waitLive(page, 'Archived “Order the banners”. Undo with Ctrl+Z.');
	assert.equal(await page.evaluate(() => Boolean(document.querySelector('.pandat69-ui-toast-region').closest('[inert]'))), false, 'The toast is not inert in Focus mode.');
	await page.locator('.pandat69-ui-toast', { hasText: 'Archived “Order the banners”' }).getByRole('button', { name: 'Undo' }).click();
	await waitLive(page, 'Restored “Order the banners”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(50).archived), 0, 'Undo by click works in Focus mode.');
	await focusBoard.locator('[data-task-id="50"]').waitFor({ timeout: WAIT });
	await focusBoard.locator('[data-task-id="50"]').getByRole('button', { name: 'Task actions' }).click();
	await page.getByRole('menuitem', { name: 'Archive' }).click();
	await waitLive(page, 'Archived “Order the banners”.');
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '51', null, { timeout: WAIT });
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Order the banners”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(50).archived), 0, 'Undo by Ctrl+Z works in Focus mode.');
	await assertFocusNeverLost(page, 'Archive and Undo in Focus mode');
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('.pandat69-viewport-shell'), null, { timeout: WAIT });
	await page.waitForFunction(() => document.activeElement?.textContent === 'Focus mode', null, { timeout: WAIT });

	// A status change that takes the row out of a filtered list: focus goes
	// to the next row's status control, else the previous row's, else the
	// board heading, never <body>.
	await page.evaluate(() => { window.focusLost = []; });
	await focusBoard.locator('[data-task-id="51"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'In progress').click();
	await page.waitForFunction(() => !document.querySelector('section[aria-label="Focus mode board"] [data-task-id="51"]'), null, { timeout: WAIT });
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '52', null, { timeout: WAIT });
	assert.match((await activeInfo(page)).label || '', /^Status:/, 'The next row\'s status control takes focus.');
	await focusBoard.locator('[data-task-id="52"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'In progress').click();
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id]')?.getAttribute('data-task-id') === '50', null, { timeout: WAIT });
	await focusBoard.locator('[data-task-id="50"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'In progress').click();
	await page.waitForFunction(() => document.activeElement?.textContent === 'Focus mode board', null, { timeout: WAIT });
	await assertFocusNeverLost(page, 'Status changes that empty a filtered list');

	// Kanban focus mode: the toast layer stays live there too.
	await page.evaluate(() => { window.probeUndone = false; });
	await page.getByRole('button', { name: 'Kanban focus mode', exact: true }).click();
	await page.waitForFunction(() => document.querySelector('[data-pandatask-kanban-viewport="active"]'), null, { timeout: WAIT });
	await page.evaluate(() => window.feedbackFixture.toast('Probe done.', { onUndo: () => { window.probeUndone = true; } }));
	await page.locator('.pandat69-ui-toast', { hasText: 'Probe done.' }).last().getByRole('button', { name: 'Undo' }).click();
	assert.equal(await page.evaluate(() => window.probeUndone === true), true, 'Undo by click works in Kanban focus mode.');
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('[data-pandatask-kanban-viewport="active"]'), null, { timeout: WAIT });
	await page.evaluate(() => { window.probeUndone = false; });

	// Comments: posted is announced; deleting one is permanent with no Undo.
	const discussion = page.locator('section[aria-label="Discussion"]');
	const composer = discussion.getByLabel('Add a comment');
	await composer.fill('A new comment');
	await discussion.getByRole('button', { name: 'Post comment' }).click();
	await waitLive(page, 'Comment posted.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(41).comments.length), 2);
	assert.equal(await isActive(composer), true, 'Posting a comment keeps focus in the composer.');
	await discussion.getByRole('button', { name: 'Delete comment by Ada Example' }).first().click();
	const commentDialog = page.getByRole('dialog', { name: 'Delete this comment?' });
	await commentDialog.waitFor({ timeout: WAIT });
	await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Cancel', null, { timeout: WAIT });
	assert.equal((await activeInfo(page)).text, 'Cancel', 'A permanent delete focuses Cancel.');
	await page.keyboard.press('Tab');
	assert.equal((await activeInfo(page)).text, 'Delete', 'Tab reaches the destructive button.');
	await page.keyboard.press('Enter');
	await waitLive(page, 'Comment deleted.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(41).comments.length), 1);
	// Its own toast: earlier steps leave other Undo toasts showing.
	assert.equal(await page.locator('.pandat69-ui-toast', { hasText: 'Comment deleted.' }).getByRole('button').count(), 0, 'A deleted comment has no Undo.');

	// Toasts raised inside a dialog (I-01). A modal <dialog> makes the page
	// outside it inert, top layer included, so the stack moves into the
	// dialog and the dialog's own live region announces: Undo is announced,
	// reachable by Tab, and a press on it neither falls through to the
	// dialog (which would close it) nor to the control beneath.
	const dialogLive = (text) => page.waitForFunction((expected) => [...document.querySelectorAll('dialog[open] [aria-live]')].some((region) => region.textContent.includes(expected)), text, { timeout: WAIT });
	const checklistIds = () => page.evaluate(() => window.feedbackFixture.getTask(41).checklist.map((item) => item.id));
	await page.getByRole('button', { name: 'Open the task dialog' }).click();
	const taskDialog = page.getByRole('dialog', { name: 'Discuss the newsletter' });
	await taskDialog.waitFor();
	const deleteInDialog = async (text) => {
		const button = taskDialog.getByRole('button', { name: `Delete checklist item: ${text}`, exact: true });
		await button.waitFor({ timeout: WAIT });
		await button.focus();
		await page.keyboard.press('Enter');
		await dialogLive(`Deleted checklist item “${text}”. Undo with Ctrl+Z.`);
	};
	await deleteInDialog('Agree the date');
	await page.waitForFunction(() => Boolean(document.querySelector('dialog[open] .pandat69-ui-toast-region:popover-open')), null, { timeout: WAIT });
	const cdp = await page.context().newCDPSession(page);
	const { nodes } = await cdp.send('Accessibility.getFullAXTree');
	const shown = nodes.filter((node) => !node.ignored);
	assert.ok(shown.some((node) => (node.name?.value || '').includes('Deleted checklist item “Agree the date”.')), 'The toast message is in the accessibility tree.');
	assert.ok(shown.some((node) => node.role?.value === 'button' && node.name?.value === 'Undo'), 'The toast Undo is in the accessibility tree.');
	await cdp.detach();
	// Its own Undo: toasts from earlier steps may still show theirs.
	let tabbedToUndo = false;
	for (let i = 0; i < 40 && !tabbedToUndo; i += 1) {
		await page.keyboard.press('Tab');
		tabbedToUndo = await page.evaluate(() => Boolean(document.activeElement?.matches?.('.pandat69-ui-toast-action')
			&& document.activeElement.closest('dialog[open]')
			&& document.activeElement.closest('.pandat69-ui-toast')?.textContent.includes('Agree the date')));
	}
	assert.equal(tabbedToUndo, true, 'Tab reaches the toast Undo inside the dialog.');
	await page.keyboard.press('Enter');
	await dialogLive('Restored “Agree the date”.');
	assert.deepEqual(await checklistIds(), ['d1', 'd2', 'd3']);
	assert.equal(await taskDialog.count(), 1, 'Undo from the keyboard keeps the dialog open.');

	await deleteInDialog('Book a room');
	await page.evaluate(() => { window.dialogSavePressed = false; });
	await page.locator('dialog[open] .pandat69-ui-toast', { hasText: 'Book a room' }).getByRole('button', { name: 'Undo' }).click();
	await dialogLive('Restored “Book a room”.');
	assert.deepEqual(await checklistIds(), ['d1', 'd2', 'd3']);
	assert.equal(await taskDialog.count(), 1, 'A click on Undo does not close the dialog.');
	assert.equal(await page.getByRole('alertdialog', { name: 'Discard your changes?' }).count(), 0, 'A click on Undo is not taken for a backdrop press.');
	assert.equal(await page.evaluate(() => window.dialogSavePressed === true), false);

	// Ctrl+Z inside the dialog runs the dialog's own Undo.
	await deleteInDialog('Send the invitations');
	await page.keyboard.press(UNDO_KEY);
	await dialogLive('Restored “Send the invitations”.');
	assert.deepEqual(await checklistIds(), ['d1', 'd2', 'd3']);

	// ... but never one from the board behind it: a change made on the
	// board, then a dialog opened over it, then Ctrl+Z on a button there.
	await taskDialog.getByRole('button', { name: 'Close modal' }).click();
	await taskDialog.waitFor({ state: 'detached' });
	await openSection.locator('[data-task-id="1"] button[aria-label^="Status:"]').click();
	await menuItem(page, 'In progress').click();
	await waitLive(page, 'Moved “Prepare the newsletter” to In progress. Undo with Ctrl+Z.');
	await page.getByRole('button', { name: 'Open the task dialog' }).click();
	await taskDialog.waitFor();
	await taskDialog.getByRole('button', { name: 'Save changes' }).focus();
	const requestsBefore = await page.evaluate(() => window.feedbackFixture.requests.length);
	await page.keyboard.press(UNDO_KEY);
	await page.waitForTimeout(300);
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'in-progress', 'Ctrl+Z in a dialog does not undo a change made on the board before it opened.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.requests.length), requestsBefore);
	const boardToastInDialog = page.locator('dialog[open] .pandat69-ui-toast', { hasText: 'Moved “Prepare the newsletter”' });
	assert.equal(await boardToastInDialog.count(), 1, 'The board toast shows inside the dialog.');
	assert.equal(await boardToastInDialog.locator('.pandat69-ui-toast-shortcut').count(), 0, 'Inside the dialog the board toast does not offer the shortcut.');
	await taskDialog.getByRole('button', { name: 'Close modal' }).click();
	await taskDialog.waitFor({ state: 'detached' });
	await page.keyboard.press(UNDO_KEY);
	await waitLive(page, 'Restored “Prepare the newsletter”.');
	assert.equal(await page.evaluate(() => window.feedbackFixture.getTask(1).status), 'pending', 'Back on the page, Ctrl+Z undoes the board change.');

	// Ctrl+Z with focus on a toast's own Undo runs that toast, not the
	// newest; and while an Undo is still running, further presses wait.
	await page.evaluate(() => {
		Object.assign(window, { probeA: false, probeB: false, probeE: false, probeF: false, probeFDone: false });
		const { toast } = window.feedbackFixture;
		toast('Probe A.', { onUndo: () => { window.probeA = true; } });
		toast('Probe B.', { onUndo: () => { window.probeB = true; } });
	});
	await page.locator('.pandat69-ui-toast', { hasText: 'Probe A.' }).getByRole('button', { name: 'Undo' }).focus();
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.probeA === true, null, { timeout: WAIT });
	assert.equal(await page.evaluate(() => window.probeB), false, 'Ctrl+Z on a toast’s Undo runs that toast, not the newest.');
	await page.evaluate(() => {
		const { toast } = window.feedbackFixture;
		toast('Probe E.', { onUndo: () => { window.probeE = true; } });
		toast('Probe F.', { onUndo: () => {
			window.probeF = true;
			return new Promise((resolve) => setTimeout(() => { window.probeFDone = true; resolve(); }, 800));
		} });
	});
	await toastShown(page, 'Probe E.');
	await toastShown(page, 'Probe F.');
	await page.getByRole('button', { name: 'Show probe toast' }).focus();
	await page.keyboard.press(UNDO_KEY);
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.probeF === true, null, { timeout: WAIT });
	assert.equal(await page.evaluate(() => window.probeE), false, 'A second press while an Undo is running does not start the next one.');
	await page.waitForFunction(() => window.probeFDone === true, null, { timeout: WAIT });
	await page.waitForTimeout(200);
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.probeE === true, null, { timeout: WAIT });
	await page.evaluate(() => { window.probeUndone = false; });

	// Two boards on one page, each with its own ToastProvider and React
	// root (I-22): one shared document listener, and Ctrl+Z undoes the
	// newest toast across both boards, once per press.
	await page.evaluate(() => {
		window.firstBoardUndone = 0;
		window.secondBoardUndone = 0;
		window.feedbackFixture.toast('First board done.', { onUndo: () => { window.firstBoardUndone += 1; } });
	});
	await page.getByRole('button', { name: 'Show second board toast' }).click();
	await toastShown(page, 'First board done.');
	await toastShown(page, 'Second board done.');
	await page.getByRole('button', { name: 'Show probe toast' }).focus();
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.secondBoardUndone === 1, null, { timeout: WAIT });
	assert.equal(await page.evaluate(() => window.firstBoardUndone), 0, 'With two boards up, Ctrl+Z runs the newest Undo only.');
	await page.keyboard.press(UNDO_KEY);
	await page.waitForFunction(() => window.firstBoardUndone === 1, null, { timeout: WAIT });
	await page.waitForTimeout(200);
	assert.equal(await page.evaluate(() => window.secondBoardUndone), 1, 'One press runs one Undo across both boards, not one per provider.');

	// A toast with an action does not time out while it is hovered or holds
	// focus (WCAG 2.2.1), hover and focus count separately, and it goes
	// after the last of them lets go. Undo toasts last 10 s.
	const probeToast = page.locator('.pandat69-ui-toast', { hasText: 'Probe done.' });
	await page.getByRole('button', { name: 'Show probe toast' }).click();
	await probeToast.waitFor({ timeout: WAIT });
	await probeToast.getByRole('button', { name: 'Undo' }).focus();
	await page.waitForTimeout(11000);
	assert.equal(await probeToast.count(), 1, 'A focused toast outlives its timeout.');
	await probeToast.hover();
	await page.keyboard.press('Tab');
	await page.waitForTimeout(11000);
	assert.equal(await probeToast.count(), 1, 'A hovered toast outlives its timeout even after focus leaves.');
	await page.mouse.move(5, 5);
	await probeToast.waitFor({ state: 'detached', timeout: WAIT });
	assert.equal(await page.evaluate(() => window.probeUndone === true), false, 'Letting a toast expire does not run Undo.');

	for (const [width, name] of [[360, 'feedback-360-light.png'], [768, 'feedback-768-light.png'], [1280, 'feedback-1280-light.png']]) {
		await page.setViewportSize({ width, height: 900 });
		await page.evaluate(() => window.scrollTo(0, 0));
		await shot(page, name);
	}
	await page.setViewportSize({ width: 1280, height: 900 });
	await page.emulateMedia({ colorScheme: 'dark' });
	await shot(page, 'feedback-1280-dark.png');

	// At 360 px the dialog is a full-height sheet whose footer lies under the
	// toast. A tap on Undo reaches Undo, not the Save button beneath it, and
	// does not close the dialog. Touch without mobile emulation: a mobile
	// browser zooms out to fit the wide Kanban board, and the layout would
	// no longer be 360 px wide.
	{
		const context = await browser.newContext({ viewport: { width: 360, height: 760 }, hasTouch: true });
		const touch = await context.newPage();
		await throttle(touch);
		touch.on('pageerror', (error) => errors.push(error.message));
		await touch.goto(base + '/');
		await touch.getByRole('heading', { name: 'Feedback and undo fixture' }).waitFor({ timeout: WAIT });
		// The opener is not under test: open it from the keyboard.
		await touch.getByRole('button', { name: 'Open the task dialog' }).focus();
		await touch.keyboard.press('Enter');
		const sheet = touch.getByRole('dialog', { name: 'Discuss the newsletter' });
		await sheet.waitFor();
		assert.equal(await touch.evaluate(() => window.innerWidth), 360, 'The page is laid out 360 px wide, not zoomed out.');
		await sheet.getByRole('button', { name: 'Delete checklist item: Agree the date', exact: true }).tap();
		const undo = touch.locator('dialog[open] .pandat69-ui-toast').getByRole('button', { name: 'Undo' });
		await undo.waitFor({ timeout: WAIT });
		const saveBeneath = await undo.evaluate((button) => {
			const box = button.getBoundingClientRect();
			return document.elementsFromPoint(box.x + box.width / 2, box.y + box.height / 2)
				.some((element) => element.tagName === 'BUTTON' && element.textContent.trim() === 'Save changes');
		});
		assert.equal(saveBeneath, true, 'At 360 px the Save button lies under the toast Undo, so the tap tests a fall-through.');
		await touch.evaluate(() => { window.dialogSavePressed = false; });
		await undo.tap();
		await touch.waitForFunction(() => [...document.querySelectorAll('dialog[open] [aria-live]')].some((region) => region.textContent.includes('Restored “Agree the date”.')), null, { timeout: WAIT });
		assert.equal(await touch.evaluate(() => window.dialogSavePressed === true), false, 'The tap does not press Save beneath the toast.');
		assert.equal(await sheet.count(), 1, 'The tap does not close the dialog.');
		assert.equal(await touch.getByRole('alertdialog', { name: 'Discard your changes?' }).count(), 0);
		await context.close();
	}

	// At 360 px a long failure message gets the toast viewport's full
	// inset width (at least 300 px) and wraps inside it over a few lines,
	// instead of shrinking to min-content (I-22 review fix).
	{
		const context = await browser.newContext({ viewport: { width: 360, height: 760 } });
		const narrow = await context.newPage();
		await throttle(narrow);
		narrow.on('pageerror', (error) => errors.push(error.message));
		await narrow.goto(base + '/');
		await narrow.getByRole('heading', { name: 'Feedback and undo fixture' }).waitFor({ timeout: WAIT });
		await narrow.waitForFunction(() => typeof window.feedbackFixture.toast === 'function', null, { timeout: WAIT });
		// No Undo action, like the failure toast itself: with one, the
		// button and its shortcut would squeeze the message instead.
		await narrow.evaluate(() => window.feedbackFixture.toast('Couldn’t restore “Send test email”: the checklist has changed since. Add it again from the checklist.'));
		const longToast = narrow.locator('.pandat69-ui-toast').filter({ hasText: 'Send test email' });
		await longToast.waitFor({ timeout: WAIT });
		const box = await longToast.boundingBox();
		assert.ok(box && box.width >= 300, `A long toast at 360px is at least 300px wide (got ${box?.width}px).`);
		const lines = await longToast.locator('.pandat69-ui-toast-message').evaluate((element) => {
			const rect = element.getBoundingClientRect();
			const lineHeight = parseFloat(getComputedStyle(element).lineHeight);
			return rect.height / lineHeight;
		});
		assert.ok(lines <= 3.05, `A long toast message wraps over at most three lines at 360px (got ${lines}).`);
		await context.close();
	}

	assert.deepEqual(errors, []);
	console.log('Feedback and undo UI: persistent polite announcer, status change, archive, unarchive, completion with Reopen, checklist delete, Kanban move and board move each announce with keyboard Undo and restored focus; comment posting and permanent comment deletion announce without Undo.');
} catch (error) {
	if (page) await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
	console.error(`Failure screenshot: ${output}/failure.png`);
	throw error;
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
}
