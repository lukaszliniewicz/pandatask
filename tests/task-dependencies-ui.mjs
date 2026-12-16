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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-task-dependencies-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/task-dependencies.jsx'),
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
    if (error || stats.hasErrors()) reject(error || new Error(stats.toString({ all: false, errors: true })));
    else resolve();
}));
const css = sass.compile(path.join(root, 'assets/scss/components/_rich-content.scss')).css
    + sass.compile(path.join(root, 'assets/scss/components/_task-details.scss')).css
    + sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: ['legacy-js-api'] }).css;
await fs.writeFile(path.join(output, 'fixture.css'), css);
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Task dependencies acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:24px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const url = `http://127.0.0.1:${server.address().port}/`;
const browser = await chromium.launch({ headless: true });
const page = await browser.newPage({ viewport: { width: 1280, height: 1000 } });
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));

try {
    await page.goto(url);
    await page.getByRole('heading', { name: 'Waiting-on tasks fixture' }).waitFor();

    // Filter wording: one waiting term in the visible label, name and title.
    const filter = page.getByRole('button', { name: 'Show only tasks waiting on another task' });
    assert.equal(await filter.getAttribute('title'), 'Show only tasks waiting on another task');
    assert.match(await filter.textContent(), /Waiting on/);

    // Compact chip: short visible word, full waiting list in title and name.
    const compactRow = page.locator('.pandat69-compact-item[data-task-id="966"]');
    const compactChip = compactRow.locator('.pandat69-ui-chip');
    assert.match(await compactChip.getAttribute('title'), /^Waiting on Collect the stories, Book the venue\./);
    assert.equal(await compactChip.getAttribute('aria-label'), 'Waiting on Collect the stories, Book the venue');
    assert.match(await compactChip.textContent(), /Waiting/);
    assert.match(await compactRow.textContent(), /31 Dec 2026 \(provisional\)/, 'compact row shows the provisional deadline');

    // Full chip in a list row, with the provisional deadline where a real one would be.
    const listRow = page.locator('.pandat69-task-item[data-task-id="969"]');
    const listChip = listRow.locator('.pandat69-ui-chip');
    assert.match(await listChip.textContent(), /Waiting on Collect the stories/);
    assert.equal(await listChip.getAttribute('aria-label'), 'Waiting on Collect the stories');
    assert.match(await listRow.textContent(), /Deadline:\s*23 Dec 2026 \(provisional\)/);
    assert.match(await listRow.locator('[title*="Planned from when Collect the stories is due"]').textContent(), /23 Dec 2026/);

    // A task with its own dates shows those only.
    const realRow = page.locator('.pandat69-task-item[data-task-id="968"]');
    assert.match(await realRow.textContent(), /2026-12-31/);
    assert.doesNotMatch(await realRow.textContent(), /\(provisional\)/);

    // Only hidden tasks waited on: the chip says so plainly, with no dates.
    const kanbanCard = page.locator('.pandat69-kanban-card[data-task-id="967"]');
    assert.match(await kanbanCard.locator('.pandat69-ui-chip').textContent(), /Waiting on a task you cannot see/);
    assert.doesNotMatch(await kanbanCard.textContent(), /\(provisional\)/);

    // Task picker: status labels, not keys, and picking keeps the list usable.
    const search = page.getByLabel('Search for tasks to wait on', { exact: true });
    await search.click();
    await page.getByRole('option', { name: /Collect the stories/ }).waitFor();
    const optionText = await page.getByRole('option', { name: /Book the venue/ }).textContent();
    assert.match(optionText, /\(In progress\)/);
    assert.doesNotMatch(optionText, /\(in-progress\)/);
    assert.match(await page.getByRole('option', { name: /Collect the stories/ }).textContent(), /\(Pending\)/);

    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Remove Collect the stories' }).waitFor();
    assert.equal(await page.getByLabel('Selected tasks').textContent(), '964');
    assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('role')), 'combobox', 'focus stays in the search after a pick');
    assert.equal(await page.getByRole('option', { name: /Collect the stories/ }).count(), 0, 'picked task leaves the suggestions');
    await page.getByRole('option', { name: /Book the venue/ }).waitFor();

    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await page.getByRole('button', { name: 'Remove Book the venue' }).waitFor();
    assert.equal(await page.getByLabel('Selected tasks').textContent(), '964,965');
    assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('role')), 'combobox', 'focus stays in the search after the second pick');

    // A pick that would close a waiting-on cycle is refused with a
    // reason, and the selection does not change (B-05): Chase the
    // proofs already waits on the current task 966.
    await page.getByRole('option', { name: /Chase the proofs/ }).click();
    await page.getByRole('alert').filter({ hasText: 'would create a cycle' }).waitFor();
    assert.match(await page.getByRole('alert').filter({ hasText: 'would create a cycle' }).textContent(), /Chase the proofs/);
    assert.equal(await page.getByLabel('Selected tasks').textContent(), '964,965', 'refused pick leaves the selection unchanged');
    await page.keyboard.press('Escape');

    // Task detail: notice copy is true about the automatic start, and the
    // provisional start and deadline sit where real dates would be.
    await page.getByRole('button', { name: 'Open the waiting task' }).click();
    await page.getByRole('heading', { name: 'Publish the newsletter', level: 2 }).waitFor();
    const notice = page.locator('.pandat69-dependency-notice');
    assert.match(await notice.textContent(), /Waiting on Collect the stories, Book the venue/);
    assert.match(await notice.textContent(), /starts automatically because it is pending/);
    assert.doesNotMatch(await notice.textContent(), /prerequisite|Blocked by|status stays unchanged/);
    const meta = page.locator('.pandat69-modern-meta-grid');
    assert.match(await meta.textContent(), /28 Dec 2026 \(provisional\)/);
    assert.match(await meta.textContent(), /31 Dec 2026 \(provisional\)/);
    assert.match(await page.getByRole('region', { name: 'Relationships' }).textContent(), /Waiting on:/);
    await page.screenshot({ path: path.join(output, 'detail-1280.png'), fullPage: true });

    // Following a predecessor link pushes history: Back returns to the
    // waiting task, and Back again leaves the detail.
    await notice.getByRole('button', { name: 'Collect the stories' }).click();
    await page.getByRole('heading', { name: 'Collect the stories', level: 2 }).waitFor();
    assert.match(page.url(), /open_task=964/);
    await page.goBack();
    await page.getByRole('heading', { name: 'Publish the newsletter', level: 2 }).waitFor();
    assert.match(page.url(), /open_task=966/);
    assert.equal(await page.locator('dialog[open]').count(), 1, 'detail stays open after Back to the waiting task');
    await page.goBack();
    await page.waitForFunction(() => !document.querySelector('dialog[open]'));
    await page.getByRole('button', { name: 'Open the waiting task' }).waitFor();
    assert.doesNotMatch(page.url(), /open_task=/);

    // No banned member-facing terms anywhere on the page.
    const pageText = await page.locator('body').textContent();
    assert.doesNotMatch(pageText, /Blocked by|Dependency blocked|Starts After|prerequisite|Depends on|Search for predecessor tasks/);

    // Narrow width: the surfaces changed here fit, and the detail sheet
    // stays inside the viewport. (The whole fixture page still carries the
    // legacy list-row footer, which overflows at 360px independently.)
    await page.setViewportSize({ width: 360, height: 900 });
    for (const selector of [
        '.pandat69-compact-item[data-task-id="966"]',
        '.pandat69-kanban-card[data-task-id="967"]',
    ]) {
        const bounds = await page.locator(selector).evaluate((element) => {
            const rect = element.getBoundingClientRect();
            return { left: rect.left, right: rect.right };
        });
        assert.ok(bounds.left >= 0 && bounds.right <= 360, `${selector} fits at 360px`);
    }
    await page.getByRole('button', { name: 'Open the waiting task' }).click();
    await page.getByRole('heading', { name: 'Publish the newsletter', level: 2 }).waitFor();
    const noticeRight = await page.locator('.pandat69-dependency-notice').evaluate((element) => element.getBoundingClientRect().right);
    assert.ok(noticeRight <= 360, 'notice fits at 360px');
    await page.screenshot({ path: path.join(output, 'detail-360.png'), fullPage: true });
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('dialog[open]'));
    await page.screenshot({ path: path.join(output, 'page-360.png'), fullPage: true });

    // Dark appearance at narrow width, then the page fits again at 768px.
    await page.evaluate(() => {
        document.documentElement.dataset.pandataskMode = 'dark';
    });
    await page.screenshot({ path: path.join(output, 'page-360-dark.png'), fullPage: true });
    await page.setViewportSize({ width: 768, height: 1000 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true, 'no horizontal overflow at 768px');
    await page.screenshot({ path: path.join(output, 'page-768-dark.png'), fullPage: true });

    assert.deepEqual(errors, []);
    console.log(`Task dependencies UI passed: chips, notice, provisional dates, task picker and Back navigation. Screenshots: ${output}`);
} catch (error) {
    await page.screenshot({ path: path.join(output, 'failure.png'), fullPage: true }).catch(() => {});
    console.error(`Failure screenshot: ${output}/failure.png`);
    console.error(errors);
    throw error;
} finally {
    await browser.close();
    await new Promise((resolve) => server.close(resolve));
}
