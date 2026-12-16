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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-chunk-failure-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: { fixture: path.join(root, 'tests/fixtures/chunk-failure.jsx') },
	output: { path: output, filename: '[name].js', chunkFilename: '[name].js' },
	resolve: { extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'] },
	module: { rules: [{
		test: /\.[jt]sx?$/,
		exclude: /node_modules/,
		use: { loader: require.resolve('babel-loader'), options: {
			babelrc: false,
			configFile: false,
			presets: [require.resolve('@babel/preset-react'), require.resolve('@babel/preset-typescript')],
		} },
	}, { test: /\.scss$/, type: 'asset/source' }, { test: /node_modules[\\/]mermaid[\\/]dist[\\/]/, parser: { dynamicImportMode: 'eager' } }] },
} );
await new Promise((resolve, reject) => compiler.run((error, stats) => {
	compiler.close(() => {});
	if (error || stats.hasErrors()) {
		reject(error || new Error(stats.toString({ all: false, errors: true })));
	} else {
		resolve();
	}
}));
const css = sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: ['legacy-js-api'] }).css;
await fs.writeFile(path.join(output, 'fixture.css'), css);
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask chunk failure acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const base = `http://127.0.0.1:${server.address().port}`;

const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const CHUNK_MESSAGE = 'This part of Pandatask could not load. It may have been updated.';
const FATAL_MESSAGE = 'Pandatask could not render this view.';

const openPage = async (page, routes) => {
	const errors = [];
	const warnings = [];
	// React's development build re-reports errors a boundary has caught as
	// page errors, so a chunk failure is expected there; anything else is not.
	page.on('pageerror', (error) => {
		if (!/^Loading chunk .* failed/.test(error.message)) errors.push(error.message);
	});
	page.on('console', (message) => {
		if (message.type() === 'warning') warnings.push(message.text());
	});
	for (const [pattern, behaviour] of routes) {
		await page.route(pattern, (route) => behaviour(route));
	}
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'Chunk failure fixture' }).waitFor({ timeout: 15000 });
	return { errors, warnings };
};
const focusOnBody = (page) => page.evaluate(() => document.activeElement === document.body);

try {
	// A failed lazy view chunk shows the local message in place of the
	// view, and the rest of the board keeps working.
	{
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors } = await openPage(page, [
			['**/chunk-view-a.js', (route) => route.abort()],
		]);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		await page.getByRole('tab', { name: 'Lazy view A' }).click();
		await page.getByText(CHUNK_MESSAGE).waitFor({ timeout: 15000 });
		await page.getByRole('button', { name: 'Reload', exact: true }).waitFor();
		assert.equal(await page.getByText(FATAL_MESSAGE).count(), 0, 'A chunk failure in a view must not show the fatal panel.');
		await page.getByRole('tab', { name: 'Lazy view B' }).click();
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		assert.equal(await focusOnBody(page), false, 'Focus stays on the board after a view chunk fails.');
		assert.deepEqual(errors, []);
		await page.close();
	}

	// A failed lazy dialog chunk shows the local message inside the
	// dialog, the dialog Close still works, and focus never rests on
	// <body>.
	{
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors } = await openPage(page, [
			['**/chunk-dialog-body.js', (route) => route.fulfill({ status: 404, body: '' })],
		]);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		await page.getByRole('button', { name: 'Open lazy dialog' }).click();
		const dialog = page.getByRole('dialog', { name: 'Lazy dialog' });
		await dialog.waitFor();
		await dialog.getByText(CHUNK_MESSAGE).waitFor({ timeout: 15000 });
		await dialog.getByRole('button', { name: 'Reload', exact: true }).waitFor();
		assert.equal(await page.getByText(FATAL_MESSAGE).count(), 0, 'A chunk failure in a dialog must not show the fatal panel.');
		await page.waitForFunction(() => document.activeElement !== document.body, null, { timeout: 10000 });
		await dialog.getByRole('button', { name: 'Close modal' }).click();
		await dialog.waitFor({ state: 'detached' });
		assert.equal(await focusOnBody(page), false, 'Closing the dialog after a chunk failure leaves focus off <body>.');
		await page.getByRole('tab', { name: 'Lazy view A' }).click();
		await page.getByText('View A content loaded.').waitFor({ timeout: 15000 });
		assert.deepEqual(errors, []);
		await page.close();
	}

	// A lazy component that owns its own Modal (like NoteDialog) gets a
	// dialog shell from the boundary, so it can still be closed.
	{
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors } = await openPage(page, [
			['**/chunk-self-modal.js', (route) => route.abort()],
		]);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		await page.getByRole('button', { name: 'Open self-owned dialog' }).click();
		const dialog = page.getByRole('dialog', { name: 'Self-owned dialog' });
		await dialog.getByText(CHUNK_MESSAGE).waitFor({ timeout: 15000 });
		assert.equal(await page.getByText(FATAL_MESSAGE).count(), 0);
		await page.waitForFunction(() => document.activeElement !== document.body, null, { timeout: 10000 });
		await dialog.getByRole('button', { name: 'Close modal' }).click();
		await dialog.waitFor({ state: 'detached' });
		assert.equal(await focusOnBody(page), false, 'Closing a self-owned dialog after a chunk failure leaves focus off <body>.');
		assert.deepEqual(errors, []);
		await page.close();
	}

	// The completion and reopen dialogs load from CompletionProvider, which
	// sits above the board's AppErrorBoundary: a failed chunk shows the
	// prompt in a dialog that closes, and the board behind it survives.
	for (const [chunk, opener, title] of [
		['task-completion-dialog', 'Complete the task', 'Complete task'],
		['reopen-task-dialog', 'Reopen the task', 'Reopen task'],
	]) {
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors } = await openPage(page, [
			[`**/${chunk}.js`, (route) => route.abort()],
		]);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		await page.getByRole('button', { name: opener }).click();
		const dialog = page.getByRole('dialog', { name: title });
		await dialog.getByText(CHUNK_MESSAGE).waitFor({ timeout: 15000 });
		await dialog.getByRole('button', { name: 'Reload', exact: true }).waitFor();
		assert.equal(await page.getByText(FATAL_MESSAGE).count(), 0, `A failed ${title} chunk must not show the fatal panel.`);
		await page.waitForFunction(() => document.activeElement !== document.body, null, { timeout: 10000 });
		await dialog.getByRole('button', { name: 'Close modal' }).click();
		await dialog.waitFor({ state: 'detached' });
		assert.equal(await focusOnBody(page), false, `Closing the ${title} prompt leaves focus off <body>.`);
		// The board survived: its heading is there and a view still loads.
		await page.getByRole('heading', { name: 'Chunk failure fixture' }).waitFor();
		await page.getByRole('tab', { name: 'Lazy view A' }).click();
		await page.getByText('View A content loaded.').waitFor({ timeout: 15000 });
		assert.deepEqual(errors, []);
		await page.close();
	}

	// The optional reporter hides quietly on a chunk failure and logs
	// one warning, instead of the fatal panel.
	{
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors, warnings } = await openPage(page, [
			['**/chunk-reporter.js', (route) => route.abort()],
		]);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		// The lazyWithRetry pause sits between the two failed attempts, so
		// poll for the warning instead of assuming a fixed delay.
		const deadline = Date.now() + 20000;
		let reporterWarnings = [];
		while (Date.now() < deadline) {
			reporterWarnings = warnings.filter((text) => text.includes('could not load part of the board'));
			if (reporterWarnings.length > 0) break;
			await page.waitForTimeout(250);
		}
		assert.equal(reporterWarnings.length, 1, `A failed reporter chunk logs one warning (got ${reporterWarnings.length}: ${reporterWarnings.join(' | ')}).`);
		assert.equal(await page.getByText(FATAL_MESSAGE).count(), 0, 'A failed reporter chunk must not show the fatal panel.');
		assert.equal(await page.getByText(CHUNK_MESSAGE).count(), 0, 'A failed reporter chunk stays quiet.');
		assert.deepEqual(errors, []);
		await page.close();
	}

	// An ordinary render error still reaches AppErrorBoundary.
	{
		const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
		const { errors } = await openPage(page, []);
		await page.getByText('View B content loaded.').waitFor({ timeout: 15000 });
		await page.getByRole('tab', { name: 'Broken view' }).click();
		await page.getByText(FATAL_MESSAGE).waitFor({ timeout: 15000 });
		assert.equal(await page.getByText(CHUNK_MESSAGE).count(), 0, 'A render error must not show the local chunk message.');
		assert.ok(errors.length > 0 && errors.every((message) => message === 'Render blew up'), 'React reports only the deliberate render error.');
		await page.close();
	}

	console.log('Chunk failure UI: a failed view chunk and a failed dialog chunk show the local reload prompt in place with the board still working and focus off <body>, the completion and reopen dialogs fail into a closable prompt that leaves the board standing, the reporter hides quietly with one warning, and a render error still reaches the fatal panel, passed.');
} finally {
	await browser.close();
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
