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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-work-log-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/work-reporting.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask work log acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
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
const watchErrors = (page) => page.on('pageerror', (error) => errors.push(error.message));

let page;
try {
	// Personal work log: plain heading, real tabs, search-aware panels.
	page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
	watchErrors(page);
	await page.goto(base + '/?mode=personal');
	await page.getByRole('heading', { name: 'Work log' }).waitFor({ timeout: 15000 });

	const bodyText = await page.locator('body').innerText();
	assert.equal(bodyText.includes('Record work, review where the time went'), false, 'no marketing copy on the work log');
	assert.equal(bodyText.includes('timesheet theatre'), false, 'no marketing eyebrow copy on the work log');
	const headerBackground = await page.locator('.pandat69-work-log-header').evaluate((el) => getComputedStyle(el).backgroundImage);
	assert.equal(headerBackground.includes('gradient'), false, 'the work log header is not a gradient hero card');

	const workLogTab = page.getByRole('tab', { name: /Work log/ });
	const workReportTab = page.getByRole('tab', { name: /Work report/ });
	await workLogTab.waitFor({ timeout: 10000 });
	assert.equal(await workLogTab.getAttribute('aria-selected'), 'true', 'the log tab starts selected');
	const tabBox = await workLogTab.boundingBox();
	assert.ok(tabBox && tabBox.height >= 40, `work log tabs are at least 40px tall (got ${tabBox?.height})`);

	await workReportTab.click();
	await page.waitForFunction(
		() => document.querySelector('[role="tab"][aria-selected="true"]')?.textContent.includes('Work report'),
		null,
		{ timeout: 10000 }
	);
	assert.equal(await workReportTab.getAttribute('aria-selected'), 'true', 'the report tab selects on click');
	await page.locator('.pandat69-work-report-metrics').waitFor({ timeout: 10000 });
	await workLogTab.click();
	await page.getByRole('heading', { name: 'Recorded work' }).waitFor({ timeout: 10000 });

	// Day totals read as durations, never as an uppercased unit.
	const dayTotal = await page.locator('.pandat69-work-entry-day h4 strong').first().innerText();
	assert.match(dayTotal, /\d+\s*(min|h)\b/, `day total reads as a duration (got "${dayTotal}")`);
	assert.doesNotMatch(dayTotal, /\b\d+M\b/, 'day total is never an uppercased 1M');

	// Search reaches the suggestions panel, not just the entry list.
	const suggestions = page.locator('.pandat69-work-suggestions');
	await suggestions.getByText('Example Group meeting').waitFor({ timeout: 10000 });
	await suggestions.getByText('Website planning call').waitFor({ timeout: 10000 });
	const search = page.getByLabel('Search work', { exact: true });
	await search.fill('Website planning');
	await suggestions.getByText('Website planning call').waitFor({ timeout: 10000 });
	await page.waitForFunction(
		() => !document.querySelector('.pandat69-work-suggestions')?.textContent.includes('Example Group meeting'),
		null,
		{ timeout: 10000 }
	);
	await search.fill('');
	await suggestions.getByText('Example Group meeting').waitFor({ timeout: 10000 });
	await page.close();

	// Group work logs: roster totals follow the active filters.
	page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
	watchErrors(page);
	await page.goto(base + '/?mode=group');
	await page.getByRole('heading', { name: 'Member work logs' }).waitFor({ timeout: 15000 });
	const presenterButton = page.locator('.pandat69-work-presenter-list button', { hasText: 'Alex Taylor' });
	await presenterButton.waitFor({ timeout: 10000 });
	const unfilteredTotal = await presenterButton.locator('small').innerText();
	assert.match(unfilteredTotal, /in this period/, 'roster total starts as the period total');
	await page.getByLabel('Search work', { exact: true }).fill('Split operations');
	await page.waitForFunction(
		(expected) => {
			const button = [...document.querySelectorAll('.pandat69-work-presenter-list button')]
				.find((el) => el.textContent.includes('Alex Taylor'));
			const small = button?.querySelector('small')?.textContent.trim();
			return small && small !== expected && small.includes('with these filters');
		},
		unfilteredTotal,
		{ timeout: 15000 }
	);
	await page.close();

	// Group dead end, for an administrator: where to switch it on.
	page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
	watchErrors(page);
	await page.goto(base + '/?mode=group-off-admin');
	await page.getByText('Turn them on in this group\'s work log settings.').waitFor({ timeout: 15000 });
	const settingsLink = page.getByRole('link', { name: 'Work log settings' });
	await settingsLink.waitFor({ timeout: 10000 });
	assert.match(await settingsLink.getAttribute('href') || '', /\/admin\/work-log-settings$/, 'admin dead end links to the work log settings screen');
	assert.equal(await page.locator('.pandat69-work-presenters').count(), 0, 'no roster is shown while shared work logs are off');
	await page.close();

	// Group dead end, for a plain member: that the group has not turned it on.
	page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
	watchErrors(page);
	await page.goto(base + '/?mode=group-off-member');
	await page.getByText('This group has not turned them on.').waitFor({ timeout: 15000 });
	assert.equal(await page.getByRole('link', { name: 'Work log settings' }).count(), 0, 'members get no settings link');
	assert.equal(await page.locator('.pandat69-work-presenters').count(), 0, 'no roster is shown to members while off');
	await page.close();

	// The board Report tab is the task report only; the work report lives
	// under the work log tabs, with no second switch back.
	page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
	watchErrors(page);
	await page.goto(base + '/?mode=reports');
	await page.locator('.pandat69-reports').waitFor({ timeout: 15000 });
	await page.waitForTimeout(800);
	assert.equal(await page.getByRole('tab', { name: /Work log/ }).count(), 0, 'the task report has no work log tab switch');
	assert.equal(await page.getByRole('tab', { name: /Work report/ }).count(), 0, 'the task report has no work report tab switch');
	const reportsText = await page.locator('.pandat69-reports').innerText();
	assert.equal(reportsText.includes('Needs confirmation'), false, 'the task report is not the work log');
	await page.close();

	assert.deepEqual(errors, []);
	console.log('Work log UI: plain heading with no hero or marketing copy, real 40px Work log and Work report tabs, durations read as minutes, search filters the suggestions panel, group roster totals follow filters, the group dead end speaks to admins and members differently, and the board Report tab is the task report only.');
} catch (error) {
	if (page) await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
	console.error(`Failure screenshot: ${output}/failure.png`);
	throw error;
} finally {
	await browser.close();
	await new Promise((resolve) => server.close(resolve));
}
