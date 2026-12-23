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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-confirmation-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/confirmation.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask confirmation acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
	try { response.end(await fs.readFile(path.join(output, filename))); }
	catch { response.writeHead(404).end(); }
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const errors = [];

const liveText = (page) => page.evaluate(() => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' '));
const waitLive = async (page, text) => {
	await page.waitForFunction((expected) => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' ').includes(expected), text, { timeout: 10000 });
};
const activeInfo = (page) => page.evaluate(() => {
	const el = document.activeElement;
	return { tag: el?.tagName, text: el?.textContent?.trim(), label: el?.getAttribute('aria-label'), taskId: el?.dataset?.taskId || el?.closest?.('[data-task-id]')?.getAttribute('data-task-id') };
});
const shot = async (page, name) => {
	await page.screenshot({ path: path.join(output, name) });
};
const confirmCancelFirst = async (page, dialog) => {
	await dialog.waitFor({ timeout: 10000 });
	await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Cancel', null, { timeout: 5000 });
	assert.equal((await activeInfo(page)).text, 'Cancel', 'A permanent delete focuses Cancel, so Enter is safe.');
	await page.keyboard.press('Tab');
	assert.notEqual((await activeInfo(page)).text, 'Cancel', 'Tab moves from Cancel to the destructive button.');
	await page.keyboard.press('Shift+Tab');
	assert.equal((await activeInfo(page)).text, 'Cancel', 'Shift+Tab returns to Cancel.');
};
const pointerDrag = async (page, fromLocator, toColumn) => {
	await fromLocator.waitFor({ state: 'visible', timeout: 10000 });
	await toColumn.waitFor({ state: 'visible', timeout: 10000 });
	await fromLocator.scrollIntoViewIfNeeded();
	await toColumn.scrollIntoViewIfNeeded();
	const fromBox = await fromLocator.boundingBox();
	const toBox = await toColumn.boundingBox();
	assert.ok(fromBox && toBox, 'Drag source and target are visible');
	const from = { x: fromBox.x + fromBox.width / 2, y: fromBox.y + 30 };
	// Aim at the column centre, just below its lowest card: the dragged
	// card (starting 30px below its top) then clears every card in the
	// column and overlaps no neighbouring column, so the drop resolves
	// to the column droppable rather than a card.
	const cards = await toColumn.locator('.pandat69-kanban-card').all();
	let aimY = toBox.y + toBox.height / 2;
	if (cards.length) {
		const boxes = await Promise.all(cards.map((card) => card.boundingBox()));
		aimY = Math.max(...boxes.map((box) => box.y + box.height)) + 31;
	}
	const to = { x: toBox.x + toBox.width / 2, y: aimY };
	await page.mouse.move(from.x, from.y);
	await page.mouse.down();
	for (let step = 1; step <= 12; step += 1) {
		await page.mouse.move(from.x + ((to.x - from.x) * step) / 12, from.y + ((to.y - from.y) * step) / 12);
		await page.waitForTimeout(40);
	}
	await page.mouse.up();
};

let page;
try {
	page = await browser.newPage({ viewport: { width: 1920, height: 1000 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'Confirmation fixture' }).waitFor({ timeout: 15000 });

	// Reversible actions show no dialog: archive, unarchive, status, checklist.
	await page.getByRole('button', { name: 'Archive task', exact: true }).click();
	await waitLive(page, 'Archived “Archive this task”.');
	assert.equal(await page.locator('dialog[open]').count(), 0, 'Archive shows no confirmation dialog.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(12).archived), 1);
	assert.notEqual((await activeInfo(page)).tag, 'BODY', 'Focus is retained after archiving.');

	await page.getByRole('button', { name: 'Unarchive task', exact: true }).click();
	await waitLive(page, 'Unarchived “Restore this task”.');
	assert.equal(await page.locator('dialog[open]').count(), 0, 'Unarchive shows no confirmation dialog.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(13).archived), 0);

	const statusSection = page.locator('section[aria-label="Status and checklist"]');
	await statusSection.locator('button[aria-label^="Status:"]').click();
	await page.getByRole('menuitemradio', { name: 'Blocked' }).or(page.getByRole('menuitem', { name: 'Blocked' })).click();
	await waitLive(page, 'Moved “Checklist task” to Blocked.');
	assert.equal(await page.locator('dialog[open]').count(), 0, 'A status change shows no confirmation dialog.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(21).status), 'blocked');
	await page.waitForTimeout(400);
	assert.equal(await page.locator('.pandat69-ui-toast').getByRole('button', { name: 'Undo' }).count() >= 1, true, 'The status toast carries Undo.');

	const deleteSecond = statusSection.getByRole('button', { name: 'Delete checklist item: Second step', exact: true });
	await deleteSecond.focus();
	await page.keyboard.press('Enter');
	await waitLive(page, 'Deleted checklist item “Second step”.');
	assert.equal(await page.locator('dialog[open]').count(), 0, 'Checklist delete shows no confirmation dialog.');
	assert.deepEqual(await page.evaluate(() => window.confirmationFixture.getTask(21).checklist.map((item) => item.id)), ['k1']);

	// Permanent deletes name the item, say what is lost, and focus Cancel.
	const deleteTaskButton = page.getByRole('button', { name: 'Delete task', exact: true });
	await deleteTaskButton.click();
	let dialog = page.getByRole('dialog', { name: 'Delete “Delete this task”?' });
	await confirmCancelFirst(page, dialog);
	assert.match(await dialog.textContent(), /permanently deletes/);
	assert.match(await dialog.textContent(), /Subtasks stay/);
	await page.keyboard.press('Enter');
	await dialog.waitFor({ state: 'detached' });
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(11).name), 'Delete this task', 'Cancelling a delete keeps the task.');
	await deleteTaskButton.click();
	dialog = page.getByRole('dialog', { name: 'Delete “Delete this task”?' });
	await dialog.waitFor({ timeout: 10000 });
	// The dialog places initial focus a frame after it opens: wait for it before moving on.
	await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Cancel', null, { timeout: 5000 });
	await page.keyboard.press('Tab');
	assert.equal((await activeInfo(page)).text, 'Delete');
	await page.keyboard.press('Enter');
	await dialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Deleted “Delete this task”.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(11)), undefined);
	assert.equal(await page.locator('.pandat69-ui-toast').filter({ hasText: 'Deleted “Delete this task”.' }).getByRole('button', { name: 'Undo' }).count(), 0, 'A deleted task has no Undo.');

	await page.getByRole('button', { name: 'Delete project Village fete' }).click();
	dialog = page.getByRole('dialog', { name: 'Delete “Village fete”?' });
	await confirmCancelFirst(page, dialog);
	assert.match(await dialog.textContent(), /tasks will have no project/);
	await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	await dialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Deleted project “Village fete”.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getProjects().length), 0);
	assert.equal(await page.locator('.pandat69-ui-toast').filter({ hasText: 'Deleted project “Village fete”.' }).getByRole('button', { name: 'Undo' }).count(), 0, 'A deleted project has no Undo.');

	await page.getByRole('button', { name: 'Delete Research' }).click();
	dialog = page.getByRole('dialog', { name: 'Delete “Research”?' });
	await confirmCancelFirst(page, dialog);
	assert.match(await dialog.textContent(), /category cleared/);
	await page.keyboard.press('Tab');
	await page.keyboard.press('Enter');
	await dialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Deleted category “Research”.');
	assert.deepEqual(await page.evaluate(() => window.confirmationFixture.getCategories().map((c) => c.name)), ['Events']);
	assert.equal(await page.locator('.pandat69-ui-toast').filter({ hasText: 'Deleted category “Research”.' }).getByRole('button', { name: 'Undo' }).count(), 0, 'A deleted category has no Undo.');

	// Dragging to Done asks first; cancelling leaves the card where it was.
	const kanban = page.locator('section[aria-label="Kanban"]');
	const card31Pending = () => kanban.locator('.pandat69-kanban-column[data-status="pending"] .pandat69-kanban-card[data-task-id="31"]');
	const card31 = kanban.locator('.pandat69-kanban-card[data-task-id="31"]');
	const doneColumn = kanban.locator('.pandat69-kanban-column[data-status="done"]');
	await pointerDrag(page, card31, doneColumn);
	const completeDialog = page.getByRole('dialog', { name: 'Complete task' });
	await completeDialog.waitFor({ timeout: 10000 });
	assert.equal(await card31Pending().count(), 1, 'The card has not moved before the completion dialog confirms.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(31).status), 'pending');
	await page.keyboard.press('Escape');
	await completeDialog.waitFor({ state: 'detached' });
	assert.equal(await card31Pending().count(), 1, 'Cancelling completion leaves the card in Pending.');
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id="31"]'), null, { timeout: 10000 });
	assert.equal((await activeInfo(page)).taskId, '31', 'Cancelling returns focus to the card.');

	// Keyboard drag to Done follows the same path, from the handle.
	await card31.locator('.pandat69-kanban-drag-handle').focus();
	await page.keyboard.press('Space');
	for (let i = 0; i < 90; i += 1) {
		const text = await liveText(page);
		if (text.includes('over the Done column')) break;
		await page.keyboard.press(text.includes('no longer over') ? 'ArrowLeft' : 'ArrowRight');
		await page.waitForTimeout(100);
	}
	await page.keyboard.press('Space');
	await completeDialog.waitFor({ timeout: 10000 });
	assert.equal(await card31Pending().count(), 1, 'Keyboard drop on Done waits for the dialog.');
	await completeDialog.getByRole('button', { name: 'Cancel' }).click();
	await completeDialog.waitFor({ state: 'detached' });
	assert.equal(await card31Pending().count(), 1);
	await page.waitForFunction(() => document.activeElement?.closest?.('[data-task-id="31"]') && document.activeElement?.classList?.contains('pandat69-kanban-drag-handle'), null, { timeout: 10000 });

	// Confirming completion moves the card and announces it.
	await pointerDrag(page, card31, doneColumn);
	await completeDialog.waitFor({ timeout: 10000 });
	await completeDialog.getByRole('button', { name: 'Complete task' }).click();
	await completeDialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Completed “Drag me”.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(31).status), 'done');
	assert.equal(await kanban.locator('.pandat69-kanban-column[data-status="done"] .pandat69-kanban-card[data-task-id="31"]').count(), 1);

	// Dragging out of Done asks for the reopen reason first.
	const pendingColumn = kanban.locator('.pandat69-kanban-column[data-status="pending"]');
	await pointerDrag(page, kanban.locator('.pandat69-kanban-card[data-task-id="31"]'), pendingColumn);
	const reopenDialog = page.getByRole('dialog', { name: /Reopen:/ });
	await reopenDialog.waitFor({ timeout: 10000 });
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(31).status), 'done', 'The card has not moved before the reopen dialog confirms.');
	await reopenDialog.getByLabel('Reason').fill('Needs more work.');
	await reopenDialog.getByRole('button', { name: 'Reopen task' }).click();
	await reopenDialog.waitFor({ state: 'detached' });
	// A menu opened straight away stays open: the card that comes back must
	// not take focus from it, which would close it.
	await statusSection.locator('button[aria-label^="Status:"]').click();
	await page.waitForTimeout(500);
	assert.equal(await page.getByRole('menuitemradio', { name: 'Done' }).or(page.getByRole('menuitem', { name: 'Done' })).count(), 1, 'the reopened card does not close a menu opened in the meantime');
	await page.keyboard.press('Escape');
	await waitLive(page, 'Reopened “Drag me”.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(31).status), 'pending');

	// Completion dialog links (I-09): task 21 has one open subtask and
	// one unchecked item left. Its subtask link opens that subtask
	// through the board controller's registered opener, and its
	// checklist link scrolls to the item in the checklist section.
	const openCompletionFor21 = async () => {
		await statusSection.locator('button[aria-label^="Status:"]').click();
		await page.getByRole('menuitemradio', { name: 'Done' }).or(page.getByRole('menuitem', { name: 'Done' })).click();
		const dialog = page.getByRole('dialog', { name: 'Complete task' });
		await dialog.waitFor({ timeout: 10000 });
		// The button only reads "Complete anyway" once the open work
		// read has landed, so waiting for it settles the race.
		await dialog.getByRole('button', { name: 'Complete anyway' }).waitFor({ timeout: 10000 });
		assert.match(await dialog.textContent(), /1 subtask and 1 checklist item are still open\./, 'The summary counts the open subtask and the unchecked item.');
		assert.match(await dialog.textContent(), /Checklist task/, 'The task name sits below the title.');
		return dialog;
	};
	const completion21 = await openCompletionFor21();
	await completion21.getByRole('button', { name: 'Subtask of checklist task', exact: true }).click();
	await completion21.waitFor({ state: 'detached' });
	assert.match(page.url(), /open_task=35/, 'The subtask link opens the subtask through the board.');
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(21).status), 'blocked', 'Following the subtask link does not complete the task.');

	const completion21Again = await openCompletionFor21();
	await completion21Again.getByRole('button', { name: 'First step', exact: true }).click();
	await completion21Again.waitFor({ state: 'detached' });
	// The checklist for task 21 is already showing in its section, so
	// the link only scrolls and focuses: the URL still names the
	// subtask opened above, with no second entry pushed.
	assert.match(page.url(), /open_task=35/, 'The checklist link pushes no new open_task entry when the checklist is already showing.');
	await page.waitForFunction(() => Boolean(document.activeElement?.closest?.('[data-checklist-item-id="k1"]')), null, { timeout: 10000 });
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(21).status), 'blocked', 'Following the checklist link does not complete the task.');
	// The checklist jump scrolled the page up to the checklist section;
	// put the Kanban board back in view for the drag steps below,
	// whose pointer coordinates are measured in the viewport.
	await kanban.evaluate((element) => element.scrollIntoView({ block: 'start' }));

	// Dropping on an archived-state column explains why nothing happened.
	// The reopened card is re-rendered into its new column first: wait for it there.
	await kanban.locator('.pandat69-kanban-column[data-status="pending"] .pandat69-kanban-card[data-task-id="31"]').waitFor({ timeout: 10000 });
	await page.waitForTimeout(300);
	await pointerDrag(page, card31, kanban.locator('.pandat69-kanban-column[data-status="old-review"]'));
	await waitLive(page, 'can\'t be dragged here');
	assert.match(await page.locator('.pandat69-ui-toast-region').textContent(), /Archived tasks can't be dragged here\. Use Archive on the task instead\./);
	assert.equal(await page.evaluate(() => window.confirmationFixture.getTask(31).status), 'pending', 'The refused drop leaves the task where it was.');

	for (const [width, name] of [[360, 'confirmation-360-light.png'], [768, 'confirmation-768-light.png'], [1280, 'confirmation-1280-light.png']]) {
		await page.setViewportSize({ width, height: 900 });
		await page.evaluate(() => window.scrollTo(0, 0));
		await shot(page, name);
	}
	await page.setViewportSize({ width: 1280, height: 900 });
	await page.emulateMedia({ colorScheme: 'dark' });
	await shot(page, 'confirmation-1280-dark.png');

	assert.deepEqual(errors, []);
	console.log('Confirmation UI: archive, unarchive, status change and checklist delete need no dialog; task, project and category deletes name the item, state the consequence and focus Cancel; drag to Done and out of Done ask first and honour cancel; dropping on an archived column explains the refusal.');
} catch (error) {
	if (page) await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
	console.error(`Failure screenshot: ${output}/failure.png`);
	throw error;
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
}
