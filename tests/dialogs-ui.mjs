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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-dialogs-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/dialogs.jsx'),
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
const css = [
	sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: ['legacy-js-api'] }).css,
	sass.compile(path.join(root, 'assets/scss/components/_task-details.scss'), { silenceDeprecations: ['legacy-js-api'] }).css,
].join('\n');
await fs.writeFile(path.join(output, 'fixture.css'), css);
// The host theme rules in the page style stand in for a theme whose bare
// h1-h3 rules would otherwise leak into a portalled dialog.
const themeStyle = '<style>body{margin:0;padding:12px;font-family:system-ui}h1{font-size:60px;line-height:3}h2{font-size:48px}h3{font-size:36px}</style>';
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask dialogs acceptance</title><link rel="stylesheet" href="fixture.css">${themeStyle}<div id="root"></div><script src="fixture.js"></script></html>`);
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
const errors = [];
const openPage = async (width, height, { dark = false } = {}) => {
	const page = await browser.newPage({ viewport: { width, height } });
	page.on('pageerror', (error) => errors.push(error.message));
	if (dark) await page.emulateMedia({ colorScheme: 'dark' });
	await page.goto(base + '/');
	await page.getByRole('heading', { name: 'Dialogs fixture' }).waitFor();
	return page;
};
const box = (locator) => locator.evaluate((element) => {
	const rect = element.getBoundingClientRect();
	return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right, width: rect.width, height: rect.height };
});
const dialogByTitle = (page, title) => page.getByRole('dialog', { name: title });
const containerOf = (dialog) => dialog.locator('.pandat69-modal-container');
const activeLabel = (page) => page.evaluate(() => document.activeElement?.getAttribute('aria-label') || document.activeElement?.id || document.activeElement?.textContent?.trim() || '');
const fontOf = (locator) => locator.evaluate((element) => getComputedStyle(element).fontFamily.replace(/\s+/g, ' ').trim());
const shot = async (page, name) => {
	await page.screenshot({ animations: 'disabled', path: path.join(output, name) });
	if (process.env.PANDATASK_DIALOG_SHOTS) {
		await fs.mkdir(process.env.PANDATASK_DIALOG_SHOTS, { recursive: true });
		await fs.copyFile(path.join(output, name), path.join(process.env.PANDATASK_DIALOG_SHOTS, name));
	}
};
const assertScrim = async (page, label) => {
	const result = await page.evaluate(() => {
		const dialog = [...document.querySelectorAll('dialog.pandat69-react-modal')].find((node) => node.open);
		const probe = document.createElement('span');
		probe.style.backgroundColor = 'var(--pandatask-scrim)';
		dialog.appendChild(probe);
		const value = {
			backdrop: getComputedStyle(dialog, '::backdrop').backgroundColor,
			token: getComputedStyle(probe).backgroundColor,
			layerDialog: getComputedStyle(dialog).getPropertyValue('--pandatask-layer-dialog').trim(),
			dialogZ: getComputedStyle(dialog).zIndex,
		};
		probe.remove();
		return value;
	});
	assert.equal(result.backdrop, result.token, `${label}: the backdrop uses the scrim token (backdrop ${result.backdrop}, token ${result.token}).`);
	return result;
};

try {
	// Three sizes at a wide viewport.
	const page = await openPage(1280, 900);
	for (const [button, title, expected] of [
		['Open small dialog', 'Small dialog', 480],
		['Open medium dialog', 'Medium dialog', 720],
		['Open large dialog', 'Large dialog', 960],
	]) {
		await page.getByRole('button', { name: button }).click();
		const dialog = dialogByTitle(page, title);
		await dialog.waitFor();
		const size = await box(containerOf(dialog));
		assert.ok(Math.abs(size.width - expected) <= 3, `${title} is ${expected} px wide (got ${size.width}px).`);
		await page.keyboard.press('Escape');
		await dialog.waitFor({ state: 'detached' });
	}
	await page.screenshot({ animations: 'disabled', path: path.join(output, 'dialogs-sizes-1280-light.png') });

	// Focus goes to the first field, and initialFocusSelector still wins.
	await page.getByRole('button', { name: 'Open first field dialog' }).click();
	const firstDialog = dialogByTitle(page, 'First field dialog');
	await firstDialog.waitFor();
	await page.waitForFunction(() => document.activeElement?.id === 'dialogs-first-field', null, { timeout: 5000 });
	assert.equal(await activeLabel(page), 'dialogs-first-field', 'Opening focuses the first field, not Close.');
	await page.keyboard.press('Escape');
	await firstDialog.waitFor({ state: 'detached' });

	// Focus moved inside the dialog before its first frame (a fast keyboard
	// user on a slow device) stays where it was put: the first-field focus
	// does not take it back. React renders the click's update in a microtask,
	// so wait on microtasks, never a frame, for the dialog to open.
	const keptFocus = await page.evaluate(async () => {
		[...document.querySelectorAll('button')].find((button) => button.textContent.trim() === 'Open first field dialog').click();
		for (let i = 0; i < 100 && !document.querySelector('dialog[open] #dialogs-second-field'); i += 1) await Promise.resolve();
		const second = document.querySelector('dialog[open] #dialogs-second-field');
		if (!second) return 'the dialog did not open within microtasks';
		second.focus();
		await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
		return document.activeElement?.id;
	});
	assert.equal(keptFocus, 'dialogs-second-field', 'Focus moved inside the dialog before its first frame stays there.');
	await page.keyboard.press('Escape');
	await firstDialog.waitFor({ state: 'detached' });

	// Selecting text by dragging from a field and releasing over the backdrop
	// fires click on the dialog itself. That must not close it and lose the
	// text; a press and release on the backdrop still closes it.
	const nextFrames = () => page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
	await page.getByRole('button', { name: 'Open first field dialog' }).click();
	await firstDialog.waitFor();
	const firstField = page.locator('#dialogs-first-field');
	await firstField.fill('Typed before the drag');
	const fieldBox = await box(firstField);
	assert.equal(await page.evaluate(() => document.elementFromPoint(8, 8)?.tagName), 'DIALOG', 'The point used for the backdrop is the dialog frame.');
	await page.mouse.move(fieldBox.left + 12, fieldBox.top + fieldBox.height / 2);
	await page.mouse.down();
	await page.mouse.move(8, 8, { steps: 6 });
	await page.mouse.up();
	await nextFrames();
	assert.equal(await firstDialog.count(), 1, 'A drag that ends on the backdrop does not close the dialog.');
	assert.equal(await firstField.inputValue(), 'Typed before the drag', 'The typed text survives the drag.');
	await page.mouse.click(8, 8);
	await firstDialog.waitFor({ state: 'detached' });

	await page.getByRole('button', { name: 'Open preferred field dialog' }).click();
	const preferredDialog = dialogByTitle(page, 'Preferred field dialog');
	await preferredDialog.waitFor();
	await page.waitForFunction(() => document.activeElement?.id === 'dialogs-preferred-field', null, { timeout: 5000 });
	assert.equal(await activeLabel(page), 'dialogs-preferred-field', 'initialFocusSelector wins over the first field.');
	await page.keyboard.press('Escape');
	await preferredDialog.waitFor({ state: 'detached' });

	// Content that arrives after the first frame (a lazy chunk): focus waits on the
	// dialog frame without drawing a ring, then goes to the preferred control (Cancel),
	// not to the first control (the destructive one).
	await page.getByRole('button', { name: 'Open late content dialog' }).click();
	const lateDialog = dialogByTitle(page, 'Late content dialog');
	await lateDialog.waitFor();
	await page.waitForFunction(() => document.activeElement?.tagName === 'DIALOG', null, { timeout: 2000 });
	assert.equal(await page.evaluate(() => getComputedStyle(document.activeElement).outlineStyle), 'none', 'The dialog frame draws no focus ring while it waits for late content.');
	await page.waitForFunction(() => document.activeElement?.id === 'dialogs-late-cancel', null, { timeout: 5000 });
	assert.equal(await activeLabel(page), 'dialogs-late-cancel', 'Late content: initialFocusSelector wins over the first control (Delete).');
	await page.keyboard.press('Escape');
	await lateDialog.waitFor({ state: 'detached' });

	// Fixed height: switching tabs does not resize the dialog.
	await page.getByRole('button', { name: 'Open tabbed dialog' }).click();
	const tabbed = dialogByTitle(page, 'Tabbed dialog');
	await tabbed.waitFor();
	const shortHeight = (await box(containerOf(tabbed))).height;
	await tabbed.getByRole('button', { name: 'Long tab' }).click();
	await tabbed.getByText('Long panel line 30').waitFor();
	const longHeight = (await box(containerOf(tabbed))).height;
	assert.ok(Math.abs(longHeight - shortHeight) <= 1, `Switching tabs keeps the dialog height (short ${shortHeight}px, long ${longHeight}px).`);
	await page.keyboard.press('Escape');
	await tabbed.waitFor({ state: 'detached' });

	// Nested Escape order: inner first, then a handled Escape stays inside,
	// then the confirmation over the outer dialog, then the outer dialog.
	const outerOpener = page.getByRole('button', { name: 'Open outer dialog' });
	await outerOpener.click();
	const outer = dialogByTitle(page, 'Outer dialog');
	await outer.waitFor();
	const innerOpener = outer.getByRole('button', { name: 'Open inner dialog' });
	await innerOpener.click();
	const inner = dialogByTitle(page, 'Inner dialog');
	await inner.waitFor();
	await page.waitForFunction(() => document.activeElement?.id === 'dialogs-inner-field', null, { timeout: 5000 });
	await page.keyboard.press('Escape');
	await inner.waitFor({ state: 'detached' });
	assert.equal(await outer.count(), 1, 'The outer dialog stays open when the inner dialog closes.');
	assert.equal(await innerOpener.evaluate((element) => element === document.activeElement), true, 'Focus returns to the inner opener.');

	const handledField = outer.getByLabel('Handled escape field');
	await handledField.focus();
	await page.keyboard.press('Escape');
	await outer.getByText('Escape handled inside').waitFor();
	assert.equal(await outer.count(), 1, 'An Escape a child handled does not close the dialog.');

	const askButton = outer.getByRole('button', { name: 'Ask for confirmation' });
	await askButton.click();
	const confirm = dialogByTitle(page, 'Delete this draft?');
	await confirm.waitFor();
	await page.keyboard.press('Escape');
	await outer.getByText('Confirmation cancelled').waitFor();
	assert.equal(await confirm.count(), 0, 'Escape closes the confirmation over the form.');
	assert.equal(await outer.count(), 1, 'The form dialog stays open after its confirmation closes.');
	await page.keyboard.press('Escape');
	await outer.waitFor({ state: 'detached' });
	assert.equal(await outerOpener.evaluate((element) => element === document.activeElement), true, 'Focus returns to the outer opener.');

	// A row that unmounts with its own dialog: its opener goes in the same
	// commit, so focus falls back to the board, and never rests on <body>
	// on the way (sampled every frame and after every focusout).
	await page.getByRole('button', { name: 'Remove Alpha' }).click();
	const removeDialog = dialogByTitle(page, 'Remove Alpha?');
	await removeDialog.waitFor();
	await page.evaluate(() => {
		window.rowFocusLost = [];
		const sample = (why) => {
			const active = document.activeElement;
			if (!active || active === document.body || active === document.documentElement) window.rowFocusLost.push(why);
		};
		document.addEventListener('focusout', () => window.setTimeout(() => sample('after focusout'), 0), true);
		const frame = () => { sample('frame'); if (window.rowFocusWatch) window.requestAnimationFrame(frame); };
		window.rowFocusWatch = true;
		window.requestAnimationFrame(frame);
	});
	await removeDialog.getByRole('button', { name: 'Remove row' }).click();
	await page.getByRole('button', { name: 'Remove Alpha' }).waitFor({ state: 'detached' });
	await page.waitForFunction(() => document.activeElement?.matches?.('[data-testid="board"]'), null, { timeout: 10000 });
	const rowFocusLost = await page.evaluate(() => { window.rowFocusWatch = false; return window.rowFocusLost; });
	assert.deepEqual(rowFocusLost, [], 'When the opener leaves with its dialog, focus goes to the board without resting on <body>.');

	// The media frame stand-in (z-index 160000, as wp.media uses) renders
	// above the dialog that owns it: the opener suspends the dialog while
	// the frame is open, then resumes it with focus restored.
	await page.getByRole('button', { name: 'Open attachment dialog' }).click();
	const attachment = dialogByTitle(page, 'Attachment dialog');
	await attachment.waitFor();
	await attachment.getByRole('button', { name: 'Open media library' }).click();
	const standIn = page.getByTestId('media-standin');
	await standIn.waitFor();
	const standInInfo = await standIn.evaluate((element) => {
		const rect = element.getBoundingClientRect();
		const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
		return {
			zIndex: getComputedStyle(element).zIndex,
			hitLabel: hit?.getAttribute('aria-label') || hit?.textContent?.trim() || '',
			dialogOpen: [...document.querySelectorAll('dialog.pandat69-react-modal')].some((node) => node.open),
			layerDialog: getComputedStyle(document.documentElement).getPropertyValue('--pandatask-layer-dialog').trim(),
		};
	});
	assert.equal(standInInfo.zIndex, '160000', 'The stand-in carries the wp.media frame z-index.');
	assert.equal(standInInfo.dialogOpen, false, 'The owning dialog is suspended while the media frame is open.');
	assert.ok(160000 > Number(standInInfo.layerDialog), 'The media layer sits above the dialog layer token.');
	assert.match(standInInfo.hitLabel, /Media library stand-in|Use stand-in file/, `The stand-in receives the point over it (hit ${standInInfo.hitLabel}).`);
	await standIn.getByRole('button', { name: 'Use stand-in file' }).click();
	await standIn.waitFor({ state: 'detached' });
	await attachment.waitFor();
	assert.equal(await attachment.getByRole('button', { name: 'Open media library' }).evaluate((element) => element === document.activeElement), true, 'Closing the frame returns focus to its opener.');
	await page.keyboard.press('Escape');
	await attachment.waitFor({ state: 'detached' });

	// A dialog closed while the media frame has it suspended reopens unsuspended:
	// Escape closes it.
	await page.getByRole('button', { name: 'Open attachment dialog' }).click();
	await attachment.waitFor();
	await attachment.getByRole('button', { name: 'Open media library' }).click();
	await standIn.waitFor();
	await standIn.getByRole('button', { name: 'Close the attachment dialog' }).click();
	await standIn.waitFor({ state: 'detached' });
	await page.getByRole('button', { name: 'Open attachment dialog' }).click();
	await attachment.waitFor();
	await page.keyboard.press('Escape');
	await attachment.waitFor({ state: 'detached', timeout: 3000 });

	// Board font, heading reset and scrim inside a portalled dialog.
	const boardFont = await fontOf(page.getByTestId('board'));
	await page.getByRole('button', { name: 'Open font dialog' }).click();
	const fontDialog = dialogByTitle(page, 'Font dialog');
	await fontDialog.waitFor();
	assert.equal(await fontOf(page.getByTestId('dialog-font-text')), boardFont, 'Dialog body text uses the board font.');
	assert.equal(await fontOf(page.getByTestId('task-detail-font')), boardFont, 'Task detail text uses the board font inside the portalled dialog.');
	assert.equal(await fontDialog.getByRole('heading', { name: 'Font dialog' }).evaluate((element) => getComputedStyle(element).fontSize), '18px', 'The dialog title is one h1-level style at the 18 px step.');
	assert.equal(await page.getByTestId('dialog-heading-two').evaluate((element) => getComputedStyle(element).fontSize), '20px', 'A bare h2 inside a dialog uses the dialog scale, not the theme.');
	assert.equal(await page.getByTestId('dialog-heading-three').evaluate((element) => getComputedStyle(element).fontSize), '16px', 'A bare h3 inside a dialog uses the dialog scale, not the theme.');
	const scrim = await assertScrim(page, 'light 1280');
	assert.equal(scrim.dialogZ, scrim.layerDialog, 'The dialog element rests in the dialog layer token.');
	await shot(page, 'dialogs-font-1280-light.png');
	await page.keyboard.press('Escape');
	await fontDialog.waitFor({ state: 'detached' });

	// The popover inherits the board font too.
	await page.getByRole('button', { name: 'Show font popover' }).click();
	const popover = page.getByRole('dialog', { name: 'Font popover' });
	await popover.waitFor();
	assert.equal(await fontOf(page.getByTestId('popover-font-text')), boardFont, 'Popover text uses the board font.');
	await page.keyboard.press('Escape');
	await popover.waitFor({ state: 'detached' });
	await page.close();

	// Sheet below 600 px of the board container, and no sideways overflow.
	const narrow = await openPage(360, 800);
	await narrow.getByRole('button', { name: 'Open font dialog' }).click();
	const sheetDialog = dialogByTitle(narrow, 'Font dialog');
	await sheetDialog.waitFor();
	const sheet = await box(containerOf(sheetDialog));
	assert.ok(sheet.width >= 358 && sheet.left <= 2, `A dialog below 600 px is a full-width sheet (got ${sheet.width}px at left ${sheet.left}px).`);
	assert.ok(sheet.height >= 798 && sheet.top <= 2, `A dialog below 600 px is a full-height sheet (got ${sheet.height}px at top ${sheet.top}px).`);
	assert.equal(await narrow.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true, 'No horizontal overflow at 360 px.');
	await shot(narrow, 'dialogs-sheet-360-light.png');
	await narrow.keyboard.press('Escape');
	await sheetDialog.waitFor({ state: 'detached' });
	await narrow.close();

	// Not a sheet at 768 px.
	const medium = await openPage(768, 900);
	await medium.getByRole('button', { name: 'Open medium dialog' }).click();
	const mediumDialog = dialogByTitle(medium, 'Medium dialog');
	await mediumDialog.waitFor();
	const mediumBox = await box(containerOf(mediumDialog));
	assert.ok(mediumBox.width < 760 && mediumBox.height < 800, `A dialog at 768 px is centred, not a sheet (got ${mediumBox.width}x${mediumBox.height}).`);
	await medium.keyboard.press('Escape');
	await mediumDialog.waitFor({ state: 'detached' });
	await medium.close();

	// Sticky footer reachable with a long body at 390x340, light and dark.
	for (const dark of [false, true]) {
		const phone = await openPage(390, 340, { dark });
		await phone.getByRole('button', { name: 'Open long form dialog' }).click();
		const longDialog = dialogByTitle(phone, 'Long form dialog');
		await longDialog.waitFor();
		const footerProbe = await longDialog.locator('.pandat69-form-actions').evaluate((element) => {
			const style = getComputedStyle(element);
			return { position: style.position, bodyScrollTop: element.closest('.pandat69-modal-body')?.scrollTop ?? -1 };
		});
		assert.equal(footerProbe.position, 'sticky', 'Form actions stick inside the dialog body.');
		for (const name of ['Cancel', 'Save changes']) {
			const button = longDialog.getByRole('button', { name, exact: true });
			const target = await box(button);
			assert.ok(target.top >= 0 && target.bottom <= 340 && target.left >= 0 && target.right <= 390, `${name} is reachable in the 390x340 viewport without scrolling (got ${JSON.stringify(target)}).`);
			const covered = await button.evaluate((element) => {
				const rect = element.getBoundingClientRect();
				const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
				return !(hit === element || element.contains(hit));
			});
			assert.equal(covered, false, `${name} is not covered at 390x340.`);
		}
		if (!dark) await shot(phone, 'dialogs-long-390x340-light.png');
		else await shot(phone, 'dialogs-long-390x340-dark.png');
		await phone.keyboard.press('Escape');
		await longDialog.waitFor({ state: 'detached' });
		await phone.close();
	}

	// Dark appearance at a wide viewport: scrim token and board font hold.
	const dark = await openPage(1280, 900, { dark: true });
	const darkBoardFont = await fontOf(dark.getByTestId('board'));
	await dark.getByRole('button', { name: 'Open font dialog' }).click();
	const darkDialog = dialogByTitle(dark, 'Font dialog');
	await darkDialog.waitFor();
	assert.equal(await fontOf(dark.getByTestId('dialog-font-text')), darkBoardFont, 'Dialog body text uses the board font in dark mode.');
	await assertScrim(dark, 'dark 1280');
	await shot(dark, 'dialogs-font-1280-dark.png');
	await dark.keyboard.press('Escape');
	await darkDialog.waitFor({ state: 'detached' });
	await dark.close();

	assert.deepEqual(errors, []);
	console.log('Dialogs UI: three sizes (480/720/960), fixed-height tabs, sheet below 600 px, first-field and preferred focus, nested and child-handled Escape order with focus return, sticky footer at 390x340, media stand-in at z-index 160000 above the suspended dialog in its layer token, board font in dialog/task detail/popover, heading reset to 18/20/16 px, and the scrim token in light and dark passed.');
} finally {
	await browser.close();
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
