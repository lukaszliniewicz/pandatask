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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-filters-ui-'));
const shotsDir = path.join(output, 'shots');
await fs.mkdir(shotsDir, { recursive: true });
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/filters.jsx'),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'] },
	module: {
		rules: [
			{
				test: /\.[jt]sx?$/,
				exclude: /node_modules/,
				use: {
					loader: require.resolve('babel-loader'),
					options: {
						babelrc: false,
						configFile: false,
						presets: [
							require.resolve('@babel/preset-react'),
							require.resolve('@babel/preset-typescript'),
						],
					},
				},
			},
			{ test: /\.scss$/, type: 'asset/source' },
			{ test: /\.css$/, type: 'asset/source' },
			{
				test: /node_modules[\\/]mermaid[\\/]dist[\\/]/,
				parser: { dynamicImportMode: 'eager' },
			},
		],
	},
});
await new Promise((resolve, reject) =>
	compiler.run((error, stats) => {
		compiler.close(() => {});
		if (error || stats.hasErrors()) {
			reject(error || new Error(stats.toString({ all: false, errors: true })));
		} else {
			resolve();
		}
	})
);
const css = sass.compile(path.join(root, 'assets/scss/main.scss'), {
	silenceDeprecations: ['legacy-js-api'],
}).css;
await fs.writeFile(path.join(output, 'fixture.css'), css);
await fs.writeFile(
	path.join(output, 'index.html'),
	'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask filters acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>'
);
const server = http.createServer(async (request, response) => {
	const pathname = new URL(request.url, 'http://localhost').pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
	response.setHeader('Cache-Control', 'no-store');
	response.setHeader(
		'Content-Type',
		filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html'
	);
	try {
		response.end(await fs.readFile(path.join(output, filename)));
	} catch {
		response.writeHead(404).end();
	}
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const base = `http://127.0.0.1:${server.address().port}/`;


const browser = await chromium.launch({
	headless: true,
	args: ['--disable-gpu', '--disable-dev-shm-usage'],
});
const errors = [];
const openPage = async (width = 1280, { dark = false } = {}) => {
	const page = await browser.newPage({ viewport: { width, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	if (dark) {
		await page.emulateMedia({ colorScheme: 'dark' });
	}
	await page.goto(base);
	await page.getByRole('heading', { name: 'Filters fixture' }).waitFor();
	await page.locator('.pandat69-compact-title').first().waitFor({ timeout: 20000 });
	return page;
};
const board = (page) => page.locator('.pandat69-container').first();
const row = (page, id) => page.locator(`[data-task-id="${id}"]`);
const activeLabel = (page) =>
	page.evaluate(() => document.activeElement?.getAttribute('aria-label') || '');
const waitActive = async (page, predicate, message) => {
	await page.waitForFunction(
		(expected) => {
			const element = document.activeElement;
			return (
				(element?.getAttribute('aria-label') || '').includes(expected) ||
				(element?.textContent || '').trim() === expected
			);
		},
		predicate,
		{ timeout: 10000 }
	).catch(async () => {
		assert.fail(`${message} (active: ${await activeLabel(page)} / ${await page.evaluate(() => document.activeElement?.textContent?.trim() || '')})`);
	});
};

try {
	// Defaults: the Open tasks chip names the hidden default filter, the
	// done task is hidden, and no button claims a non-default state.
	const page = await openPage();
	const shell = board(page);
	assert.match(await shell.locator('.pandat69-active-filters').textContent(), /Open tasks/);
	assert.equal(await shell.getByRole('button', { name: 'Remove Open tasks filter' }).count(), 1);
	assert.equal(await row(page, 204).count(), 0, 'A done task is hidden by the default Open tasks filter.');
	const filterButton = shell.getByRole('button', { name: 'Filter by status' });
	assert.equal(await filterButton.getAttribute('aria-pressed'), null, 'The filter button is not pressed at the defaults.');
	assert.equal(await shell.getByRole('button', { name: 'Reset filters' }).count(), 0, 'No Reset at the defaults.');
	const sortButton = shell.getByRole('button', { name: 'Sort tasks' });
	assert.equal(await sortButton.getAttribute('aria-pressed'), null, 'The sort button is not pressed at the default sort.');
	// I-22: loading the board reads no statuses for the filter bar; the
	// first open of the status filter reads them once, and closing the
	// menu without choosing leaves the filters at their defaults.
	assert.equal(await page.evaluate(() => window.__statusReads || 0), 0, 'Loading the board makes no statuses read for the filter bar.');
	await filterButton.click();
	await page.getByRole('menuitemradio', { name: 'Pending' }).waitFor();
	await page.waitForFunction(() => (window.__statusReads || 0) >= 1);
	assert.equal(await page.evaluate(() => window.__statusReads), 1, 'Opening the status filter reads statuses once.');
	await page.keyboard.press('Escape');
	assert.equal(await page.getByRole('menuitemradio', { name: 'Pending' }).count(), 0, 'Escape closes the status menu without choosing.');

	// Removing the Open tasks chip shows all states; focus lands on
	// Reset, which appears because All states differs from the default.
	await shell.getByRole('button', { name: 'Remove Open tasks filter' }).click();
	await row(page, 204).waitFor();
	await waitActive(page, 'Reset filters', 'Focus should land on Reset after removing the only chip before it.');
	assert.equal(await shell.getByRole('button', { name: 'Remove Open tasks filter' }).count(), 0);

	// Reset returns to the defaults and focus lands on the chip row.
	await shell.getByRole('button', { name: 'Reset filters' }).click();
	await page.waitForFunction(() => document.querySelectorAll('.pandat69-ui-chip-action').length === 1);
	assert.equal(await row(page, 204).count(), 0, 'Reset hides done tasks again.');
	await waitActive(page, 'Remove Open tasks filter', 'Focus should land on the Open tasks chip after Reset.');

	// Waiting-on filter (A-25): the subtask stays under its parent as
	// muted context, and its plain sibling is filtered out.
	await shell.getByRole('button', { name: 'Show only tasks waiting on another task' }).click();
	await row(page, 206).waitFor();
	await row(page, 205).waitFor();
	assert.match(await row(page, 205).getAttribute('class'), /pandat69-filter-context-row/, 'The parent row is context.');
	assert.equal(await row(page, 207).count(), 0, 'A non-matching sibling is filtered out.');
	const parentBox = await row(page, 205).boundingBox();
	const childBox = await row(page, 206).boundingBox();
	assert.ok(childBox.y > parentBox.y, 'The waiting subtask renders below its parent, not at the top level.');
	assert.ok(
		await row(page, 205).locator('.pandat69-compact-title').isEnabled(),
		'The context parent row is still openable.'
	);

	// Mine on top: two non-default filters badge and press the filter
	// button. A non-default sort presses the sort button.
	await shell.getByRole('switch', { name: 'Show my assigned tasks only' }).click();
	await shell.locator('.pandat69-filter-count').waitFor();
	assert.equal((await shell.locator('.pandat69-filter-count').textContent()).trim(), '2');
	const pressedFilter = shell.getByRole('button', { name: /Filter by status, 2 active filters/ });
	assert.equal(await pressedFilter.getAttribute('aria-pressed'), 'true');
	assert.match(await pressedFilter.getAttribute('class'), /active/, 'The pressed filter button carries the active style.');
	await sortButton.focus();
	await page.keyboard.press('ArrowDown');
	await page.getByRole('menuitemradio', { name: 'Name (A-Z)' }).click();
	await page.waitForFunction(() => document.querySelector('[aria-label="Sort tasks"]')?.getAttribute('aria-pressed') === 'true');
	assert.match(await sortButton.getAttribute('class'), /active/, 'A non-default sort gives the sort button the active style.');

	// Removing the waiting chip (index 1 of Open, Waiting, Mine) moves
	// focus to the next chip; removing Mine then moves it to Reset (the
	// sort still differs from the default).
	await shell.getByRole('button', { name: 'Remove waiting-on filter' }).click();
	await waitActive(page, 'Remove mine-only filter', 'Focus should land on the next chip after removal.');
	await shell.getByRole('button', { name: 'Remove mine-only filter' }).click();
	await waitActive(page, 'Reset filters', 'Focus should land on Reset when no next chip remains.');
	assert.equal(await pressedFilter.count(), 0, 'The badge count clears when the filters clear.');
	await shell.getByRole('button', { name: 'Reset filters' }).click();
	await page.waitForFunction(() => document.querySelectorAll('.pandat69-ui-chip-action').length === 1);
	assert.equal(await sortButton.getAttribute('aria-pressed'), null, 'Reset restores the default sort.');

	// Selected project: chip on All tasks, dropped on Notes (URL and
	// sidebar highlight), kept on Projects where removing it lands on
	// the project index heading.
	await shell.getByRole('button', { name: /Another test/ }).first().click();
	await shell.locator('.pandat69-active-filters').getByText('Project: Another test').waitFor();
	assert.match(page.url(), /pandatask_project=4/);
	// The chip and the address change before the narrower list has loaded.
	await row(page, 203).waitFor({ state: 'detached' });

	await shell.getByRole('tab', { name: 'Notes' }).click();
	await page.waitForFunction(() => !window.location.search.includes('pandatask_project'));
	assert.equal(await shell.getByRole('tab', { name: 'Notes' }).getAttribute('aria-selected'), 'true');
	assert.equal(
		await shell.getByRole('button', { name: 'All tasks' }).getAttribute('aria-pressed'),
		'true',
		'The sidebar highlight returns to All tasks on a tab that ignores the project.'
	);

	// Choosing a project in the sidebar while on Notes lands on All
	// tasks with that project in one history entry; Back returns.
	const historyBeforeSidebarPick = await page.evaluate(() => window.history.length);
	await shell.locator('.pandat69-project-sidebar').getByRole('button', { name: /Another test/ }).click();
	await shell.getByRole('tab', { name: 'All tasks' }).waitFor();
	await page.waitForFunction(() => document.querySelector('[role="tab"][aria-selected="true"]')?.textContent?.includes('All tasks'));
	await shell.locator('.pandat69-active-filters').getByText('Project: Another test').waitFor();
	assert.match(page.url(), /pandatask_project=4/, 'The sidebar pick carries the project to All tasks.');
	assert.equal(await shell.getByRole('tab', { name: 'All tasks' }).getAttribute('aria-selected'), 'true', 'The sidebar pick leaves Notes for All tasks.');
	assert.equal(await page.evaluate(() => window.history.length), historyBeforeSidebarPick + 1, 'The sidebar pick adds exactly one history entry.');
	await page.goBack();
	await page.waitForFunction(() => window.location.search.includes('pandatask_tab=notes'));
	assert.equal(await shell.getByRole('tab', { name: 'Notes' }).getAttribute('aria-selected'), 'true', 'Back returns to Notes.');
	assert.doesNotMatch(page.url(), /pandatask_project=/, 'Back to Notes drops the project again.');

	await shell.getByRole('tab', { name: 'All tasks' }).click();
	await row(page, 201).waitFor();
	assert.equal(await shell.locator('.pandat69-active-filters').getByText('Project:').count(), 0, 'The dropped project does not come back.');

	await shell.getByRole('button', { name: /Another test/ }).first().click();
	await shell.locator('.pandat69-active-filters').getByText('Project: Another test').waitFor();
	await shell.getByRole('tab', { name: 'Projects' }).click();
	await shell.locator('.pandat69-active-filters').getByText('Project: Another test').waitFor();
	assert.match(page.url(), /pandatask_project=4/, 'Projects keeps the selected project.');
	await shell.getByRole('button', { name: 'Remove project filter' }).click();
	await page.getByRole('heading', { name: 'Choose a project' }).waitFor();
	const focusAfterProject = await page.evaluate(() => document.activeElement?.id || '');
	assert.equal(focusAfterProject, 'pandatask-project-index-title', 'Removing the project chip lands focus on the index heading, never body.');
	await page.close();

	// A-05: with Expand subtasks on, a parent that appears when the
	// status filter changes (Done parent, open subtask) renders open.
	const expandPage = await openPage();
	const expandShell = board(expandPage);
	await expandShell.locator('.pandat69-filters').getByRole('button', { name: 'Expand subtasks' }).click();
	assert.equal(await row(expandPage, 208).count(), 0, 'The done parent starts hidden by Open tasks.');
	await row(expandPage, 209).waitFor();
	await expandShell.getByRole('button', { name: 'Remove Open tasks filter' }).click();
	await row(expandPage, 208).waitFor();
	assert.equal(
		await row(expandPage, 208).locator('.pandat69-expand-btn').getAttribute('aria-expanded'),
		'true',
		'A parent appearing after a filter change is expanded while the toggle is on.'
	);
	assert.ok(await row(expandPage, 209).isVisible(), 'Its subtask is visible underneath it.');
	await expandPage.close();

	// Menu keyboard behaviour in the shared Menu (ArrowDown opens the
	// closed trigger; Tab moves on to the next control, Shift+Tab back).
	const menuPage = await openPage();
	const menuShell = board(menuPage);
	const menuSort = menuShell.getByRole('button', { name: 'Sort tasks' });
	await menuSort.focus();
	await menuPage.keyboard.press('ArrowDown');
	await menuPage.getByRole('menu', { name: 'Sort tasks' }).waitFor();
	await menuPage.keyboard.press('Escape');
	await menuSort.focus();
	await menuPage.keyboard.press('Enter');
	await menuPage.getByRole('menu', { name: 'Sort tasks' }).waitFor();
	await menuPage.keyboard.press('Tab');
	assert.equal(
		await menuPage.evaluate(() => document.activeElement?.getAttribute('aria-label')?.startsWith('Filter by status') === true),
		true,
		'Tab closes the menu and moves to the next control.'
	);
	await menuPage.keyboard.press('ArrowDown');
	await menuPage.getByRole('menu', { name: 'Filter by status' }).waitFor();
	await menuPage.keyboard.press('Shift+Tab');
	assert.equal(
		await menuPage.evaluate(() => document.activeElement?.getAttribute('aria-label') === 'Sort tasks'),
		true,
		'Shift+Tab closes the menu back to the previous control.'
	);
	await menuPage.close();

	// Narrow dark smoke check: chips fit without horizontal overflow.
	const narrow = await openPage(360, { dark: true });
	assert.equal(
		await narrow.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth),
		true,
		'No horizontal overflow at 360 px in dark.'
	);
	await narrow.screenshot({ path: path.join(shotsDir, 'filters-narrow-dark.png') });
	await narrow.close();

	assert.deepEqual(errors, []);
	console.log('Filters UI: chip row (default, removal, reset, focus), button pressed/badge/active states, waiting-on context parent (A-25), expand toggle after a filter change (A-05), project chip and drop/keep by tab, and shared Menu ArrowDown/Tab keyboard behaviour passed.');
} finally {
	await browser.close();
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
