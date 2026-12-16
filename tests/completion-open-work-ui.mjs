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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-completion-open-work-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/completion-open-work.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask completion open work acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
	response.setHeader('Cache-Control', 'no-store');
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
const menuItem = (page, name) => page.getByRole('menuitemradio', { name }).or(page.getByRole('menuitem', { name }));
const completeDialogFor = async (page) => {
	const dialog = page.getByRole('dialog', { name: 'Complete task' });
	await dialog.waitFor({ timeout: 10000 });
	return dialog;
};
// The logged-time prompt appears with the work read, which can land
// after the dialog itself: wait for the words, not just the dialog.
const waitForDialogText = async (page, text) => {
	await page.waitForFunction((expected) => [...document.querySelectorAll('dialog[open]')].some((dialog) => dialog.textContent.includes(expected)), text, { timeout: 10000 });
};
const assertReopenToast = async (page, taskName) => {
	await waitLive(page, `Completed “${taskName}”.`);
	const toast = page.locator('.pandat69-ui-toast', { hasText: `Completed “${taskName}”.` });
	await toast.getByRole('button', { name: 'Reopen' }).waitFor({ timeout: 10000 });
	return toast;
};

let page;
try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'Completion open work fixture' }).waitFor({ timeout: 15000 });

	const openSection = page.locator('section[aria-label="Open tasks"]');
	const statusDoneFromRow = async (id) => {
		await openSection.locator(`[data-task-id="${id}"] button[aria-label^="Status:"]`).click();
		await menuItem(page, 'Done').click();
	};

	// Status pill path: the dialog lists the open subtask and the
	// unchecked items, each a link, with "Complete anyway" (I-09).
	await statusDoneFromRow(1);
	const dialog = await completeDialogFor(page);
	// The primary label only flips once the open work read lands.
	await dialog.getByRole('button', { name: 'Complete anyway' }).waitFor({ timeout: 10000 });
	await waitForDialogText(page, 'You have 1 min of detailed work logged.');
	const dialogText = await dialog.textContent();
	assert.match(dialogText, /1 subtask and 2 checklist items are still open\./, 'The summary counts one subtask and two unchecked items.');
	assert.equal(await dialog.locator('.pandat69-completion-task-name').textContent(), 'Prepare the gathering', 'The task name sits below the "Complete task" title.');
	assert.equal(await dialog.getByRole('button', { name: 'Book the hall prep', exact: true }).count(), 1, 'The open subtask is listed.');
	assert.equal(await dialog.getByRole('button', { name: 'Book the hall', exact: true }).count(), 1, 'The first unchecked item is listed.');
	assert.equal(await dialog.getByRole('button', { name: 'Send invitations', exact: true }).count(), 1, 'The second unchecked item is listed.');
	assert.equal(await dialog.getByRole('button', { name: 'Agree the theme', exact: true }).count(), 0, 'The checked item is not listed.');
	assert.equal(await dialog.getByRole('button', { name: 'Minute taking', exact: true }).count(), 0, 'The done subtask is not listed.');
	assert.match(dialogText, /You have 1 min of detailed work logged\./, 'One minute is singular.');
	assert.doesNotMatch(dialogText, /1 minutes/, 'The old plural error is gone.');
	const footerButtons = await dialog.locator('.pandat69-form-actions button').allTextContents();
	assert.deepEqual(footerButtons.map((text) => text.trim()), ['Cancel', 'Complete anyway'], 'Complete anyway sits beside Cancel, primary last.');

	// The subtask link opens the subtask, without completing anything.
	await dialog.getByRole('button', { name: 'Book the hall prep', exact: true }).click();
	await dialog.waitFor({ state: 'detached' });
	const subtaskDetail = page.getByRole('dialog', { name: 'Book the hall prep' });
	await subtaskDetail.waitFor({ timeout: 10000 });
	assert.equal(await page.evaluate(() => window.completionFixture.getTask(2).status), 'pending', 'Opening the subtask link does not complete the parent.');

	// Completing from inside the detail: no open work, so nothing
	// extra is said and the button reads "Complete task".
	await subtaskDetail.locator('button[aria-label^="Status:"]').click();
	await menuItem(page, 'Done').click();
	const subtaskDialog = await completeDialogFor(page);
	await subtaskDialog.getByRole('button', { name: 'Complete task', exact: true }).waitFor({ timeout: 10000 });
	await waitForDialogText(page, 'You have 1 hour of detailed work logged.');
	const subtaskText = await subtaskDialog.textContent();
	assert.equal(await subtaskDialog.locator('.pandat69-completion-task-name').textContent(), 'Book the hall prep', 'The subtask name sits below the title.');
	assert.doesNotMatch(subtaskText, /still open/, 'A task with nothing open says nothing extra.');
	assert.match(subtaskText, /You have 1 hour of detailed work logged\./, 'One hour is singular.');
	await subtaskDialog.getByRole('button', { name: 'Cancel' }).click();
	await subtaskDialog.waitFor({ state: 'detached' });
	assert.equal(await page.getByRole('dialog', { name: 'Book the hall prep' }).count(), 1, 'Cancelling keeps the detail open.');
	await page.getByRole('dialog', { name: 'Book the hall prep' }).getByRole('button', { name: 'Close modal' }).click();
	await page.getByRole('dialog', { name: 'Book the hall prep' }).waitFor({ state: 'detached' });

	// The checklist link closes the dialog, opens the task and
	// scrolls to (and focuses) that checklist item.
	await statusDoneFromRow(1);
	const dialogAgain = await completeDialogFor(page);
	await dialogAgain.getByRole('button', { name: 'Book the hall', exact: true }).waitFor({ timeout: 10000 });
	await dialogAgain.getByRole('button', { name: 'Book the hall', exact: true }).click();
	await dialogAgain.waitFor({ state: 'detached' });
	const parentDetail = page.getByRole('dialog', { name: 'Prepare the gathering' });
	await parentDetail.waitFor({ timeout: 10000 });
	await page.waitForFunction(() => Boolean(document.activeElement?.closest?.('[data-checklist-item-id="c2"]')), null, { timeout: 10000 });
	const itemBox = await parentDetail.locator('[data-checklist-item-id="c2"]').boundingBox();
	assert.ok(itemBox && itemBox.y >= 0 && itemBox.y < 900, 'The checklist item is scrolled into view.');
	await parentDetail.getByRole('button', { name: 'Close modal' }).click();
	await parentDetail.waitFor({ state: 'detached' });

	// The same checklist link with the detail already open only
	// scrolls and focuses: no second open_task history entry.
	await openSection.locator('[data-task-id="1"] .pandat69-compact-title').first().click();
	const openDetail = page.getByRole('dialog', { name: 'Prepare the gathering' });
	await openDetail.waitFor({ timeout: 10000 });
	const historyLengthBefore = await page.evaluate(() => window.history.length);
	const urlBefore = page.url();
	assert.match(urlBefore, /open_task=1/, 'The detail is open for task 1.');
	await openDetail.locator('button[aria-label^="Status:"]').click();
	await menuItem(page, 'Done').click();
	const dialogWhileOpen = await completeDialogFor(page);
	await dialogWhileOpen.getByRole('button', { name: 'Send invitations', exact: true }).waitFor({ timeout: 10000 });
	await dialogWhileOpen.getByRole('button', { name: 'Send invitations', exact: true }).click();
	await dialogWhileOpen.waitFor({ state: 'detached' });
	assert.equal(await page.getByRole('dialog', { name: 'Prepare the gathering' }).count(), 1, 'The detail stays open.');
	assert.equal(await page.evaluate(() => window.history.length), historyLengthBefore, 'No duplicate history entry is pushed.');
	assert.equal(page.url(), urlBefore, 'The URL is unchanged.');
	await page.waitForFunction(() => Boolean(document.activeElement?.closest?.('[data-checklist-item-id="c3"]')), null, { timeout: 10000 });
	await openDetail.getByRole('button', { name: 'Close modal' }).click();
	await openDetail.waitFor({ state: 'detached' });

	// Completing anyway from the dialog raises the toast with its
	// Reopen action, and Reopen completes the round trip.
	await statusDoneFromRow(1);
	const dialogThird = await completeDialogFor(page);
	await dialogThird.getByRole('button', { name: 'Complete anyway' }).click();
	await dialogThird.waitFor({ state: 'detached' });
	assert.equal(await page.evaluate(() => window.completionFixture.getTask(1).status), 'done');
	const completedToast = await assertReopenToast(page, 'Prepare the gathering');
	await completedToast.getByRole('button', { name: 'Reopen' }).click();
	const reopenDialog = page.getByRole('dialog', { name: /Reopen:/ });
	await reopenDialog.waitFor({ timeout: 10000 });
	await reopenDialog.getByLabel('Reason').fill('Completed too soon.');
	await reopenDialog.getByRole('button', { name: 'Reopen task' }).click();
	await reopenDialog.waitFor({ state: 'detached' });
	await waitLive(page, 'Reopened “Prepare the gathering”.');
	assert.equal(await page.evaluate(() => window.completionFixture.getTask(1).status), 'pending');

	// Menu path: the kebab "Complete" item reaches the same dialog;
	// task 4 has nothing open and two logged hours.
	await openSection.locator('[data-task-id="4"]').getByRole('button', { name: 'Task actions for Thank the volunteers' }).click();
	await page.getByRole('menuitem', { name: 'Complete' }).waitFor({ timeout: 10000 });
	await page.getByRole('menuitem', { name: 'Complete' }).click();
	const menuDialog = await completeDialogFor(page);
	await menuDialog.getByRole('button', { name: 'Complete task', exact: true }).waitFor({ timeout: 10000 });
	await waitForDialogText(page, 'You have 2 hours of detailed work logged.');
	const menuText = await menuDialog.textContent();
	assert.doesNotMatch(menuText, /still open/, 'Nothing open, nothing said.');
	assert.equal(await menuDialog.getByRole('button', { name: 'Complete anyway' }).count(), 0, 'No Complete anyway without open work.');
	assert.match(menuText, /You have 2 hours of detailed work logged\./, 'Two hours is plural.');
	await menuDialog.getByRole('button', { name: 'Complete task', exact: true }).click();
	await menuDialog.waitFor({ state: 'detached' });
	await assertReopenToast(page, 'Thank the volunteers');
	assert.equal(await page.evaluate(() => window.completionFixture.getTask(4).status), 'done', 'Completing from the menu completes the task.');

	// Kanban drop path: dropping on Done asks first (the card stays
	// put), and confirming raises the same toast.
	const kanban = page.locator('section[aria-label="Kanban"]');
	const handle = kanban.locator('[data-task-id="1"] .pandat69-kanban-drag-handle');
	await handle.focus();
	await page.waitForFunction(() => document.activeElement?.classList?.contains('pandat69-kanban-drag-handle'), null, { timeout: 10000 });
	await page.keyboard.press('Space');
	let overDone = false;
	for (let i = 0; i < 160; i += 1) {
		if ((await liveText(page)).includes('over the Done column')) { overDone = true; break; }
		await page.keyboard.press('ArrowRight');
		await page.waitForTimeout(120);
	}
	assert.equal(overDone, true, 'Keyboard drag reaches the Done column announcement before dropping.');
	await page.keyboard.press('Space');
	const kanbanDialog = await completeDialogFor(page);
	assert.equal(await kanban.locator('.pandat69-kanban-column[data-status="pending"] [data-task-id="1"]').count(), 1, 'The card has not moved before the dialog confirms.');
	await kanbanDialog.getByRole('button', { name: 'Complete anyway' }).waitFor({ timeout: 10000 });
	await kanbanDialog.getByRole('button', { name: 'Complete anyway' }).click();
	await kanbanDialog.waitFor({ state: 'detached' });
	await assertReopenToast(page, 'Prepare the gathering');
	assert.equal(await page.evaluate(() => window.completionFixture.getTask(1).status), 'done', 'Completing from Kanban completes the task.');

	// Direct path (work log off): no dialog, and the toast still
	// offers Reopen. A fresh page reload resets the fixture tasks.
	const directContext = await browser.newContext({ viewport: { width: 1280, height: 900 } });
	const direct = await directContext.newPage();
	direct.on('pageerror', (error) => errors.push(error.message));
	await direct.goto(base + '/?workLog=0');
	await direct.getByRole('heading', { name: 'Completion open work fixture' }).waitFor({ timeout: 15000 });
	await direct.locator('section[aria-label="Open tasks"] [data-task-id="1"] button[aria-label^="Status:"]').click();
	await direct.getByRole('menuitemradio', { name: 'Done' }).or(direct.getByRole('menuitem', { name: 'Done' })).click();
	await waitLive(direct, 'Completed “Prepare the gathering”.');
	assert.equal(await direct.getByRole('dialog', { name: 'Complete task' }).count(), 0, 'With the work log off there is no completion dialog.');
	await direct.locator('.pandat69-ui-toast', { hasText: 'Completed “Prepare the gathering”.' }).getByRole('button', { name: 'Reopen' }).waitFor({ timeout: 10000 });
	assert.equal(await direct.evaluate(() => window.completionFixture.getTask(1).status), 'done', 'The direct path completes the task.');
	await directContext.close();

	// No opener registered (a standalone widget under the outer
	// provider): open work renders as plain text, never as a link
	// that would only close the dialog.
	const plainContext = await browser.newContext({ viewport: { width: 1280, height: 900 } });
	const plain = await plainContext.newPage();
	plain.on('pageerror', (error) => errors.push(error.message));
	await plain.goto(base + '/?noOpener=1');
	await plain.getByRole('heading', { name: 'Completion open work fixture' }).waitFor({ timeout: 15000 });
	await plain.locator('section[aria-label="Open tasks"] [data-task-id="1"] button[aria-label^="Status:"]').click();
	await plain.getByRole('menuitemradio', { name: 'Done' }).or(plain.getByRole('menuitem', { name: 'Done' })).click();
	const plainDialog = await completeDialogFor(plain);
	await plainDialog.getByRole('button', { name: 'Complete anyway' }).waitFor({ timeout: 10000 });
	assert.equal(await plainDialog.getByRole('button', { name: 'Book the hall prep', exact: true }).count(), 0, 'No subtask link without an opener.');
	assert.equal(await plainDialog.getByRole('button', { name: 'Book the hall', exact: true }).count(), 0, 'No checklist link without an opener.');
	const plainItems = (await plainDialog.locator('.pandat69-completion-open-work-list li').allTextContents()).map((text) => text.trim());
	assert.ok(plainItems.includes('Book the hall prep'), 'The subtask is still listed as plain text.');
	assert.ok(plainItems.includes('Book the hall'), 'The unchecked item is still listed as plain text.');
	await plainDialog.getByRole('button', { name: 'Cancel' }).click();
	await plainDialog.waitFor({ state: 'detached' });
	await plainContext.close();
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
	await fs.rm(output, { recursive: true, force: true });
}

assert.deepEqual(errors, [], `Page errors: ${errors.join(' | ')}`);
console.log('Completion open work browser tests passed.');
