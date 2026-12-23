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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-inbox-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/inbox.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask inbox acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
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

const liveText = (page) => page.evaluate(() => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' '));
const waitLive = async (page, text) => {
	await page.waitForFunction((expected) => [...document.querySelectorAll('[aria-live]')].map((r) => r.textContent || '').join(' ').includes(expected), text, { timeout: 10000 });
};
const rowWith = (page, name) => page.locator('.pandat69-inbox-item', { hasText: name });

let page;
try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'My inbox' }).waitFor({ timeout: 15000 });

	const list = page.locator('.pandat69-inbox-list');
	await list.locator('.pandat69-inbox-item').first().waitFor({ timeout: 10000 });
	assert.equal(await list.locator('.pandat69-inbox-item').count(), 4, 'four captured items are listed');
	const initialInboxRequest = await page.evaluate(() => window.inboxFixture.requests().find((request) => request.method === 'GET' && request.path === 'users/me/inbox'));
	assert.equal(initialInboxRequest.params.status, 'open', 'the inbox asks for open items');

	// States and sources read as the D3 names, never the stored values.
	const listText = await list.innerText();
	for (const expected of ['New', 'Reviewed', 'Quick add', 'Browser extension', 'AI assistant', 'Email']) {
		assert.ok(listText.includes(expected), `inbox list shows ${expected}`);
	}
	for (const raw of ['untriaged', 'Untriaged', 'pandatask_quick_add', 'browser_extension']) {
		assert.equal(listText.includes(raw), false, `inbox list must not show ${raw}`);
	}
	assert.doesNotMatch(listText, /\bmcp\b/i, 'inbox list must not show the internal mcp source');

	// One primary action per row: Triage. Mark reviewed and Discard stay secondary.
	for (const name of ['Idea from the weekend', 'Article to read', 'Voice note transcript', 'Email thread to file']) {
		const row = rowWith(page, name);
		assert.equal(await row.locator('.pandat69-button-primary').count(), 1, `one primary action in the row for ${name}`);
		assert.match(await row.locator('.pandat69-button-primary').innerText(), /Triage/, `the primary action for ${name} is Triage`);
	}

	// Capture keeps focus in the field and announces the capture.
	const captureTitle = page.locator('#pandat69-inbox-title');
	await captureTitle.fill('A new idea');
	await page.getByRole('button', { name: 'Capture', exact: true }).click();
	await waitLive(page, 'Captured “A new idea”.');
	await page.waitForFunction(
		() => document.activeElement?.id === 'pandat69-inbox-title',
		null,
		{ timeout: 10000 }
	);
	assert.equal(await captureTitle.inputValue(), '', 'capture field is cleared for the next item');
	assert.equal(await list.locator('.pandat69-inbox-item').count(), 5, 'the captured item joins the list');
	assert.match(await list.locator('.pandat69-inbox-item').first().innerText(), /A new idea/, 'the new item is listed first');

	// Discard removes the row, announces it, and Undo brings it back.
	const articleRow = rowWith(page, 'Article to read');
	await articleRow.getByRole('button', { name: 'Discard', exact: true }).click();
	await page.waitForFunction(
		() => ![...document.querySelectorAll('.pandat69-inbox-item-title')].some((el) => el.textContent.includes('Article to read')),
		null,
		{ timeout: 10000 }
	);
	await waitLive(page, 'Discarded “Article to read”.');
	assert.equal(
		await page.evaluate(() => window.inboxFixture.getTask(12).archived),
		1,
		'discard archives the item server-side (fixture state)'
	);
	assert.notEqual(
		await page.evaluate(() => document.activeElement?.tagName),
		'BODY',
		'focus is not left on the page body after discarding a row'
	);
	await page.locator('.pandat69-ui-toast', { hasText: 'Discarded “Article to read”.' })
		.getByRole('button', { name: 'Undo' })
		.click();
	await rowWith(page, 'Article to read').waitFor({ timeout: 10000 });
	await waitLive(page, 'Restored “Article to read”.');
	assert.equal(
		await page.evaluate(() => window.inboxFixture.getTask(12).archived),
		0,
		'Undo un-archives the item'
	);

	// Triage files the item under a board, project and category in one dialog.
	const emailRow = rowWith(page, 'Email thread to file');
	await emailRow.getByRole('button', { name: 'Triage', exact: true }).click();
	const dialog = page.getByRole('dialog', { name: 'Triage item' });
	await dialog.waitFor({ timeout: 10000 });
	const destination = page.getByRole('combobox', { name: 'Destination board' });
	await destination.click();
	await page.getByRole('option', { name: 'Example Group', exact: true }).waitFor({ timeout: 10000 });
	await page.getByRole('option', { name: 'Example Group', exact: true }).click();

	const projectSelect = page.getByLabel('Project', { exact: true });
	await projectSelect.waitFor({ timeout: 10000 });
	assert.equal(await projectSelect.isDisabled(), false, 'project choices unlock once a board is chosen');
	await projectSelect.selectOption('500');
	const categorySelect = page.getByLabel('Category', { exact: true });
	await categorySelect.selectOption('101');

	await page.waitForFunction(
		() => window.inboxFixture.requests().some(
			(request) =>
				request.method === 'POST' &&
				request.path === 'tasks/14/move-preview' &&
				request.data.project_id === 500 &&
				request.data.category_id === 101
		),
		null,
		{ timeout: 10000 }
	);
	// A slow list keeps the filed row on screen after the dialog has closed, so
	// focus first returns to its Triage button and then has to leave with the row.
	await page.evaluate(() => window.inboxFixture.delayInbox(800));
	await dialog.getByRole('button', { name: 'Move to board', exact: true }).click();
	await dialog.waitFor({ state: 'detached', timeout: 10000 });
	assert.equal(await emailRow.count(), 1, 'the filed row is still listed when the dialog closes');
	await page.waitForFunction(
		() => ![...document.querySelectorAll('.pandat69-inbox-item-title')].some((el) => el.textContent.includes('Email thread to file')),
		null,
		{ timeout: 10000 }
	);
	assert.equal(
		await page.evaluate(() => Boolean(document.activeElement?.closest('.pandat69-inbox-item[data-task-id]'))),
		true,
		'focus moves to a neighbouring inbox item when the filed row leaves the list'
	);
	const triaged = await page.evaluate(() => window.inboxFixture.getTask(14));
	assert.equal(triaged.board_name, 'group_10', 'triage moves the item to the chosen board');
	assert.equal(triaged.project_id, 500, 'triage sets the chosen project');
	assert.equal(triaged.category_id, 101, 'triage sets the chosen category');
	assert.equal(triaged.inbox_state, null, 'triage clears the inbox state');

	assert.deepEqual(errors, []);
	console.log('Inbox UI: D3 state and source names, one primary Triage action per row, capture keeps focus and announces Captured, discard with Undo, and triage to board, project and category in one dialog.');
} catch (error) {
	if (page) await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
	console.error(`Failure screenshot: ${output}/failure.png`);
	throw error;
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
}
