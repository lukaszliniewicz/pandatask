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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-task-actions-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/task-actions.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask task actions acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Cache-Control', 'no-store');
	try { response.end(await fs.readFile(path.join(output, filename))); }
	catch { response.writeHead(404).end(); }
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const errors = [];

const OPEN_ITEMS = ['Edit', 'Complete', 'Change status…', 'Add subtask', 'Add to calendar', 'Move to another board', 'Archive', 'Delete'];
const DONE_ITEMS = ['Edit', 'Reopen', 'Change status…', 'Add subtask', 'Follow up', 'Add to calendar', 'Move to another board', 'Archive', 'Delete'];
const ARCHIVED_ITEMS = ['Edit', 'Complete', 'Change status…', 'Move to another board', 'Restore', 'Delete'];

let page;
try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await page.clock.setFixedTime(new Date('2026-12-12T12:00:00Z'));
	await page.goto(base);
	await page.locator('section[aria-label="Compact tasks"] [data-task-id="1"]').waitFor({ timeout: 10000 });
	await page.locator('section[aria-label="Kanban tasks"] [data-task-id="1"]').waitFor({ timeout: 10000 });

	const menuItemsFor = async (sectionLabel, taskName, taskId) => {
		const detail = sectionLabel.includes('detail');
		const section = page.locator(`section[aria-label="${sectionLabel}"]`);
		const kebab = detail
			? section.locator('.pandat69-detail-title-line button.pandat69-kebab-btn').first()
			: section.locator(`[data-task-id="${taskId}"] button.pandat69-kebab-btn`).first();
		await kebab.click();
		const menu = page.getByRole('menu', { name: 'Task actions' });
		await menu.waitFor({ timeout: 5000 });
		const items = await menu.getByRole('menuitem').allTextContents();
		await page.keyboard.press('Escape');
		await page.waitForFunction(() => !document.querySelector('[role="menu"]'));
		return items.map((text) => text.trim());
	};

	// The same menu, in the same order, in Compact, List, Kanban and detail.
	for (const section of ['Compact tasks', 'List tasks', 'Kanban tasks']) {
		assert.deepEqual(await menuItemsFor(section, 'Prepare the newsletter', 1), OPEN_ITEMS, `${section}: open task menu`);
		assert.deepEqual(await menuItemsFor(section, 'Review the budget', 3), DONE_ITEMS, `${section}: done task menu`);
	}
	assert.deepEqual(await menuItemsFor('Archived tasks', 'Archived circular', 4), ARCHIVED_ITEMS, 'Compact: archived task menu');
	assert.deepEqual(await menuItemsFor('List tasks', 'Archived circular', 4), ARCHIVED_ITEMS, 'List: archived task menu');
	assert.deepEqual(await menuItemsFor('Open task detail', 'Prepare the newsletter', 1), OPEN_ITEMS, 'Detail: open task menu');
	assert.deepEqual(await menuItemsFor('Done task detail', 'Review the budget', 3), ['Edit', 'Reopen', 'Change status…', 'Follow up', 'Add to calendar', 'Move to another board', 'Archive', 'Delete'], 'Detail: done task menu has no Add subtask (I-07 guard; the Subtasks section explains why)');

	// Server-sent editability narrows the menu: can_delete false drops
	// only Delete, and can_edit false leaves only the calendar export.
	assert.deepEqual(
		await menuItemsFor('Compact tasks', 'Shared paperwork', 7),
		['Edit', 'Complete', 'Change status…', 'Add subtask', 'Move to another board', 'Archive'],
		'Compact: a task that may not be deleted offers no Delete item.'
	);
	assert.deepEqual(
		await menuItemsFor('List tasks', 'Shared paperwork', 7),
		['Edit', 'Complete', 'Change status…', 'Add subtask', 'Move to another board', 'Archive'],
		'List: a task that may not be deleted offers no Delete item.'
	);
	assert.deepEqual(
		await menuItemsFor('Compact tasks', 'Read only circular', 8),
		['Add to calendar'],
		'Compact: a read-only task offers only the calendar export.'
	);

	// The bug tracker supports viewing only, so its rows carry no
	// actions menu at all: no dead Edit, Complete, Move or Delete,
	// and no Archive that changes data behind the tracker back.
	const bugSection = page.locator('section[aria-label="Bug tracker tasks"]');
	await bugSection.locator('[data-task-id="9"]').waitFor({ timeout: 10000 });
	assert.equal(await bugSection.locator('[data-task-id="9"] button.pandat69-kebab-btn').count(), 0, 'Bug tracker rows offer no task actions menu.');

	// Task-specific accessible names: one actions button per task, and no
	// row of identical Edit buttons on Kanban cards.
	for (const sectionLabel of ['Compact tasks', 'List tasks', 'Kanban tasks', 'Archived tasks']) {
		const section = page.locator(`section[aria-label="${sectionLabel}"]`);
		const names = await section.locator('button.pandat69-kebab-btn').evaluateAll((buttons) => buttons.map((button) => button.getAttribute('aria-label')));
		assert.ok(names.length > 0, `${sectionLabel}: has task actions buttons`);
		assert.equal(new Set(names).size, names.length, `${sectionLabel}: actions names are unique per task`);
	}
	const kanban = page.locator('section[aria-label="Kanban tasks"]');
	assert.equal(await kanban.getByRole('button', { name: 'Edit', exact: true }).count(), 0, 'Kanban has no bare Edit buttons');
	assert.equal(await kanban.getByRole('button', { name: 'Details', exact: true }).count(), 0, 'Kanban has no bare Details buttons');

	// Clicking the title opens the task in every view.
	await kanban.locator('[data-task-id="1"] .pandat69-kanban-card-title-button').click();
	await page.waitForFunction(() => window.taskActionsFixture.actions.some((entry) => entry.action === 'view' && entry.id === 1));

	// The status control: at least 24 by 24, named for its status and the
	// action, with the word visible on focus and on hover.
	const compactRow = page.locator('section[aria-label="Compact tasks"] [data-task-id="1"]');
	const statusButton = compactRow.getByRole('button', { name: 'Status: Pending. Change status', exact: true });
	const statusBox = await statusButton.boundingBox();
	assert.ok(statusBox.width >= 24 && statusBox.height >= 24, `status control is at least 24 by 24 (got ${statusBox.width} by ${statusBox.height})`);
	const statusWord = statusButton.locator('.pandat69-status-dot-word');
	assert.equal(await statusWord.textContent(), 'Pending');
	await statusButton.evaluate((element) => element.focus());
	const focusInfo = await statusButton.evaluate((element) => ({
		active: element === document.activeElement,
		matchesFocus: element.matches(':focus'),
		classes: element.className,
		expanded: element.getAttribute('aria-expanded'),
		wordDisplay: getComputedStyle(element.querySelector('.pandat69-status-dot-word')).display,
	}));
	assert.ok(focusInfo.active && focusInfo.wordDisplay !== 'none', `status word shows on focus (${JSON.stringify(focusInfo)})`);
	await statusWord.waitFor({ state: 'visible', timeout: 5000 });
	await page.evaluate(() => document.activeElement?.blur?.());
	await statusWord.waitFor({ state: 'hidden', timeout: 5000 });
	const hoverBox = await statusButton.boundingBox();
	await page.mouse.move(hoverBox.x + hoverBox.width / 2, hoverBox.y + hoverBox.height / 2);
	await statusWord.waitFor({ state: 'visible', timeout: 5000 });
	await page.mouse.move(10, 10);

	// Change status from the actions menu reaches the status menu.
	await compactRow.locator('button.pandat69-kebab-btn').click();
	await page.getByRole('menuitem', { name: 'Change status…' }).click();
	const statusMenu = page.getByRole('menu', { name: 'Change status' });
	await statusMenu.waitFor({ timeout: 5000 });
	assert.match((await statusMenu.getByRole('menuitemradio').allTextContents()).join(' '), /In [Pp]rogress/);
	await page.keyboard.press('Escape');
	await page.waitForFunction(() => !document.querySelector('[role="menu"]'));

	// Overdue is a word and an icon beside the date, not only a border.
	for (const sectionLabel of ['Compact tasks', 'List tasks', 'Kanban tasks']) {
		const section = page.locator(`section[aria-label="${sectionLabel}"]`);
		const overdueText = await section.locator('[data-task-id="1"]').innerText();
		assert.match(overdueText, /Overdue/, `${sectionLabel}: overdue task says Overdue`);
		assert.equal(await section.locator('[data-task-id="1"] [data-pandatask-icon="circle-alert"]').count(), 1, `${sectionLabel}: overdue icon beside the date`);
		const calmText = await section.locator('[data-task-id="2"]').innerText();
		assert.doesNotMatch(calmText, /Overdue/, `${sectionLabel}: unoverdue task does not say Overdue`);
	}

	// Priority: High and Urgent are named; Normal and Low show nothing.
	for (const sectionLabel of ['Compact tasks', 'List tasks', 'Kanban tasks']) {
		const section = page.locator(`section[aria-label="${sectionLabel}"]`);
		assert.match(await section.locator('[data-task-id="1"]').innerText(), /Urgent/, `${sectionLabel}: priority 9 reads Urgent`);
		assert.match(await section.locator('[data-task-id="3"]').innerText(), /High/, `${sectionLabel}: priority 8 reads High`);
		assert.doesNotMatch(await section.locator('[data-task-id="2"]').innerText(), /Priority|Normal/, `${sectionLabel}: priority 5 shows nothing`);
		assert.doesNotMatch(await section.locator('[data-task-id="5"]').innerText(), /Priority|Low/, `${sectionLabel}: priority 3 shows nothing`);
		assert.equal(await section.locator('[data-pandatask-icon="star"]').count(), 0, `${sectionLabel}: no star glyph for priority`);
	}

	// The board chip appears only where boards are mixed.
	assert.equal(await kanban.locator('.pandat69-board-label').count(), 0, 'single-board Kanban has no board chip');
	const mixed = page.locator('section[aria-label="Mixed board Kanban tasks"]');
	assert.equal(await mixed.locator('.pandat69-board-label').count(), 2, 'mixed-board Kanban labels each card with its board');

	assert.deepEqual(errors, [], `no page errors (got: ${errors.join('; ')})`);
	console.log('Task actions UI: one menu in Compact, List, Kanban and detail for open, done and archived tasks; status control, priority, overdue and board chip checks passed.');
} finally {
	if (page) await page.close().catch(() => {});
	await browser.close().catch(() => {});
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
