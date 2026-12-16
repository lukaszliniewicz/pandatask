import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
const require = createRequire(import.meta.url);
const webpack = require('webpack');
const sass = require('sass');
const {chromium} = require('playwright');
const root = path.resolve(import.meta.dirname, '..');
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-performance-'));
const skipBenchmark = Boolean(process.env.PANDATASK_PERFORMANCE_SKIP_BENCHMARK);
// Baseline comparison is opt-in (T11-05): no historical commit is fetched
// unless PANDATASK_PERFORMANCE_BASE_REF names one, and never when
// benchmarking is skipped. The public tree starts from one commit, so
// its run builds and samples the candidate only.
const baselineRef = skipBenchmark ? null : (process.env.PANDATASK_PERFORMANCE_BASE_REF || null);
const baseline = path.join(output, 'baseline-source');
const buildSources = [['candidate', root]];
if (baselineRef) {
    await fs.mkdir(baseline);
    try {
        execFileSync('tar', ['-x', '-C', baseline], {input: execFileSync('git', ['archive', baselineRef, 'src', 'includes', 'assets'], {cwd: root, maxBuffer: 64 * 1024 * 1024})});
    } catch (error) {
        throw new Error(`Baseline extraction failed for ${baselineRef}: fetch full history or unset PANDATASK_PERFORMANCE_BASE_REF, or set PANDATASK_PERFORMANCE_SKIP_BENCHMARK. ${error.stderr?.toString().trim() || error.message}`);
    }
    buildSources.unshift(['baseline', baseline]);
}
for (const [name, source] of buildSources) {
    const compiler = webpack({
        mode: 'production', devtool: false, optimization: {minimize: false},
        entry: path.join(root, 'tests/fixtures/task-performance.jsx'),
        output: {path: path.join(output, name), filename: 'fixture.js'},
        resolve: {extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'], modules: [path.join(root, 'node_modules'), 'node_modules'], alias: {'@fixture-src': path.join(source, 'src')}},
        module: {rules: [
            {test: /\.[jt]sx?$/, exclude: /node_modules/, use: {loader: require.resolve('babel-loader'), options: {babelrc: false, configFile: false, presets: [require.resolve('@babel/preset-react'), require.resolve('@babel/preset-typescript')]}}},
            {test: /\.scss$/, type: 'asset/source'}, {test: /mermaid\.min\.js$/, type: 'asset/resource'},
        ]},
    });
    await new Promise((resolve, reject) => compiler.run((error, stats) => {
        compiler.close(() => {});
        error || stats.hasErrors() ? reject(error || Error(stats.toString({all: false, errors: true}))) : resolve();
    }));
}
const css = sass.compile(path.join(root, 'assets/scss/main.scss'), {silenceDeprecations: ['legacy-js-api']}).css;
const statuses = [{key: 'review', label: 'Awaiting review', color: '#38506b', is_active: true}, {key: 'done', label: 'Done', color: '#358050', is_active: true}];
const raw = '<h2>Working brief</h2><p>' + 'A neutral description retained for editing and calendar export. '.repeat(38) + '</p>';
const tasks = Array.from({length: 337}, (_, i) => ({
    id: i + 1, name: 'Task ' + String(i + 1).padStart(3, '0'),
    board_name: 'group_' + (i % 10), board_display_name: 'Group ' + (i % 10),
    creator_id: 8, assigned_user_ids: [8], assigned_users: [],
    description: raw, description_rendered: '<section data-canonical="yes">' + raw + '</section>', has_description: true,
    status: 'review', status_definition: statuses[0], can_edit: true, archived: 0, priority: 8,
    parent_task_id: null, deadline: '2027-01-12', checklist: [], predecessors: [],
}));
const mutations = [];
const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname.startsWith('/api/')) {
        let data;
        if (request.method === 'POST') {
            let body = '';
            for await (const chunk of request) body += chunk;
            const change = JSON.parse(body); mutations.push({path: url.pathname, change});
            data = {task: {...tasks[0], ...change}};
        } else if (url.pathname.endsWith('/statuses')) data = {statuses, can_manage: false};
        else if (/\/tasks\/\d+$/.test(url.pathname)) data = {task: tasks[Number(url.pathname.split('/').pop()) - 1]};
        else {
            let list = tasks.map(task => url.searchParams.has('hierarchy')
                ? {...task, board_name: 'user_8', board_display_name: 'My tasks', parent_task_id: [51, 52].includes(task.id) ? 50 : null}
                : task);
            if (url.searchParams.get('search')) list = list.slice(0, 12);
            const fields = url.searchParams.get('fields')?.split(',');
            if (fields) list = list.map(task => Object.fromEntries(Object.entries(task).filter(([key]) => fields.includes(key))));
            data = {tasks: list};
        }
        response.setHeader('Content-Type', 'application/json'); response.end(JSON.stringify(data)); return;
    }
    const mode = url.searchParams.get('source') || 'candidate';
    try {
        let body, type;
        if (url.pathname === '/') {
            body = `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/fixture.css"><style>body{font:16px system-ui;margin:8px}.pandat69-container{display:block;max-width:1100px;margin:auto;padding:12px}button:focus-visible{outline:3px solid #245daa}</style><div id="root"></div><script src="/${mode}/fixture.js"></script></html>`; type = 'text/html';
        } else if (url.pathname === '/fixture.css') {body = css; type = 'text/css';}
        else {body = await fs.readFile(path.join(output, url.pathname)); type = 'text/javascript';}
        response.setHeader('Content-Type', type); response.end(body);
    } catch {response.writeHead(404).end();}
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const origin = 'http://127.0.0.1:' + server.address().port;
console.log('Fixture artifacts: ' + output);
const browser = await chromium.launch({headless: true});
const errors = [], samples = [];
const open = async (source, query = '', cpu = 1) => {
    const page = await browser.newPage({viewport: {width: 390, height: 844}});
    page.on('pageerror', error => errors.push(error.message));
    if (cpu !== 1) await (await page.context().newCDPSession(page)).send('Emulation.setCPUThrottlingRate', {rate: cpu});
    await page.goto(origin + '/?source=' + source + query);
    await page.waitForFunction(() => window.fixtureReady);
    return page;
};
try {
    for (let run = 0; run < (skipBenchmark ? 0 : 3); run++) for (const source of (baselineRef ? ['baseline', 'candidate'] : ['candidate'])) {
        const page = await open(source, '', 4);
        await page.waitForTimeout(350);
        samples.push({source, run, ...await page.evaluate(() => ({
            ...window.fixtureReady,
            rows: document.querySelectorAll('.pandat69-compact-item').length,
            collectionBytes: window.fixtureRequests.find(r => r.path.endsWith('/tasks')).bytes,
            statusReads: window.fixtureRequests.filter(r => r.path.endsWith('/statuses')).length,
            maxLongTask: Math.max(0, ...window.longTasks), totalLongTask: window.longTasks.reduce((sum, value) => sum + value, 0),
        }))});
        await page.close();
    }
    await fs.writeFile(path.join(output, 'samples.json'), JSON.stringify(samples, null, 2));
    const page = await open('candidate');
    const rows = () => page.locator('.pandat69-compact-item');
    assert.equal(await rows().count(), 50);
    // A real deadline reads in the L-03 date format in a compact row, never as raw ISO (I-22).
    assert.match(await rows().first().textContent(), /12 Jan 2027/, 'compact row shows the deadline formatted, not ISO');
    assert.doesNotMatch(await rows().first().textContent(), /2027-01-12/, 'compact row never prints the raw deadline');
    await page.screenshot({path: path.join(output, 'mobile-initial.png')});
    await page.getByRole('button', {name: 'Show 50 more tasks'}).scrollIntoViewIfNeeded();
    await page.screenshot({path: path.join(output, 'mobile-pagination.png')});
    await page.setViewportSize({width: 1200, height: 900});
    await page.screenshot({path: path.join(output, 'desktop-pagination.png')});
    await page.setViewportSize({width: 390, height: 844});
    assert.equal(await page.evaluate(() => window.fixtureRequests.filter(r => r.path.endsWith('/statuses')).length), 0);
    await rows().first().getByRole('button', {name: 'Task actions'}).click();
    await page.getByRole('menuitem', {name: 'Edit', exact: true}).click();
    assert.equal(await page.evaluate(() => window.editSummary.has_description), true);
    assert.equal(await page.evaluate(() => Object.hasOwn(window.editSummary, 'description')), false);
    await rows().first().getByRole('button', {name: 'Status: Awaiting review. Change status'}).click();
    await page.getByRole('menuitemradio', {name: 'Done', exact: true}).waitFor();
    assert.equal(await page.evaluate(() => window.fixtureRequests.filter(r => r.path.endsWith('/statuses')).length), 1);
    await page.keyboard.press('Escape');
    const expectedFocus = await page.evaluate(() => {
        const tasks = window.fixtureTasks;
        const groups = [...new Set(tasks.map(task => task.board_name))];
        return groups.flatMap(board => tasks.filter(task => task.board_name === board))[50].name;
    });
    await page.getByRole('button', {name: 'Show 50 more tasks'}).click();
    assert.equal(await rows().count(), 100);
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), expectedFocus);
    await page.getByRole('button', {name: 'Refresh tasks', exact: true}).click();
    await page.waitForTimeout(150);
    assert.equal(await rows().count(), 100);
    await page.getByRole('button', {name: 'Toggle filter'}).click();
    await page.waitForFunction(() => document.querySelectorAll('.pandat69-compact-item').length === 12);
    await page.getByRole('button', {name: 'Toggle filter'}).click();
    await page.waitForFunction(() => document.querySelectorAll('.pandat69-compact-item').length === 50);
    while (await page.getByRole('button', {name: /Show \d+ more tasks/}).count()) await page.getByRole('button', {name: /Show \d+ more tasks/}).click();
    assert.equal(await rows().count(), 337);
    await page.getByRole('button', {name: 'Toggle full row'}).click();
    await page.getByRole('button', {name: 'Show description for Task 001'}).click();
    await page.locator('[data-canonical="yes"]').waitFor();
    assert.equal(await page.evaluate(() => window.fixtureRequests.filter(r => r.path === 'tasks/1').length), 1);
    for (const width of [390, 360, 320]) {
        await page.setViewportSize({width, height: 844});
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'expanded full row overflows horizontally at ' + width + 'px');
    }
    await page.setViewportSize({width: 390, height: 844});
    await page.screenshot({path: path.join(output, 'mobile-expanded.png'), fullPage: true});
    await page.close();
    const hierarchy = await open('candidate', '&hierarchy=1');
    await hierarchy.locator('[data-task-id="50"]').getByRole('button', {name: 'Expand subtasks'}).click();
    await hierarchy.locator('[data-task-id="51"]').waitFor();
    await hierarchy.locator('[data-task-id="52"]').waitFor();
    assert.equal(await hierarchy.locator('.pandat69-compact-item').count(), 52);
    await hierarchy.setViewportSize({width: 1200, height: 900});
    await hierarchy.locator('[data-task-id="1"]').scrollIntoViewIfNeeded();
    const drag = await hierarchy.locator('[data-task-id="1"] .pandat69-drag-handle').boundingBox();
    const drop = await hierarchy.locator('[data-task-id="2"] .pandat69-compact-title').boundingBox();
    await hierarchy.mouse.move(drag.x + drag.width / 2, drag.y + drag.height / 2);
    await hierarchy.mouse.down();
    await hierarchy.mouse.move(drag.x + drag.width / 2 + 12, drag.y + drag.height / 2, {steps: 3});
    await hierarchy.mouse.move(drop.x + drop.width / 2, drop.y + drop.height / 2, {steps: 12});
    await hierarchy.mouse.up();
    await hierarchy.waitForFunction(() => window.fixtureRequests.some(r => r.path === 'tasks/1'));
    assert.equal(mutations.some(m => m.path === '/api/tasks/1' && Number(m.change.parent_task_id) === 2), true);
    await hierarchy.close();
    assert.deepEqual(errors, []);
    assert.equal(samples.filter(s => s.source === 'candidate').every(s => s.rows === 50 && s.statusReads === 0), true);
    await fs.writeFile(path.join(output, 'results.json'), JSON.stringify({baselineCommit: baselineRef ? execFileSync('git', ['rev-parse', baselineRef], {cwd: root, encoding: 'utf8'}).trim() : null, protocol: baselineRef ? '337 neutral tasks; paired 390x844 Chromium, 4x CPU, loopback; three loads per source; production React, unminified fixture bundle; no production latency claim' : '337 neutral tasks; candidate only (no baseline ref configured), 390x844 Chromium, 4x CPU, loopback; three loads; production React, unminified fixture bundle; no production latency claim', samples, acceptance: 'pagination, focus, filters, refresh, edge expansion, raw edit input, lazy status and canonical description, mobile containment passed'}, null, 2));
    console.log(JSON.stringify({output, samples, acceptance: 'passed'}));
} finally {await browser.close(); await new Promise(resolve => server.close(resolve));}
