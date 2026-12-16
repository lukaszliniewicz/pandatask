import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const webpack = require( 'webpack' );
const sass = require( 'sass' );
const { chromium } = require( 'playwright' );
const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-workflow-ui-' ) );
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/task-details.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: { rules: [ {
		test: /\.[jt]sx?$/,
		exclude: /node_modules/,
		use: { loader: require.resolve( 'babel-loader' ), options: {
			babelrc: false,
			configFile: false,
			presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ],
		} },
	}, { test: /\.scss$/, type: 'asset/source' }, {test: /mermaid\.min\.js$/, type: 'asset/resource'} ] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
	compiler.close( () => {} );
	if ( error || stats.hasErrors() ) {
		reject( error || new Error( stats.toString( { all: false, errors: true } ) ) );
	} else {
		resolve();
	}
} ) );
const css = sass.compile(path.join(root, 'assets/scss/components/_rich-content.scss')).css + sass.compile(path.join(root, 'assets/scss/components/_task-details.scss')).css + sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile( path.join( output, 'index.html' ), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask task details acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;background:#f4f5f7;padding:24px;font-family:system-ui}.pandat69-container{max-width:1000px;margin:auto;padding:24px;display:block}.fixture-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:24px}h1{font-size:24px}.pandat69-kanban-card{margin:0}@media(max-width:640px){body{padding:8px}.pandat69-container{padding:14px}.fixture-layout{grid-template-columns:minmax(0,1fr)}}</style><div id="root"></div><script src="fixture.js"></script></html>` );
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename = pathname === '/' ? 'index.html' : path.basename( pathname );
	try {
		const content = await fs.readFile( path.join( output, filename ) );
		response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
		response.end( content );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const url = `http://127.0.0.1:${ server.address().port }`;
if (process.env.PANDATASK_UI_PREVIEW) {
    console.log(`Preview: ${url}\nAssets: ${output}`);
    await new Promise(() => {});
}

const browser = await chromium.launch({headless: true});
const page = await browser.newPage({viewport: {width: 1280, height: 900}});
const errors = [];
page.on('pageerror', error => errors.push(error.message));
const snap = name => page.screenshot({path: path.join(output, name + '.png'), fullPage: true});
try {
    await page.goto(url + '/?mode=workflow');
    await page.locator('.pandat69-kanban-card').first().waitFor();
    assert.equal(await page.locator('.pandat69-kanban-column').count(), 5);
    await page.getByRole('button', {name: 'Columns', exact: true}).click();
    const picker = page.getByRole('dialog', {name: 'Kanban columns'});
    await picker.getByLabel('Deferred', {exact: true}).uncheck();
    assert.equal(await page.locator('.pandat69-kanban-column').count(), 4);
    await page.keyboard.press('Escape');
    assert.match(await page.locator('.pandat69-kanban-notice').textContent(), /1 task in hidden/);
    await page.reload();
    await page.locator('.pandat69-kanban-card').first().waitFor();
    assert.equal(await page.locator('.pandat69-kanban-column').count(), 4, 'Column choice survives reload');
    await page.getByRole('button', {name: 'Show all columns', exact: true}).click();
    await page.getByRole('button', {name: 'Kanban focus mode', exact: true}).click();
    const expanded = page.locator('[data-pandatask-kanban-viewport="active"]');
    await expanded.waitFor();
    assert.deepEqual(await expanded.evaluate(element => {const box = element.getBoundingClientRect(); return [box.x, box.y, box.width, box.height];}), [0, 0, 1280, 900]);
    assert.equal(await page.locator('.pandat69-kanban-board').evaluate(element => element.scrollWidth <= element.clientWidth), true, 'Five default columns fit a desktop viewport');
    await snap('desktop-kanban-full');
    await page.keyboard.press('Escape');
    assert.equal(await expanded.count(), 0);
    assert.equal(await page.getByRole('button', {name: 'Kanban focus mode', exact: true}).evaluate(element => element === document.activeElement), true);

    await page.locator('.fixture-clipped-list button.pandat69-kebab-btn').click();
    const actions = page.getByRole('menu', {name: 'Task actions'});
    await actions.waitFor();
    const unclipped = await actions.evaluate(element => {
        const menu = element.getBoundingClientRect();
        const container = document.querySelector('.fixture-clipped-list').getBoundingClientRect();
        const button = element.querySelector('button:last-child');
        const box = button.getBoundingClientRect();
        return {outside: menu.bottom > container.bottom || menu.top < container.top, visible: button.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2))};
    });
    assert.equal(unclipped.outside, true);
    assert.equal(unclipped.visible, true, 'Menu remains clickable outside the clipped list');
    await snap('desktop-unclipped-actions');
    await page.keyboard.press('Escape');

    await page.getByRole('button', {name: 'Open task details', exact: true}).click();
    const modal = page.getByRole('dialog', {name: 'Task details', exact: true});
    await modal.getByRole('button', {name: 'Status: In progress. Change status'}).click();
    await page.getByRole('menuitemradio', {name: 'Blocked', exact: true}).click();
    await modal.getByRole('button', {name: 'Status: Blocked. Change status'}).waitFor();
    await modal.getByRole('button', {name: 'Edit priority', exact: true}).click();
    let edit = page.getByRole('dialog', {name: 'Edit priority', exact: true});
    await edit.getByLabel('Priority', {exact: true}).selectOption('Urgent');
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Edit priority"]')?.textContent.includes('Urgent'));
    await modal.getByRole('button', {name: 'Edit deadline', exact: true}).click();
    edit = page.getByRole('dialog', {name: 'Edit deadline', exact: true});
    await edit.getByLabel('Deadline', {exact: true}).fill('2026-09-30');
    await edit.getByRole('button', {name: 'Cancel', exact: true}).click();
    assert.match(await modal.getByRole('button', {name: 'Edit deadline', exact: true}).textContent(), /2026-09-25/);
    await modal.getByRole('button', {name: 'Edit deadline', exact: true}).click();
    edit = page.getByRole('dialog', {name: 'Edit deadline', exact: true});
    await edit.getByLabel('Deadline', {exact: true}).fill('2026-09-01');
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    assert.match(await edit.getByRole('alert').textContent(), /earlier/);
    await edit.getByLabel('Deadline', {exact: true}).fill('2026-09-30');
    await page.evaluate(() => window.detailFixture.failNext());
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    await edit.getByRole('alert').filter({hasText: 'could not be saved'}).waitFor();
    assert.equal(await edit.getByLabel('Deadline', {exact: true}).inputValue(), '2026-09-30', 'Failed save retains draft');
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Edit deadline"]')?.textContent.includes('2026-09-30'));
    await modal.getByRole('button', {name: 'Edit category', exact: true}).click();
    edit = page.getByRole('dialog', {name: 'Edit category', exact: true});
    await edit.getByLabel('Category', {exact: true}).selectOption('');
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Edit category"]')?.textContent.includes('No category'));
    await modal.getByRole('button', {name: 'Edit assigned to', exact: true}).click();
    edit = page.getByRole('dialog', {name: 'Edit assigned to', exact: true});
    await edit.getByRole('combobox', {name: 'Search assigned to'}).fill('Morgan');
    await edit.getByRole('option', {name: 'Morgan', exact: true}).click();
    await edit.getByRole('button', {name: 'Save', exact: true}).click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Edit assigned to"]')?.textContent.includes('Morgan'));
    await snap('desktop-inline-metadata');
    await modal.getByRole('button', {name: 'Status: Blocked. Change status'}).click();
    await page.getByRole('menuitemradio', {name: 'Done', exact: true}).click();
    await page.getByRole('dialog').filter({hasText: 'Complete'}).last().waitFor();
    assert.equal(await modal.getByRole('button', {name: 'Status: Blocked. Change status'}).count(), 1, 'Completion is not bypassed');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('dialog[open]'));
    await page.waitForFunction(() => !document.querySelector('[role="dialog"]'));

    await page.getByRole('button', {name: 'Board settings', exact: true}).click();
    const settings = page.getByRole('dialog', {name: 'Board settings', exact: true});
    await settings.getByRole('button', {name: 'Add suggested categories', exact: true}).click();
    await settings.getByRole('status').filter({hasText: 'Added 5'}).waitFor();
    await settings.getByRole('button', {name: 'Rename Research', exact: true}).click();
    await settings.getByRole('textbox', {name: 'Category name', exact: true}).fill('Studies');
    await settings.getByRole('button', {name: 'Save', exact: true}).click();
    await settings.getByRole('button', {name: 'Rename Studies', exact: true}).waitFor();
    assert.equal(await settings.getByRole('tab', {name: 'Work types', exact: true}).count(), 0, 'Work types are personal and no longer a board settings tab.');
    await settings.getByRole('tab', {name: 'Statuses', exact: true}).click();
    await settings.getByLabel('New status', {exact: true}).fill('In review');
    await settings.getByRole('button', {name: 'Add status', exact: true}).click();
    await settings.getByRole('button', {name: 'Rename In review', exact: true}).click();
    await page.evaluate(() => window.detailFixture.externalStateEdit('in-review'));
    await settings.getByRole('textbox', {name: 'Status name', exact: true}).fill('My review');
    await settings.getByRole('button', {name: 'Save', exact: true}).click();
    await settings.getByRole('button', {name: 'Load latest saved status', exact: true}).click();
    assert.equal(await settings.getByRole('textbox', {name: 'Status name', exact: true}).inputValue(), 'External review');
    await settings.getByRole('textbox', {name: 'Status name', exact: true}).fill('In review');
    await settings.getByRole('button', {name: 'Save', exact: true}).click();
    await settings.getByRole('button', {name: 'Rename In review', exact: true}).waitFor();
    await settings.getByRole('button', {name: 'Archive Deferred', exact: true}).click();
    await settings.getByRole('button', {name: 'Restore Deferred', exact: true}).waitFor();
    await snap('desktop-state-management');
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('.pandat69-kanban-column').count(), 6, 'Existing tasks in archived statuses remain visible');
    await page.getByRole('button', {name: 'Open task details', exact: true}).click();
    await modal.getByRole('button', {name: 'Status: Blocked. Change status'}).click();
    await page.getByRole('menuitemradio', {name: 'In review', exact: true}).click();
    await modal.getByRole('button', {name: 'Status: In review. Change status'}).waitFor();
    await page.keyboard.press('Escape');
    await page.getByRole('button', {name: 'Kanban focus mode', exact: true}).click();
    const dragged = await page.locator('.pandat69-kanban-card[data-task-id="42"]').boundingBox();
    const target = await page.locator('.pandat69-kanban-column[data-status="pending"] .pandat69-kanban-column-content').boundingBox();
    await page.mouse.move(dragged.x + 50, dragged.y + 20);
    await page.mouse.down();
    await page.mouse.move(dragged.x + 60, dragged.y + 30, {steps: 3});
    await page.mouse.move(target.x + target.width / 2, target.y + 350, {steps: 20});
    await page.mouse.up();
    await page.waitForFunction(() => document.querySelector('.pandat69-kanban-card[data-task-id="42"]')?.closest('.pandat69-kanban-column')?.dataset.status === 'pending');
    await page.getByRole('button', {name: 'Exit Kanban focus mode', exact: true}).click();
    for (const width of [400, 360]) {
        await page.setViewportSize({width, height: 844});
        await page.getByRole('button', {name: 'Kanban focus mode', exact: true}).click();
        await snap(`mobile-kanban-${width}`);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await page.getByRole('button', {name: 'Exit Kanban focus mode', exact: true}).click();
        await page.getByRole('button', {name: 'Open task details', exact: true}).click();
        await modal.getByRole('button', {name: 'Edit priority', exact: true}).click();
        await snap(`mobile-inline-editor-${width}`);
        const bounds = await page.getByRole('dialog', {name: 'Edit priority', exact: true}).boundingBox();
        assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width);
        await page.keyboard.press('Escape');
        await page.keyboard.press('Escape');
    }
    await page.goto(url + '/?mode=long');
    await page.getByRole('button', {name: 'Checklist', exact: true}).click();
    const alignment = await page.locator('.pandat69-checklist-row').first().evaluate(row => {
        const input = row.querySelector('input').getBoundingClientRect();
        const text = row.querySelector('.pandat69-checklist-text');
        const box = text.getBoundingClientRect();
        const css = getComputedStyle(text);
        return Math.abs(input.top + input.height / 2 - (box.top + parseFloat(css.paddingTop) + parseFloat(css.lineHeight) / 2));
    });
    assert.ok(alignment <= 1, `Checkbox aligns with first text line: ${alignment}px difference`);
    await snap('mobile-checklist-alignment');
    assert.deepEqual(errors, []);
    console.log(`Workflow UI passed: states, category seed/rename, column persistence, fullscreen, unclipped menus, modal status/completion, quick-edit save/cancel/error, assignment, mobile geometry, checklist alignment. Screenshots: ${output}`);
} catch (error) {
    await snap('failure');
    console.error(`Failure screenshot: ${output}/failure.png`);
    console.error(errors);
    throw error;
} finally {
    await browser.close();
    await new Promise(resolve => server.close(resolve));
}
