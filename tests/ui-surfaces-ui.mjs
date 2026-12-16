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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-ui-surfaces-ui-'));
const compiler = webpack({
	mode: 'development',
	devtool: false,
	entry: path.join(root, 'tests/fixtures/ui-surfaces.jsx'),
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
const css = sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: ['legacy-js-api'] }).css;
await fs.writeFile(path.join(output, 'fixture.css'), css);
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask ui surfaces acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const openPage = async (width, { dark = false, query = '' } = {}) => {
	const page = await browser.newPage({ viewport: { width, height: 900 } });
	page.on('pageerror', (error) => errors.push(error.message));
	if (dark) await page.emulateMedia({ colorScheme: 'dark' });
	await page.goto(`${base}/${query}`);
	await page.getByRole('heading', { name: 'Menu, popover, toast and confirmation fixture' }).waitFor();
	return page;
};
const activeText = (page) => page.evaluate(() => document.activeElement?.textContent?.trim() ?? '');
const isActive = (locator) => locator.evaluate((element) => element === document.activeElement);

try {
	// Menu: checked item takes initial focus, arrows skip disabled items,
	// Home and End jump, type-ahead finds items, Escape returns focus.
	const page = await openPage(1280);
	const menu = page.getByRole('menu', { name: 'Task actions' });
	await menu.waitFor();
	const checked = page.getByRole('menuitemradio', { name: 'Mark done' });
	assert.equal(await checked.getAttribute('aria-checked'), 'true');
	assert.equal(await activeText(page), 'Mark done', 'Opening focuses the checked item.');
	await page.keyboard.press('ArrowDown');
	assert.match(await activeText(page), /^Log work/, 'ArrowDown skips the disabled item.');
	const outline = await page.evaluate(() => {
		const style = getComputedStyle(document.activeElement);
		return { style: style.outlineStyle, width: style.outlineWidth, color: style.outlineColor };
	});
	assert.equal(outline.width, '2px', 'Focused menu item shows the focus ring.');
	assert.notEqual(outline.style, 'none');
	await page.keyboard.press('Home');
	assert.match(await activeText(page), /^Edit task/);
	await page.keyboard.press('End');
	assert.match(await activeText(page), /^Delete task/);
	await page.keyboard.press('a');
	assert.match(await activeText(page), /^Archive task/, 'Type-ahead moves to the next item starting with the letter.');
	await page.waitForTimeout(600);
	await page.keyboard.press('e');
	assert.match(await activeText(page), /^Edit task/, 'Type-ahead wraps to an earlier item after the buffer resets.');
	await page.keyboard.press('Escape');
	assert.equal(await menu.count(), 0, 'Escape closes the menu.');
	const trigger = page.getByRole('button', { name: 'Task actions', exact: true });
	assert.equal(await isActive(trigger), true, 'Escape returns focus to the trigger.');

	// Reopen, then Enter selects an item, closes, and returns focus.
	await trigger.click();
	await menu.waitFor();
	assert.match(await activeText(page), /^Mark done/, 'Reopening focuses the checked item again.');
	await page.keyboard.press('ArrowUp');
	assert.match(await activeText(page), /^Edit task/);
	await page.keyboard.press('Enter');
	await page.getByText('Selected: Edit task').waitFor();
	assert.equal(await menu.count(), 0, 'Selecting an item closes the menu.');
	assert.equal(await isActive(trigger), true, 'Selecting returns focus to the trigger.');

	// Disabled item uses the disabled tokens, not opacity alone.
	await trigger.click();
	await menu.waitFor();
	const disabledItem = page.getByRole('menuitem', { name: /Export \(unavailable\)/ });
	const disabledStyle = await disabledItem.evaluate((element) => {
		const style = getComputedStyle(element);
		return { color: style.color, opacity: style.opacity, background: style.backgroundColor };
	});
	assert.equal(disabledStyle.color, 'rgb(95, 104, 114)', 'Disabled item text uses the disabled-text token.');
	assert.equal(disabledStyle.opacity, '1', 'Disabled item does not rely on opacity.');
	await page.keyboard.press('Escape');

	// Popover: Escape closes and refocuses the anchor; an outside press closes.
	await page.getByRole('button', { name: 'Show details' }).click();
	const popover = page.getByRole('dialog', { name: 'Details' });
	await popover.waitFor();
	await popover.getByRole('button', { name: 'Inside popover' }).focus();
	await page.keyboard.press('Escape');
	assert.equal(await popover.count(), 0, 'Escape closes the popover.');
	assert.equal(await isActive(page.getByRole('button', { name: 'Show details' })), true, 'Escape returns focus to the popover anchor.');
	await page.getByRole('button', { name: 'Show details' }).click();
	await popover.waitFor();
	await page.getByRole('heading', { name: 'Menu, popover, toast and confirmation fixture' }).click();
	assert.equal(await popover.count(), 0, 'A press outside closes the popover.');

	// Toast: mount toasts are visible, Undo runs and dismisses, brief toasts
	// expire, and hovering pauses expiry.
	const region = page.locator('.pandat69-ui-toast-region');
	await region.waitFor();
	assert.match(await region.textContent(), /Task moved to Done\./);
	assert.match(await region.textContent(), /Task archived\./);
	// At 360 the short archived toast still fits on one line beside Undo:
	// its definite-width region gives it room instead of crushing between
	// the half-viewport shrink-to-fit bounds (I-22 review fix).
	const narrow = await openPage(360);
	await narrow.locator('.pandat69-ui-toast-region').waitFor();
	const archivedMessage = narrow.locator('.pandat69-ui-toast').filter({ hasText: 'Task archived.' }).locator('.pandat69-ui-toast-message');
	await archivedMessage.waitFor();
	const oneLine = await archivedMessage.evaluate((element) => ({
		height: element.getBoundingClientRect().height,
		lineHeight: parseFloat(getComputedStyle(element).lineHeight),
	}));
	assert.ok(Math.abs(oneLine.height - oneLine.lineHeight) < 1, `"Task archived." stays on one line at 360px (height ${oneLine.height}px, line-height ${oneLine.lineHeight}px).`);
	await narrow.close();
	// The region is viewport-wide but transparent to clicks: a point 40px
	// left of the archived toast's left edge, at its vertical centre,
	// hits the page underneath, not the region or anything in it. The
	// Undo click right after proves the toast itself still takes clicks.
	const archivedToast = region.locator('.pandat69-ui-toast').filter({ hasText: 'Task archived.' });
	const archivedBox = await archivedToast.boundingBox();
	const besideToast = await page.evaluate(({ x, y }) => {
		const regionElement = document.querySelector('.pandat69-ui-toast-region');
		const hit = document.elementFromPoint(x, y);
		return { tag: hit?.tagName || null, inRegion: Boolean(hit && (hit === regionElement || regionElement.contains(hit))) };
	}, { x: archivedBox.x - 40, y: archivedBox.y + archivedBox.height / 2 });
	assert.equal(besideToast.inRegion, false, `A point beside the toast at 1280px misses the region (hit ${besideToast.tag}).`);
	await archivedToast.getByRole('button', { name: 'Undo' }).click();
	await page.getByText('Undo used').waitFor();
	assert.equal(await region.locator('.pandat69-ui-toast').filter({ hasText: 'Task archived.' }).count(), 0, 'Undo dismisses its toast.');

	await page.getByRole('button', { name: 'Show brief toast' }).click();
	const brief = page.locator('.pandat69-ui-toast').filter({ hasText: 'Brief toast' });
	await brief.waitFor();
	const briefBox = await brief.first().boundingBox();
	await page.mouse.move(briefBox.x + briefBox.width / 2, briefBox.y + briefBox.height / 2);
	await page.waitForTimeout(1500);
	assert.equal(await brief.count(), 1, 'Hovering pauses toast expiry.');
	await page.mouse.move(10, 10);
	await brief.waitFor({ state: 'detached', timeout: 4000 });
	assert.equal(await brief.count(), 0, 'The toast expires after the hover ends.');

	// ConfirmDialog: primary button takes initial focus, Cancel and Escape
	// cancel, the verb resolves, and danger gets the danger treatment.
	const neutralOpener = page.getByRole('button', { name: 'Open neutral confirmation' });
	await neutralOpener.click();
	const neutral = page.getByRole('dialog', { name: 'Delete this draft?' });
	await neutral.waitFor();
	// Initial focus lands after the dialog paints; wait for it so a loaded
	// machine does not make this a race.
	await page.waitForFunction(() => document.activeElement?.textContent?.trim() === 'Delete', null, { timeout: 5000 }).catch(() => {});
	assert.equal(await activeText(page), 'Delete', 'Confirmation focuses the primary button.');
	await neutral.getByRole('button', { name: 'Cancel', exact: true }).click();
	await page.getByText('Neutral confirmation cancelled').waitFor();
	assert.equal(await isActive(neutralOpener), true, 'Closing returns focus to the opener.');

	await neutralOpener.click();
	await neutral.waitFor();
	await page.keyboard.press('Escape');
	await page.getByText('Neutral confirmation cancelled').waitFor();
	assert.equal(await neutral.count(), 0, 'Escape cancels the confirmation.');

	await page.getByRole('button', { name: 'Open danger confirmation' }).click();
	const danger = page.getByRole('dialog', { name: 'Discard the uploaded file?' });
	await danger.waitFor();
	const discard = danger.getByRole('button', { name: 'Discard', exact: true });
	assert.match(await discard.getAttribute('class'), /pandat69-button-danger/, 'Danger tone uses the danger button.');
	await discard.click();
	await page.getByText('Danger confirmation accepted').waitFor();

	// A menu opened inside a dialog renders inside that dialog and Escape
	// closes only the menu.
	await page.getByRole('button', { name: 'Open dialog with menu' }).click();
	const hostDialog = page.getByRole('dialog', { name: 'Dialog menu demo' });
	await hostDialog.waitFor();
	await hostDialog.getByRole('button', { name: 'Dialog actions' }).click();
	const dialogMenu = page.getByRole('menu', { name: 'Dialog actions' });
	await dialogMenu.waitFor();
	assert.equal(await dialogMenu.evaluate((element) => element.closest('dialog') !== null), true, 'Menu renders inside the owning dialog.');
	const rename = dialogMenu.getByRole('menuitem', { name: 'Rename thing' });
	const clickable = await rename.evaluate((element) => {
		const box = element.getBoundingClientRect();
		const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
		return hit === element || element.contains(hit);
	});
	assert.equal(clickable, true, 'Menu item inside a dialog is clickable and not clipped.');
	await page.keyboard.press('Escape');
	assert.equal(await dialogMenu.count(), 0, 'Escape closes the dialog menu.');
	assert.equal(await hostDialog.count(), 1, 'The dialog stays open after its menu closes.');
	await page.keyboard.press('Escape');
	assert.equal(await hostDialog.count(), 0, 'A second Escape closes the dialog.');
	await page.close();

	// Narrow: 44 px targets and no horizontal overflow with the long label open.
	const phone = await openPage(360);
	const phoneMenu = phone.getByRole('menu', { name: 'Task actions' });
	await phoneMenu.waitFor();
	const itemHeight = await phone.getByRole('menuitemradio', { name: 'Mark done' }).evaluate((element) => element.getBoundingClientRect().height);
	assert.ok(itemHeight >= 44, `Menu items are 44 px in a narrow viewport (${itemHeight}px).`);
	const overflow = await phone.evaluate(() => ({
		inner: window.innerWidth,
		root: document.documentElement.scrollWidth,
		body: document.body.scrollWidth,
	}));
	assert.ok(overflow.root <= overflow.inner && overflow.body <= overflow.inner, `No horizontal overflow at 360 px (${JSON.stringify(overflow)}).`);
	await phone.close();

	// Dark appearance: the panel surface and disabled text follow the theme.
	const dark = await openPage(1280, { dark: true });
	const darkMenu = dark.getByRole('menu', { name: 'Task actions' });
	await darkMenu.waitFor();
	const darkPanelBackground = await darkMenu.evaluate((element) => getComputedStyle(element).backgroundColor);
	assert.equal(darkPanelBackground, 'rgb(34, 48, 65)', 'Menu surface uses the elevated token in dark mode.');
	const darkDisabledColor = await dark.getByRole('menuitem', { name: /Export \(unavailable\)/ }).evaluate((element) => getComputedStyle(element).color);
	assert.equal(darkDisabledColor, 'rgb(165, 177, 191)', 'Disabled item text uses the dark disabled-text token.');
	await dark.close();

	assert.deepEqual(errors, []);
	console.log('UI surfaces UI: menu keyboard and focus behaviour, popover dismissal, toast queue and hover pause, confirmations, dialog-layer menus, narrow targets, and both appearances passed.');
} finally {
	await browser.close();
	server.close();
	await fs.rm(output, { recursive: true, force: true });
}
