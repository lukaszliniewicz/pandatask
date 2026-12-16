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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-ui-fields-ui-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/ui-fields.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Field components acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
try {
    page = await browser.newPage({ viewport: { width: 900, height: 900 } });
    page.on('pageerror', (error) => errors.push(error.message));
    // Turn file-chooser interception on before any test step. Adding the
    // listener only in waitForEvent enables it asynchronously, and an Enter
    // that lands first opens the native chooser unseen (about 1 run in 3).
    page.on('filechooser', () => {});
    await page.goto(url);
    await page.getByRole('heading', { name: 'Field components' }).waitFor();

    // Labels, hints and errors are programmatically wired.
    const title = page.getByLabel('Task name', { exact: true });
    await title.waitFor();
    assert.equal(await title.inputValue(), '');
    const describedBy = (await title.getAttribute('aria-describedby')) || '';
    assert.ok(describedBy.split(' ').length === 1 && describedBy.endsWith('-hint'), 'hint is referenced');
    assert.match(await page.locator(`#${describedBy}`).innerText(), /Use a short, clear name\./);

    const errorField = page.getByLabel('Title with error', { exact: false });
    assert.equal(await errorField.getAttribute('aria-invalid'), 'true');
    const errorDescribedBy = (await errorField.getAttribute('aria-describedby')) || '';
    assert.ok(errorDescribedBy.includes(' '), 'hint and error are both referenced');
    const [hintRef, errorRef] = errorDescribedBy.split(' ');
    assert.match(await page.locator(`#${hintRef}`).innerText(), /Hint for the title field\./);
    assert.match(await page.locator(`#${errorRef}`).innerText(), /Enter a title\./);

    // Marker text is part of the label.
    await page.getByLabel('Reference Required', { exact: true }).waitFor();
    await page.getByLabel('Nickname Optional', { exact: true }).waitFor();

    // One height scale, whatever the container reset sets.
    assert.equal(Math.round((await title.boundingBox()).height), 40);
    assert.equal(Math.round((await page.getByLabel('Small field', { exact: true }).boundingBox()).height), 32);

    // Focus ring comes from the focus token.
    await title.focus();
    await page.keyboard.press('Tab');
    await title.focus();
    const ring = await title.evaluate((element) => {
        const style = window.getComputedStyle(element);
        return { width: style.outlineWidth, style: style.outlineStyle, color: style.outlineColor };
    });
    assert.equal(ring.width, '2px');
    assert.equal(ring.style, 'solid');
    assert.notEqual(ring.color, 'rgba(0, 0, 0, 0)');

    // Disabled colours use the disabled tokens in both appearances.
    const disabledField = page.getByLabel('Archived title', { exact: true });
    const disabledColors = async () => disabledField.evaluate((element) => {
        const style = window.getComputedStyle(element);
        return { background: style.backgroundColor, color: style.color };
    });
    assert.deepEqual(await disabledColors(), { background: 'rgb(233, 236, 239)', color: 'rgb(95, 104, 114)' });
    await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'dark'; });
    await page.waitForFunction(() => getComputedStyle(document.querySelector('input')).color !== '');
    assert.deepEqual(await disabledColors(), { background: 'rgb(45, 57, 72)', color: 'rgb(165, 177, 191)' });
    await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'light'; });

    // Read-only stays in the text colour.
    const readOnly = page.getByLabel('Saved title', { exact: true });
    assert.equal(await readOnly.evaluate((element) => getComputedStyle(element).color), 'rgb(52, 58, 64)');

    // Selects are native, keyboard operable and labelled.
    const stage = page.getByLabel('Stage', { exact: true });
    assert.equal(await stage.evaluate((element) => element.tagName), 'SELECT');
    await stage.focus();
    await page.keyboard.press('ArrowDown');
    assert.notEqual(await stage.inputValue(), 'preparation');

    // Search inputs expose the search role and a working clear button.
    await page.getByRole('search').first().waitFor();
    const search = page.getByLabel('Search tasks', { exact: true });
    assert.equal(await search.inputValue(), 'gathering');
    assert.equal(await search.evaluate((element) => element.type), 'search');
    await page.getByRole('button', { name: 'Clear search', exact: true }).click();
    assert.equal(await search.inputValue(), '');
    assert.equal(await page.getByRole('button', { name: 'Clear search', exact: true }).count(), 0);
    assert.equal(await page.getByLabel('Search notes', { exact: true }).evaluate((element) => element.type), 'search');

    // Date fields keep the native control and show a formatted readout.
    const start = page.getByLabel('Start date', { exact: true });
    assert.equal(await start.evaluate((element) => element.type), 'date');
    assert.equal(await start.inputValue(), '2026-12-12');
    assert.match(await page.locator('.pandat69-ui-date-field-readout').first().innerText(), /Dec 2026/);
    assert.equal(await page.getByLabel('End date', { exact: true }).inputValue(), '');

    // Textareas grow to a maximum and then scroll.
    const shortNotes = page.getByLabel('Short notes', { exact: true });
    assert.ok((await shortNotes.boundingBox()).height >= 55, 'short textarea keeps its rows height');
    const longNotes = page.getByLabel('Long notes', { exact: true });
    const growth = await longNotes.evaluate((element) => ({
        clientHeight: element.clientHeight,
        scrollHeight: element.scrollHeight,
    }));
    assert.ok(growth.scrollHeight > growth.clientHeight, 'long textarea scrolls at its maximum height');

    // File inputs: the button opens the chooser by keyboard and names the file.
    const addImage = page.getByRole('button', { name: 'Add image', exact: true });
    await addImage.waitFor();
    await addImage.focus();
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Add image');
    const chooserPromise = page.waitForEvent('filechooser', { timeout: 10000 });
    await page.keyboard.press('Enter');
    const chooser = await chooserPromise;
    await chooser.setFiles({ name: 'keyboard-choice.png', mimeType: 'image/png', buffer: Buffer.from('fake png') });
    await page.waitForFunction(() => document.querySelector('.pandat69-ui-file-input-name')?.textContent.includes('keyboard-choice.png'));
    assert.match(await page.getByText('gathering-photo.jpg', { exact: true }).innerText(), /gathering-photo\.jpg/);

    // No horizontal overflow in a narrow container, in either appearance.
    await page.setViewportSize({ width: 360, height: 900 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= 360), true);
    await page.evaluate(() => { document.documentElement.dataset.pandataskMode = 'dark'; });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= 360), true);

    assert.deepEqual(errors, []);
    console.log('UI fields UI: labels, hints, errors, focus ring, disabled colours, search, dates, textarea growth, file input and 360px layout passed in light and dark.');
} catch (error) {
    await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
    console.error(`Failure screenshot: ${output}/failure.png`);
    console.error(errors);
    throw error;
} finally {
    await browser.close();
    await new Promise((resolve) => server.close(resolve));
}
