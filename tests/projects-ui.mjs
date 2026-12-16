import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const webpack = require('webpack');
const MiniCssExtractPlugin = require('mini-css-extract-plugin');
const { chromium } = require('playwright');
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-projects-ui-'));
const shotsDir = path.join(output, 'shots');
await fs.mkdir(shotsDir, { recursive: true });
// Extract CSS the way scripts/serve-quality-fixture.mjs does, so
// lazy chunk styles such as _projects.scss (imported by
// ProjectsView, absent from main.scss) actually reach the page.
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/filters.jsx'),
	output: { path: output, filename: 'fixture.js' },
	plugins: [new MiniCssExtractPlugin({ filename: 'fixture.css' })],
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
			{ test: /\.css$/, use: [MiniCssExtractPlugin.loader, require.resolve('css-loader')] },
			{ test: /\.scss$/, use: [MiniCssExtractPlugin.loader, require.resolve('css-loader'), { loader: require.resolve('sass-loader'), options: { sassOptions: { silenceDeprecations: ['legacy-js-api'] } } }] },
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
await fs.writeFile(
	path.join(output, 'index.html'),
	'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask projects acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>'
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
const workspaceCounts = (page) =>
	page.locator('.pandat69-project-workspace-meta').innerText();

// The switcher labels must fit at both widths without truncation:
// every option is fully inside the control and its label is visible.
const assertSwitcherFits = async (page) => {
	const measurements = await page
		.locator('.pandat69-project-view-switcher')
		.evaluate((control) => ({
			controlScrollWidth: control.scrollWidth,
			controlClientWidth: control.clientWidth,
			options: [...control.querySelectorAll('.pandat69-ui-segmented-option')].map(
				(option) => ({
					label: option.querySelector('.pandat69-ui-segmented-label')?.textContent?.trim(),
					labelVisible: Boolean(
						option.querySelector('.pandat69-ui-segmented-label')?.getClientRects().length
					),
					scrollWidth: option.scrollWidth,
					clientWidth: option.clientWidth,
				})
			),
		}));
	assert.ok(
		measurements.controlScrollWidth <= measurements.controlClientWidth + 1,
		`Switcher overflows its container at this width: ${JSON.stringify(measurements)}`
	);
	assert.deepEqual(
		measurements.options.map((option) => option.label),
		['List', 'Flow', 'Gantt', 'Notes']
	);
	for (const option of measurements.options) {
		assert.ok(option.labelVisible, `Label ${option.label} is hidden at this width.`);
		assert.ok(
			option.scrollWidth <= option.clientWidth + 1,
			`Label ${option.label} is truncated at this width: ${JSON.stringify(option)}`
		);
	}
};

try {
	// Deep link (I-14): a bare ?pandatask_project= opens the project
	// workspace, not a filtered task list, and names its tab in the
	// URL. Browser Back returns to where the member came from, and
	// Forward brings the workspace back.
	const page = await openPage();
	const shell = board(page);
	await page.goto(`${base}?pandatask_project=5`);
	await shell.getByRole('heading', { name: 'Community news' }).waitFor();
	assert.equal(
		await shell.getByRole('tab', { name: 'Projects' }).getAttribute('aria-selected'),
		'true',
		'The deep link lands on the Projects tab.'
	);
	assert.match(page.url(), /pandatask_tab=projects/, 'The workspace tab is named in the URL.');
	assert.match(page.url(), /pandatask_project=5/);
	assert.match(
		await workspaceCounts(page),
		/1 open task, 2 done/,
		'The workspace header counts the project own open and done tasks.'
	);
	assert.doesNotMatch(
		await workspaceCounts(page),
		/native|external/i,
		'The workspace header drops the native and external jargon.'
	);
	await assertSwitcherFits(page);

	await page.goBack();
	await page.waitForFunction(() => !window.location.search.includes('pandatask_project'));
	assert.equal(
		await shell.getByRole('tab', { name: 'All tasks' }).getAttribute('aria-selected'),
		'true',
		'Browser Back returns to the board the member came from.'
	);
	await page.goForward();
	await shell.getByRole('heading', { name: 'Community news' }).waitFor();
	assert.equal(
		await shell.getByRole('tab', { name: 'Projects' }).getAttribute('aria-selected'),
		'true',
		'Browser Forward returns to the workspace.'
	);

	// The view switcher is a SegmentedControl: choosing Gantt keeps
	// the existing timeline URL value and switches the panel.
	await shell.getByRole('radio', { name: 'Gantt' }).click();
	await page.waitForFunction(() =>
		document
			.querySelector('.pandat69-project-view-panel')
			?.classList.contains('view-timeline')
	);
	assert.equal(
		await shell.getByRole('radio', { name: 'Gantt' }).getAttribute('aria-checked'),
		'true'
	);
	assert.match(page.url(), /pandatask_project_view=timeline/);
	await shell.getByRole('radio', { name: 'List' }).click();
	await page.waitForFunction(() =>
		document
			.querySelector('.pandat69-project-view-panel')
			?.classList.contains('view-list')
	);

	// The breadcrumb returns to the project index, whose card counts
	// the same tasks the same way (C-08).
	await shell
		.locator('.pandat69-project-workspace-breadcrumb')
		.getByRole('button', { name: 'Projects' })
		.click();
	await page.getByRole('heading', { name: 'Choose a project' }).waitFor();
	const card = shell
		.locator('.pandat69-project-card')
		.filter({ hasText: 'Community news' });
	assert.match(
		await card.locator('.pandat69-project-card-footer').innerText(),
		/1 open task, 2 done/,
		'The index card counts the same own tasks as the workspace header.'
	);
	assert.doesNotMatch(
		await shell.innerText(),
		/active direct|Board housekeeping/,
		'The index drops the direct-tasks and housekeeping jargon.'
	);

	// Opening the project in-app pushes one entry; browser Back
	// returns to the index.
	await card.getByRole('button', { name: /Community news/ }).first().click();
	await shell.getByRole('heading', { name: 'Community news' }).waitFor();
	await page.goBack();
	await page.getByRole('heading', { name: 'Choose a project' }).waitFor();

	// All tasks with this project selected pins its tab in the URL,
	// so a reload stays on the filtered list instead of becoming a
	// workspace deep link.
	await shell.getByRole('tab', { name: 'All tasks' }).click();
	await shell.locator('.pandat69-project-sidebar').getByRole('button', { name: /Community news/ }).first().click();
	await shell.locator('.pandat69-active-filters').getByText('Project: Community news').waitFor();
	assert.match(page.url(), /pandatask_tab=tasks/);
	await page.reload();
	await page.getByRole('heading', { name: 'Filters fixture' }).waitFor();
	await shell.locator('.pandat69-active-filters').getByText('Project: Community news').waitFor();
	assert.equal(
		await shell.getByRole('tab', { name: 'All tasks' }).getAttribute('aria-selected'),
		'true',
		'A reload of the filtered list stays on All tasks.'
	);
	await page.close();

	// Narrow dark workspace: labels fit at 360 and nothing overflows.
	const narrow = await openPage(360, { dark: true });
	const narrowShell = board(narrow);
	await narrow.goto(`${base}?pandatask_project=5`);
	await narrowShell.getByRole('heading', { name: 'Community news' }).waitFor();
	await assertSwitcherFits(narrow);
	assert.match(await workspaceCounts(narrow), /1 open task, 2 done/);
	assert.equal(
		await narrow.evaluate(
			() => document.documentElement.scrollWidth <= document.documentElement.clientWidth
		),
		true,
		'No horizontal overflow at 360 px in the workspace.'
	);
	await narrow.screenshot({ path: path.join(shotsDir, 'projects-workspace-narrow-dark.png') });
	await narrow.close();

	assert.deepEqual(errors, []);
	console.log(
		'Projects UI: bare project deep link opens the workspace with a named tab, browser Back and Forward return, the SegmentedControl switcher fits at 360 and 1280 with Gantt keeping its timeline URL value, index and workspace count the same open and done tasks, and a reload of the filtered All tasks list stays put (I-14, C-08) passed.'
	);
} finally {
	await browser.close();
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
