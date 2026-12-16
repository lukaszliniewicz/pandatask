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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-ui-navigation-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/ui-navigation.jsx'),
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
    }, { test: /\.scss$/, type: 'asset/source' }] },
});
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
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask navigation components acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:24px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
const server = http.createServer(async (request, response) => {
    const pathname = new URL(request.url, 'http://localhost').pathname;
    const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
    try {
        const content = await fs.readFile(path.join(output, filename));
        response.setHeader('Content-Type', filename.endsWith('.js') ? 'text/javascript' : filename.endsWith('.css') ? 'text/css' : 'text/html');
        response.end(content);
    } catch {
        response.writeHead(404).end();
    }
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const url = `http://127.0.0.1:${server.address().port}`;

const browser = await chromium.launch({ headless: true });
const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));

const setAppearance = (mode) => page.evaluate((appearance) => {
    const element = document.documentElement;
    element.dataset.pandataskMode = appearance;
    element.style.colorScheme = appearance;
}, mode);

try {
    await page.goto(url);
    await setAppearance('light');
    await page.getByRole('heading', { name: 'Navigation components' }).waitFor();

    // Tabs: roles, selection, automatic activation, arrow/Home/End keys.
    const tablist = page.getByRole('tablist', { name: 'Fixture sections' });
    const tabs = tablist.getByRole('tab');
    assert.equal(await tabs.count(), 4);
    assert.equal(await tabs.first().getAttribute('aria-selected'), 'true');
    const firstControls = await tabs.first().getAttribute('aria-controls');
    assert.ok(firstControls?.endsWith('-one-panel'), `aria-controls points at the first panel, got ${firstControls}`);
    await page.getByText('First panel content.').waitFor();
    const selectedStyle = await tabs.first().evaluate((node) => {
        const style = getComputedStyle(node);
        return { width: style.borderBottomWidth, color: style.borderBottomColor };
    });
    assert.equal(selectedStyle.width, '2px');
    assert.notEqual(selectedStyle.color, 'rgba(0, 0, 0, 0)');
    await tabs.first().focus();
    await page.keyboard.press('ArrowRight');
    assert.equal(await tabs.nth(1).getAttribute('aria-selected'), 'true');
    assert.equal(await page.evaluate(() => document.activeElement?.textContent), 'Second');
    assert.equal(await tabs.nth(1).getAttribute('tabindex'), '0');
    assert.equal(await tabs.first().getAttribute('tabindex'), '-1');
    await page.keyboard.press('End');
    assert.equal(await tabs.nth(3).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('ArrowRight');
    assert.equal(await tabs.first().getAttribute('aria-selected'), 'true', 'Arrow keys wrap around');
    await page.keyboard.press('ArrowLeft');
    assert.equal(await tabs.nth(3).getAttribute('aria-selected'), 'true');

    // A disabled tab is skipped by the arrow keys and cannot be reached.
    const disabledTab = page.getByRole('tab', { name: 'Closed' });
    assert.equal(await disabledTab.isDisabled(), true);
    assert.equal(await disabledTab.getAttribute('tabindex'), '-1');
    await page.getByRole('tab', { name: 'Open' }).focus();
    await page.keyboard.press('ArrowRight');
    assert.equal(await page.getByRole('tab', { name: 'After' }).getAttribute('aria-selected'), 'true');

    // Disclosure: the row is a button, chevron rotates, nesting is independent.
    const closedSection = page.getByRole('button', { name: /Closed section/ });
    assert.equal(await closedSection.getAttribute('aria-expanded'), 'false');
    await closedSection.click();
    assert.equal(await closedSection.getAttribute('aria-expanded'), 'true');
    await page.getByText('Closed section content.').waitFor();
    const chevronTransform = await closedSection.locator('svg').evaluate((node) => getComputedStyle(node).transform);
    assert.notEqual(chevronTransform, 'none', 'The chevron rotates when the section opens');
    await page.getByRole('button', { name: 'Inner section' }).click();
    await page.getByText('Inner section content.').waitFor();
    assert.equal(await page.getByRole('button', { name: 'Outer section' }).getAttribute('aria-expanded'), 'true');

    // DateNavigator: previous, today, next and the jump label.
    await page.getByRole('button', { name: 'Next month' }).click();
    await page.getByRole('button', { name: /January 2027\. Choose date/ }).waitFor();
    await page.getByRole('button', { name: 'Previous month' }).click();
    await page.getByRole('button', { name: /November 2026\. Choose date/ }).waitFor();
    await page.getByRole('button', { name: 'Today' }).first().click();
    await page.getByRole('button', { name: /December 2026\. Choose date/ }).waitFor();
    const compactText = page.locator('.pandat69-ui-date-nav.is-compact .pandat69-ui-date-nav-label-compact');
    assert.equal(await compactText.first().isVisible(), true);
    assert.match(await compactText.first().textContent(), /8 – 14 Dec/);

    // Combobox static states from the fixture.
    await page.getByRole('option', { name: 'Ada Example' }).first().waitFor();
    assert.equal(await page.getByText('Loading', { exact: true }).isVisible(), true);
    assert.equal(await page.getByText('No results found').isVisible(), true);
    assert.equal(await page.getByRole('alert').isVisible(), true);

    // Combobox async source: debounce, arrow keys, activedescendant, Enter.
    const fruit = page.getByLabel('Fruit, search as you type');
    await fruit.fill('ap');
    await page.getByRole('option', { name: 'Apple' }).waitFor();
    await page.keyboard.press('ArrowDown');
    await page.waitForFunction(() => document.getElementById('combo-async')?.getAttribute('aria-activedescendant'));
    const activeDescendant = await fruit.getAttribute('aria-activedescendant');
    assert.ok(activeDescendant?.endsWith('-option-0'), `aria-activedescendant points at the first option, got ${activeDescendant}`);
    assert.equal(await page.getByRole('option', { name: 'Apple' }).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('ArrowDown');
    await page.waitForFunction(() => document.getElementById('combo-async-listbox-option-1')?.getAttribute('aria-selected') === 'true');
    assert.equal(await page.getByRole('option', { name: 'Apricot' }).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.getElementById('combo-async')?.value === 'Apricot');
    assert.equal(await fruit.inputValue(), 'Apricot');
    assert.match(await page.getByText(/Selected fruit:/).textContent(), /Apricot/);
    assert.equal(await page.locator('#combo-async-listbox').count(), 0, 'Selecting a single option closes its list');

    // Escape closes the list only; the typed query stays.
    await fruit.fill('cher');
    await page.getByRole('option', { name: 'Cherry' }).waitFor();
    await page.keyboard.press('Escape');
    assert.equal(await fruit.inputValue(), 'cher');
    assert.equal(await page.getByRole('option', { name: 'Cherry' }).count(), 0);
    await page.keyboard.press('ArrowDown');
    await page.getByRole('option', { name: 'Cherry' }).waitFor();

    // Multiple selection with removable chips.
    const people = page.getByLabel('People, multiple selection');
    await people.fill('Ben');
    await page.locator('#combo-multiple-listbox').getByRole('option', { name: 'Ben Example' }).click();
    await page.getByRole('button', { name: 'Remove Ben Example' }).waitFor();
    await page.getByRole('button', { name: 'Remove Ben Example' }).click();
    assert.equal(await page.getByRole('button', { name: 'Remove Ben Example' }).count(), 0);

    // Disabled colours come from the disabled tokens, in both appearances.
    const disabledInput = page.getByLabel('Person, disabled');
    assert.equal(await disabledInput.isDisabled(), true);
    const disabledColours = () => page.evaluate(() => {
        const input = document.getElementById('combo-disabled');
        const style = getComputedStyle(input);
        return { background: style.backgroundColor, color: style.color };
    });
    assert.deepEqual(await disabledColours(), { background: 'rgb(233, 236, 239)', color: 'rgb(95, 104, 114)' });

    // Keyboard focus shows the focus ring on the combobox input.
    await fruit.focus();
    await page.keyboard.press('Tab');
    let reached = false;
    for (let attempt = 0; attempt < 40 && !reached; attempt += 1) {
        reached = await page.evaluate(() => document.activeElement?.id === 'combo-async');
        if (!reached) await page.keyboard.press('Tab');
    }
    assert.equal(reached, true, 'Tab reaches the combobox input');
    const ring = await fruit.evaluate((node) => {
        const style = getComputedStyle(node);
        return { width: style.outlineWidth, color: style.outlineColor, style: style.outlineStyle };
    });
    assert.equal(ring.width, '2px');
    assert.equal(ring.color, 'rgb(26, 84, 148)', 'The focus ring uses the focus token in light appearance');

    // Narrow width: no page overflow, and the eight-tab strip scrolls itself.
    await page.setViewportSize({ width: 360, height: 800 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
    const strip = await page.evaluate(() => {
        const list = [...document.querySelectorAll('.pandat69-ui-tablist')].find((node) => node.querySelectorAll('.pandat69-ui-tab').length === 8);
        return { scrollWidth: list.scrollWidth, clientWidth: list.clientWidth };
    });
    assert.ok(strip.scrollWidth > strip.clientWidth, 'The tab strip scrolls horizontally in a narrow container');

    // Dark appearance: disabled colours follow the dark tokens.
    await page.setViewportSize({ width: 1280, height: 1000 });
    await setAppearance('dark');
    await page.waitForTimeout(150);
    assert.deepEqual(await disabledColours(), { background: 'rgb(45, 57, 72)', color: 'rgb(165, 177, 191)' });

    await page.screenshot({ path: path.join(output, 'ui-navigation.png'), fullPage: true });
    assert.deepEqual(errors, []);
    console.log(`UI navigation passed: tabs, disclosure, date navigator and combobox in both appearances. Screenshots: ${output}`);
} finally {
    await browser.close();
    server.close();
}
