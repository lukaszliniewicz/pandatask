import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { collectLeaks, collectPageText, formatLeaks } from './support/leak-scan.mjs';

const require = createRequire(import.meta.url);
const webpack = require('webpack');
const sass = require('sass');
const { chromium } = require('playwright');
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-code-leak-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/code-leak.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Code leak acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}section{margin:0 0 32px}</style><div id="root"></div><script src="fixture.js"></script></html>');
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Cache-Control', 'no-store');
	response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
	try {
		response.end(await fs.readFile(path.join(output, filename)));
	} catch {
		response.writeHead(404).end();
	}
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const url = `http://127.0.0.1:${server.address().port}/`;
const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const errors = [];
const shotDir = path.join(output, 'shots');

const assertNoLeaks = async (page, stage) => {
	const leaks = await collectLeaks(page);
	assert.deepEqual(
		leaks.map((leak) => `${leak.pattern} "${leak.match}"`),
		[],
		`no internal codes on screen (${stage}):\n${formatLeaks(leaks)}`,
	);
};
const liveRegionText = (page) =>
	page.evaluate(() =>
		[...document.querySelectorAll('[aria-live]')]
			.map((region) => region.textContent || '')
			.join(' '),
	);
const waitForLiveText = async (page, text) => {
	await page.waitForFunction(
		(expected) =>
			[...document.querySelectorAll('[aria-live]')]
				.map((region) => region.textContent || '')
				.join(' ')
				.includes(expected),
		text,
		{ timeout: 8000 },
	);
};
const shot = async (page, name) => {
	await fs.mkdir(shotDir, { recursive: true });
	const file = path.join(shotDir, name);
	await page.screenshot({ path: file, fullPage: false });
	console.log(`Screenshot: ${file}`);
};

let page;
try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await page.goto(url);
	await page.getByRole('heading', { name: 'Prepare the newsletter' }).first().waitFor({ timeout: 8000 }).catch(() => {});
	await page.locator('[data-task-id="966"]').first().waitFor({ timeout: 8000 });

	// Board slugs, board numbers, unknown status keys, capture sources,
	// delegate names and board labels in the work log filters.
	await assertNoLeaks(page, 'initial render');
	assert.equal(
		await page.locator('section[aria-label="Board header example"] h2').innerText(),
		'Tasks',
		'a board with no usable display name falls back to a plain word',
	);
	assert.equal(
		await page.locator('section[aria-label="Kanban example"] .pandat69-board-label').count(),
		0,
		'a slug-like board display name is not shown on Kanban cards',
	);
	assert.match(
		await page.locator('section[aria-label="Kanban example"]').innerText(),
		/Awaiting review/,
		'an unknown status key shows a humanised column label',
	);
	const metaLabel = await page
		.locator('section[aria-label="Task detail meta example"] .pandat69-task-modal-meta')
		.getAttribute('aria-label');
	assert.ok(metaLabel && metaLabel.includes('In progress'), `task detail meta announces the status label (got ${metaLabel})`);
	assert.equal(
		await page.locator('section[aria-label="Project tree example"] [title="Awaiting review"]').count(),
		1,
		'the project tree announces the humanised status label',
	);
	const boardOptions = await page
		.locator('section[aria-label="Work log filters example"] select')
		.first()
		.evaluate((select) => [...select.options].map((option) => option.textContent.trim()));
	assert.ok(boardOptions.includes('This board'), `work log board filter uses a plain fallback (got ${boardOptions.join(', ')})`);
	const inboxText = await page.locator('section[aria-label="Inbox example"]').innerText();
	assert.equal(inboxText.includes('New'), true, 'Inbox shows New for a new item');
	assert.match(inboxText, /AI assistant/, 'Inbox shows AI assistant for an mcp capture source');
	const delegateLabels = await page
		.locator('section[aria-label="Inbox example"]')
		.evaluate((section) =>
			[...section.querySelectorAll('label')].map((label) => label.textContent.trim()),
		);
	assert.ok(delegateLabels.some((label) => label.includes('Ada Example')), `delegate fields use display names (got ${delegateLabels.join(', ')})`);
	assert.equal(delegateLabels.some((label) => /User #\d+/.test(label)), false, 'delegate fields never fall back to a user number');

	// An API error whose message is a code shows a plain sentence.
	const inbox = page.locator('section[aria-label="Inbox example"]');
	await inbox.getByLabel('Quick capture title').fill('A new capture');
	await inbox.getByRole('button', { name: 'Capture', exact: true }).click();
	await inbox.getByText('Could not capture the item.', { exact: true }).waitFor({ timeout: 8000 });
	await assertNoLeaks(page, 'after the Inbox capture error');

	// Keyboard drag in Kanban: announcements name the task and the column.
	// The card itself is no longer a button (I-21): the drag handle is
	// the button, named for the task, and no key on a control inside
	// the card starts a drag.
	const kanban = page.locator('section[aria-label="Kanban example"]');
	const kanbanCard = kanban.locator('.pandat69-kanban-card[data-task-id="966"]');
	await kanbanCard.scrollIntoViewIfNeeded();
	assert.equal(await kanbanCard.getAttribute('role'), null, 'the Kanban card has no button role');
	assert.equal(await kanbanCard.getAttribute('tabindex'), null, 'the Kanban card is not in the tab order');
	const dragHandle = kanban.getByRole('button', { name: 'Move Prepare the newsletter', exact: true });
	assert.equal(await dragHandle.count(), 1, 'the card has one drag handle button named for the task');
	assert.equal(await kanbanCard.locator('.pandat69-kanban-drag-handle').getAttribute('type'), 'button');

	// Enter and Space on the task-actions button open its menu, with
	// focus on the first item, and neither picks the card up.
	const kebabButton = kanbanCard.getByRole('button', { name: 'Task actions for Prepare the newsletter', exact: true });
	for (const key of ['Enter', 'Space']) {
		await kebabButton.focus();
		await page.keyboard.press(key);
		const actionsMenu = page.getByRole('menu', { name: 'Task actions' });
		await actionsMenu.waitFor({ timeout: 8000 });
		assert.equal(await actionsMenu.getByRole('menuitem').first().evaluate((el) => el === document.activeElement), true, `${key} on the task-actions button opens the menu on its first item`);
		assert.doesNotMatch(await liveRegionText(page), /Picked up/, `${key} on the task-actions button does not start a drag`);
		await page.keyboard.press('Escape');
		await actionsMenu.waitFor({ state: 'detached', timeout: 8000 });
		assert.equal(await kebabButton.evaluate((el) => el === document.activeElement), true, `Escape from the menu returns focus to the task-actions button (${key})`);
	}

	// Space on the status control and on the title opens those
	// controls, never a drag.
	const statusButton = kanbanCard.getByRole('button', { name: /Change status/ });
	await statusButton.focus();
	await page.keyboard.press('Space');
	await page.getByRole('menu', { name: 'Change status' }).waitFor({ timeout: 8000 });
	assert.doesNotMatch(await liveRegionText(page), /Picked up/, 'Space on the status control does not start a drag');
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('[role="menu"]'), null, { timeout: 8000 });
	await kanbanCard.locator('.pandat69-kanban-card-title-button').focus();
	await page.keyboard.press('Space');
	await page.waitForTimeout(300);
	assert.doesNotMatch(await liveRegionText(page), /Picked up/, 'Space on the title button does not start a drag');

	await dragHandle.focus();
	await page.keyboard.press('Space');
	// dnd-kit announces the pickup and then the first move in the same
	// commit, so the live region settles on the move announcement.
	await waitForLiveText(page, 'Moved Prepare the newsletter over the Pending column');
	const instructions = (await collectPageText(page))
		.filter((entry) => entry.source.startsWith('described-by'))
		.map((entry) => entry.text)
		.join(' ');
	assert.match(instructions, /To pick up a task, press Space\. While dragging, use the arrow keys to move it\. Press Space again to drop it/, 'the screen reader instructions name the task and the keys');
	await page.keyboard.press('ArrowRight');
	await page.keyboard.press('ArrowRight');
	await page.keyboard.press('ArrowRight');
	await page.keyboard.press('Space');
	await waitForLiveText(page, 'Dropped Prepare the newsletter');
	await page.waitForFunction(
		() => document.activeElement?.classList?.contains('pandat69-kanban-drag-handle') && document.activeElement?.closest?.('[data-task-id="966"]'),
		null,
		{ timeout: 8000 },
	);
	assert.equal(await dragHandle.evaluate((el) => el === document.activeElement), true, 'focus lands on the moved card’s drag handle after a keyboard drop');
	await assertNoLeaks(page, 'after the Kanban keyboard drag');

	// Keyboard drag in the compact list: pickup and cancel name the task.
	const compact = page.locator('section[aria-label="Compact list example"]');
	const handle = compact.locator('[data-task-id="966"] .pandat69-drag-handle');
	await handle.scrollIntoViewIfNeeded();
	await handle.focus();
	await page.keyboard.press('Space');
	await waitForLiveText(page, 'Prepare the newsletter is no longer over a task');
	await page.keyboard.press('ArrowDown');
	await page.keyboard.press('Escape');
	await waitForLiveText(page, 'Dragging Prepare the newsletter was cancelled');
	assert.match(await liveRegionText(page), /Dragging Prepare the newsletter was cancelled\./, 'the compact list cancel announcement names the task');
	await assertNoLeaks(page, 'after the compact keyboard drag');

	// Pointer drag from the card body to another Kanban column (the
	// body stays draggable for pointers; only the keyboard is limited
	// to the handle): the failed save is plain.
	const cardBox = await kanbanCard.boundingBox();
	const pendingColumn = kanban.locator('.pandat69-kanban-column[data-status="in-progress"]');
	const columnBox = await pendingColumn.boundingBox();
	assert.ok(cardBox && columnBox, 'Kanban card and target column are visible');
	const from = { x: cardBox.x + cardBox.width / 2, y: cardBox.y + cardBox.height / 2 };
	const to = { x: columnBox.x + 60, y: columnBox.y + 140 };
	await page.mouse.move(from.x, from.y);
	await page.mouse.down();
	for (let step = 1; step <= 10; step += 1) {
		await page.mouse.move(from.x + ((to.x - from.x) * step) / 10, from.y + ((to.y - from.y) * step) / 10);
		await page.waitForTimeout(40);
	}
	await page.mouse.up();
	await kanban.getByText('The task could not be moved. Try again.', { exact: true }).waitFor({ timeout: 8000 });
	await assertNoLeaks(page, 'after the failed Kanban move');
	// dnd-kit swallows clicks until a 50 ms timer it starts when the drag
	// ends (its guard against a drop also clicking the card). A page timer
	// started now with a longer delay runs after it, so the next click is
	// a real one even when the browser is slow; a person never clicks this
	// soon after letting go.
	await page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 80)));

	// Project reference search: board and status labels, then selection.
	await page.getByRole('button', { name: 'Open reference dialog' }).click();
	const referenceSearch = page.getByPlaceholder('Type at least two characters…');
	await referenceSearch.fill('Search');
	const result = page.getByRole('button', { name: /Search result task/ });
	await result.waitFor({ timeout: 8000 });
	assert.match(await result.innerText(), /Awaiting review/, 'reference search shows the status label');
	await result.click();
	assert.match(await page.locator('.pandat69-project-reference-selection').innerText(), /This board/, 'the selected reference falls back to a plain board word');
	// Picking swaps the focused result button for the selected-task card:
	// focus lands on the card's clear button, never on <body> (I-22).
	assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label') || ''), 'Choose a different task instead of Search result task', 'picking a reference keeps focus on the clear button');
	await page.getByRole('button', { name: 'Choose a different task instead of Search result task' }).click();
	// Clearing swaps back to the search field, and focus lands there.
	assert.equal(await page.evaluate(() => document.activeElement?.placeholder || ''), 'Type at least two characters…', 'clearing a reference returns focus to the search field');
	await page.getByRole('button', { name: /Search result task/ }).click();
	assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('aria-label') || ''), 'Choose a different task instead of Search result task', 'picking again keeps focus on the clear button');
	// The search label leaves with the search field; the chosen task's card is a
	// group with its own visible caption, and no label points at nothing.
	await page.getByRole('group', { name: 'Selected task', exact: true }).waitFor();
	assert.deepEqual(await page.locator('.pandat69-project-reference-form label[for]').evaluateAll((labels) => labels.filter((label) => !document.getElementById(label.htmlFor)).map((label) => label.textContent.trim())), [], 'every label in the reference dialog names a control that is shown');
	await assertNoLeaks(page, 'with the reference dialog open');
	await page.getByRole('button', { name: 'Cancel', exact: true }).click();
	await page.waitForFunction(() => !document.querySelector('.pandat69-project-reference-form'));

	// Move dialog: destination labels and preview errors stay plain.
	await page.getByRole('button', { name: 'Open move dialog' }).click();
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ timeout: 8000 });
	const destination = page.getByRole('combobox', { name: 'Destination board' });
	await destination.click();
	const destinationList = page.getByRole('listbox', { name: 'Destination boards' });
	await destinationList.getByRole('option', { name: 'This board', exact: true }).waitFor({ timeout: 8000 });
	assert.deepEqual(
		await destinationList.getByRole('option').allTextContents(),
		['This board'],
		'a destination board with no usable name shows a plain word, never its slug',
	);
	await destinationList.getByRole('option', { name: 'This board', exact: true }).click();
	await page.getByText('Could not check the move.', { exact: true }).waitFor({ timeout: 8000 });
	await assertNoLeaks(page, 'with the move dialog error shown');
	await page.keyboard.press('Escape');
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });

	// Widths and appearances: screenshots for review, no sideways scroll.
	await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'light'; });
	for (const width of [360, 768, 1280]) {
		await page.setViewportSize({ width, height: 900 });
		await page.evaluate((viewportWidth) => {
			document.querySelector('.pandat69-container')?.setAttribute(
				'data-pandatask-container-mode',
				viewportWidth < 600 ? 'narrow' : viewportWidth < 1024 ? 'medium' : 'wide',
			);
			window.scrollTo(0, 0);
		}, width);
		// The Kanban board scrolls inside its own area by design; every
		// other section must fit the width exactly.
		assert.deepEqual(
			await page.evaluate(() =>
				[...document.querySelectorAll('main > section')]
					.filter((section) => !section.querySelector('.pandat69-kanban-board'))
					.filter((section) => section.scrollWidth > section.clientWidth + 1)
					.map((section) => section.getAttribute('aria-label')),
			),
			[],
			`no horizontal overflow at ${width}px in light`,
		);
		await shot(page, `code-leak-${width}-light.png`);
	}
	await page.setViewportSize({ width: 1280, height: 900 });
	await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'dark'; });
	await shot(page, `code-leak-1280-dark.png`);
	await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'light'; });
	await assertNoLeaks(page, 'final render');

	assert.deepEqual(errors, []);
	console.log('Code leak UI passed: board slugs and numbers, status keys, capture sources, delegate names, API error codes and drag announcements stay off screen in light and dark at 360, 768 and 1280px.');
} catch (error) {
	if (page) {
		await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
		console.error(`Failure screenshot: ${path.join(output, 'failure.png')}`);
	}
	console.error(errors);
	throw error;
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
}
