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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-move-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/task-move.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Task move dialog acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const browser = await chromium.launch({ headless: true });
const errors = [];
let page;
const TASK_NAME = 'Prepare the community newsletter';
const SUBTASK_MESSAGE =
	'This task has subtasks. Move or detach the subtasks first, then move this task.';
const PROJECT_BLOCKER =
	'The project this task belongs to is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.';
const PROJECT_NOTE =
	'The project this task belongs to is not on the destination board, so it will be removed when the task moves.';
const REFUSED_REASON =
	'You are not a member of this group, so you cannot move tasks to its board.';

const shot = async (name) => {
	const file = path.join(output, name);
	await page.screenshot({ path: file, fullPage: false });
	console.log(`Screenshot: ${file}`);
};

try {
	page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	const moveButton = page.getByRole('button', {
		name: `Task actions for ${TASK_NAME}`,
	});
	const dialog = page.locator('.pandat69-react-modal');
	const destination = page.getByRole('combobox', { name: 'Destination board' });
	const moveTask = page.getByRole('button', { name: 'Move task', exact: true });
	const clearCheckbox = page.getByRole('checkbox', {
		name: 'Clear details the destination does not have',
	});
	const requests = () =>
		page.evaluate(() => window.moveFixture.requests());
	const boardRequests = async (scope) =>
		(await requests()).filter(
			(request) =>
				request.method === 'GET' &&
				request.path === 'users/me/boards' &&
				(scope === undefined || request.params.scope === scope)
		);
	const previewRequests = async () =>
		(await requests()).filter((request) => request.path === 'tasks/42/move-preview');
	const openDialog = async () => {
		await moveButton.waitFor({ timeout: 8000 });
		await moveButton.click();
		await page.getByRole('menuitem', { name: 'Move to another board' }).click();
		await page.getByRole('heading', { name: 'Move task' }).waitFor({ timeout: 8000 });
	};
	const assertFocusBackOnMove = async () => {
		await page.waitForFunction(
			(name) => document.activeElement?.getAttribute('aria-label') === name,
			`Task actions for ${TASK_NAME}`,
			{ timeout: 8000 }
		);
	};

	// Member: destinations, search, automatic preview, severities, reasons.
	await page.goto(`${url}?viewer=member`);
	await openDialog();
	await page.waitForFunction(
		() => document.activeElement?.getAttribute('role') === 'combobox',
		undefined,
		{ timeout: 8000 }
	);

	assert.equal(await page.getByRole('button', { name: 'Preview move' }).count(), 0);
	const headingBox = await page
		.getByRole('heading', { name: 'Move task' })
		.boundingBox();
	const taskNameBox = await dialog.getByText(TASK_NAME, { exact: true }).boundingBox();
	assert.ok(taskNameBox && headingBox && taskNameBox.y > headingBox.y, 'task name sits below the title');
	const nameSize = await dialog.getByText(TASK_NAME, { exact: true }).evaluate((node) => parseFloat(getComputedStyle(node).fontSize));
	assert.ok(nameSize >= 15, `task name is legible (${nameSize}px)`);
	const checkboxBox = await clearCheckbox.boundingBox();
	const checkboxLabelBox = await dialog.getByText('Clear details the destination does not have', { exact: true }).boundingBox();
	const helper = dialog.getByText('Task identity, history, comments, attachments, work records and follow-up lineage are preserved.');
	const helperBox = await helper.boundingBox();
	assert.ok(
		Math.abs(checkboxBox.y + checkboxBox.height / 2 - (checkboxLabelBox.y + checkboxLabelBox.height / 2)) < 8,
		'the checkbox sits on its label row'
	);
	assert.ok(checkboxLabelBox.x > checkboxBox.x + checkboxBox.width - 1, 'the label text follows the checkbox');
	assert.ok(helperBox.y >= checkboxLabelBox.y + checkboxLabelBox.height - 1, 'the helper text sits under the label');
	const helperTextStart = helperBox.x + (await helper.evaluate((node) => parseFloat(getComputedStyle(node).paddingInlineStart)));
	assert.ok(Math.abs(helperTextStart - checkboxLabelBox.x) < 4, 'the helper text lines up with the label text');
	assert.ok(await helper.evaluate((node) => parseFloat(getComputedStyle(node).fontSize)) >= 14, 'the helper text is legible');
	assert.equal(await clearCheckbox.getAttribute('aria-describedby') !== null, true, 'the helper text describes the checkbox');
	assert.equal(await moveTask.isDisabled(), true);
	await page.getByText('Choose a destination board.', { exact: true }).waitFor();

	await destination.click();
	await page.getByRole('option', { name: 'My Tasks', exact: true }).waitFor({ timeout: 8000 });
	assert.deepEqual(
		await page.getByRole('option').allTextContents(),
		['My Tasks', 'Events', 'Example Group'],
		'personal board first, then groups by name, current board not offered'
	);
	assert.ok(
		(await requests()).some((request) => request.path === 'meta'),
		'administrator state is read from site metadata'
	);
	assert.equal((await boardRequests('all')).length, 0, 'no scope=all request before typing');

	await destination.fill('example');
	await page.waitForFunction(
		() =>
			window.moveFixture
				.requests()
				.some(
					(request) =>
						request.method === 'GET' &&
						request.path === 'users/me/boards' &&
						request.params.search === 'example'
				),
		undefined,
		{ timeout: 8000 }
	);
	await page.waitForFunction(
		() =>
			[...document.querySelectorAll('[role="option"]')]
				.map((element) => element.textContent.trim())
				.join('|') === 'Example Group',
		undefined,
		{ timeout: 8000 }
	);
	const searchRequest = (await boardRequests()).at(-1);
	assert.equal(searchRequest.params.search, 'example');
	assert.equal(searchRequest.params.limit, 20);
	assert.equal(searchRequest.params.scope, undefined);

	await page.getByRole('option', { name: 'Example Group', exact: true }).click();
	await page.getByText(SUBTASK_MESSAGE).waitFor({ timeout: 8000 });
	await page.getByText(PROJECT_BLOCKER).waitFor();
	const dialogText = await dialog.innerText();
	for (const raw of ['has_descendants', 'not_on_destination', 'project_id', 'subtasks:']) {
		assert.equal(dialogText.includes(raw), false, `dialog must not show ${raw}`);
	}
	assert.equal(await moveTask.isDisabled(), true);
	await page.getByText('This task cannot move to that board yet.', { exact: true }).waitFor();
	await shot('move-blocked-1280-light.png');

	await clearCheckbox.check();
	await page.getByText(PROJECT_NOTE).waitFor({ timeout: 8000 });
	await page.getByText(SUBTASK_MESSAGE).waitFor();
	const resetPreview = (await previewRequests()).at(-1);
	assert.equal(resetPreview.body.destination_board, 'group_12');
	assert.equal(resetPreview.body.mode, 'reset_incompatible');
	assert.equal(await moveTask.isDisabled(), true, 'subtasks still block in clear mode');

	await clearCheckbox.uncheck();
	await page.getByText(PROJECT_BLOCKER).waitFor({ timeout: 8000 });

	await page.keyboard.press('Escape');
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });
	await assertFocusBackOnMove();

	// Member: other boards are never searched with scope=all.
	await openDialog();
	await destination.click();
	await destination.fill('Gamma');
	await page.getByText('No boards found', { exact: true }).waitFor({ timeout: 8000 });
	assert.equal((await boardRequests('all')).length, 0);

	await destination.fill('');
	await page.getByRole('option', { name: 'My Tasks', exact: true }).waitFor({ timeout: 8000 });
	await page.getByRole('option', { name: 'My Tasks', exact: true }).click();
	await page.getByText('Ready to move', { exact: true }).waitFor({ timeout: 8000 });
	assert.equal(await moveTask.isDisabled(), false);
	assert.equal(
		await page.getByText('This task cannot move to that board yet.').count(),
		0
	);

	// A 409 with a plan re-renders the plan instead of the generic error.
	await moveTask.click();
	await page.getByText(SUBTASK_MESSAGE).waitFor({ timeout: 8000 });
	const conflictText = await dialog.innerText();
	assert.equal(conflictText.includes('board-scoped values'), false);
	assert.equal(await moveTask.isDisabled(), true);

	await page.getByRole('button', { name: 'Cancel', exact: true }).click();
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });
	await assertFocusBackOnMove();

	// Successful move closes the dialog and reports the destination.
	await openDialog();
	await destination.click();
	await page.getByRole('option', { name: 'My Tasks', exact: true }).waitFor({ timeout: 8000 });
	await page.getByRole('option', { name: 'My Tasks', exact: true }).click();
	await page.getByText('Ready to move', { exact: true }).waitFor({ timeout: 8000 });
	await moveTask.click();
	await page.getByText('Task moved to My Tasks.', { exact: true }).waitFor({ timeout: 8000 });
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });

	// A long destination list takes its place in the dialog, so the dialog grows
	// to fit it: nothing is clipped, and Cancel and "Move task" stay reachable.
	await page.goto(`${url}?viewer=member&boards=many`);
	for (const [width, height, mode] of [
		[1280, 1000, 'light'],
		[390, 700, 'light'],
		[390, 340, 'light'], // phone with the keyboard up
		[1280, 1000, 'dark'],
		[390, 700, 'dark'],
	]) {
		await page.setViewportSize({ width, height });
		await page.evaluate((value) => { document.documentElement.dataset.pandataskMode = value; }, mode);
		await openDialog();
		await destination.click();
		const list = page.getByRole('listbox', { name: 'Destination boards' });
		await list.waitFor({ timeout: 8000 });
		await page.getByRole('option').nth(5).waitFor({ timeout: 8000 });
		assert.ok((await page.getByRole('option').count()) > 6, 'the long list has more options than fit');
		const label = `${width}x${height} ${mode}`;
		const geometry = () => page.evaluate(() => {
			const rect = (selector) => document.querySelector(selector)?.getBoundingClientRect();
			const list = document.querySelector('[role="listbox"]');
			const body = document.querySelector('.pandat69-react-modal .pandat69-modal-body');
			const container = document.querySelector('.pandat69-react-modal .pandat69-modal-container');
			return {
				listPosition: getComputedStyle(list).position,
				list: list.getBoundingClientRect().toJSON(),
				body: body.getBoundingClientRect().toJSON(),
				container: container.getBoundingClientRect().toJSON(),
				cancel: [...document.querySelectorAll('.pandat69-react-modal button')]
					.find((button) => button.textContent.trim() === 'Cancel')
					.getBoundingClientRect().toJSON(),
				viewport: { width: window.innerWidth, height: window.innerHeight },
				scrollWidth: document.documentElement.scrollWidth,
			};
		});
		// Measure only once the layout has stopped moving: the viewport resize,
		// the dialog sheet, web fonts and the list's own scroll all settle over a
		// few frames, and a single early read at 390x340 caught them mid-way.
		const settle = () => page.waitForFunction((token) => {
			const read = () => JSON.stringify([
				'[role="listbox"]',
				'.pandat69-react-modal .pandat69-modal-body',
				'.pandat69-react-modal .pandat69-modal-container',
			].map((selector) => {
				const node = document.querySelector(selector);
				return node ? [node.getBoundingClientRect().toJSON(), node.scrollTop] : null;
			}).concat([[window.innerWidth, window.innerHeight, window.scrollY]]));
			// Fresh counter per call: a stale match from an earlier settle must not count.
			if (window.__moveLayoutSettle?.token !== token) window.__moveLayoutSettle = { token, last: null, stable: 0 };
			const state = window.__moveLayoutSettle;
			const now = read();
			state.stable = now === state.last ? state.stable + 1 : 0;
			state.last = now;
			return document.fonts.status === 'loaded' && state.stable >= 3 ? true : false;
		}, Math.random(), { polling: 'raf', timeout: 8000 });
		await settle();
		let box = await geometry();
		assert.equal(box.listPosition, 'static', `${label}: the list is in the dialog's flow`);
		// The list may be below the visible part of the dialog body on a short
		// phone, but scrolling the body must bring all of it into view.
		await list.evaluate((node) => node.scrollIntoView({ block: 'nearest' }));
		await settle();
		box = await geometry();
		assert.ok(box.list.top >= box.body.top - 1 && box.list.bottom <= box.body.bottom + 1, `${label}: the open list is clipped by the dialog body`);
		assert.ok(box.list.bottom <= box.cancel.top + 1 || box.list.top >= box.cancel.bottom - 1, `${label}: the open list covers the footer buttons`);
		assert.ok(box.scrollWidth <= box.viewport.width, `${label}: horizontal overflow`);
		// The footer is reachable: scroll to it, and nothing sits on top of it.
		await moveTask.evaluate((node) => node.scrollIntoView({ block: 'nearest' }));
		await settle();
		for (const target of [moveTask, page.getByRole('button', { name: 'Cancel', exact: true })]) {
			const covered = await target.evaluate((node) => {
				const rect = node.getBoundingClientRect();
				const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
				return !(hit === node || node.contains(hit));
			});
			assert.equal(covered, false, `${label}: a footer button is covered`);
			const inside = await target.evaluate((node) => {
				const rect = node.getBoundingClientRect();
				return rect.top >= 0 && rect.bottom <= window.innerHeight && rect.left >= 0 && rect.right <= window.innerWidth;
			});
			assert.equal(inside, true, `${label}: a footer button is outside the viewport`);
		}
		if (width === 1280 && mode === 'light') await shot('move-long-list-1280-light.png');
		if (width === 390 && mode === 'dark') await shot('move-long-list-390-dark.png');
		await page.keyboard.press('Escape');
		await page.keyboard.press('Escape');
		await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });
	}
	await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'light'; });

	// Administrator: Other boards only after typing, via scope=all.
	await page.goto(`${url}?viewer=admin`);
	await page.setViewportSize({ width: 1280, height: 900 });
	await openDialog();
	await destination.click();
	await page.getByRole('option', { name: 'My Tasks', exact: true }).waitFor({ timeout: 8000 });
	assert.equal(
		await page.getByRole('option', { name: 'Other boards', exact: true }).count(),
		0
	);
	assert.equal((await boardRequests('all')).length, 0, 'no scope=all request before typing');

	await destination.fill('gamma');
	await page.getByRole('option', { name: 'Gamma Group', exact: true }).waitFor({ timeout: 8000 });
	const allRequest = (await boardRequests('all')).at(-1);
	assert.ok(allRequest, 'typing as an administrator searches other boards');
	assert.equal(allRequest.params.search, 'gamma');
	assert.equal(allRequest.params.limit, 20);
	assert.deepEqual(await page.getByRole('option').allTextContents(), [
		'Other boards',
		'Gamma Group',
	]);

	await page.getByRole('option', { name: 'Gamma Group', exact: true }).click();
	await page.getByText(REFUSED_REASON, { exact: true }).waitFor({ timeout: 8000 });
	assert.equal(await moveTask.isDisabled(), true);
	await page.getByText('This task cannot move to that board yet.', { exact: true }).waitFor();
	await shot('move-refused-1280-light.png');

	await page.keyboard.press('Escape');
	await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });
	await assertFocusBackOnMove();

	// Widths and appearances: no horizontal overflow, dialog stays usable.
	for (const width of [360, 768, 1280]) {
		await page.setViewportSize({ width, height: 900 });
		await openDialog();
		assert.equal(
			await page.getByText(REFUSED_REASON).count(),
			0,
			'reopening must not resurrect the previous preview'
		);
		assert.equal(
			await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
			true,
			`no horizontal overflow at ${width}px`
		);
		await shot(`move-${width}-light.png`);
		// First Escape closes the open destination list, second the dialog.
		await page.keyboard.press('Escape');
		await page.keyboard.press('Escape');
		await page.getByRole('heading', { name: 'Move task' }).waitFor({ state: 'detached', timeout: 8000 });
	}
	await page.setViewportSize({ width: 1280, height: 900 });
	await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'dark'; });
	await openDialog();
	await destination.click();
	await page.getByRole('option', { name: 'My Tasks', exact: true }).waitFor({ timeout: 8000 });
	await shot('move-1280-dark.png');

	assert.deepEqual(errors, []);
	console.log('Task move UI passed: destinations, search and limit, admin other boards via scope=all only after typing, member never uses scope=all, refused reason, blocker and note severities, clear mode, disabled reasons, 409 plan, Escape and focus return, 360/768/1280 in light and dark.');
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
