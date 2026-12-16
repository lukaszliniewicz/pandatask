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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-board-settings-ui-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/board-settings.jsx'),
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
const componentCss = ['_work-reporting.scss']
    .map((file) => sass.compile(path.join(root, 'assets/scss/components', file), { silenceDeprecations: ['legacy-js-api'] }).css)
    .join('\n');
await fs.writeFile(path.join(output, 'fixture.css'), `${css}\n${componentCss}`);
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Board settings acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const base = `http://127.0.0.1:${server.address().port}/`;
const browser = await chromium.launch({ headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] });
const errors = [];
const openPage = async (manage, width = 1280) => {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${base}?manage=${manage}`);
    await page.getByRole('button', { name: 'Board settings', exact: true }).waitFor();
    return page;
};
const isActive = (page, locator) => locator.evaluate((element) => element === document.activeElement);
const activeInDialog = (page) => page.evaluate(() => {
    const element = document.activeElement;
    return Boolean(element && element !== document.body && element.closest('dialog'));
});
const statusRowLabels = (dialog) => dialog.locator('.pandat69-settings-list > li .pandat69-settings-name strong').allTextContents()
    .then((labels) => labels.map((label) => label.trim()));

try {
    // Manager: labelled entry point, collapsing only in a narrow container.
    const page = await openPage(1);
    const settingsButton = page.getByRole('button', { name: 'Board settings', exact: true });
    assert.equal(await settingsButton.count(), 1, 'The header has one Board settings button.');
    assert.match(await settingsButton.textContent(), /Board settings/, 'The button shows its label at desktop width.');
    const labelDisplayWide = await settingsButton.locator('.pandat69-board-settings-label').evaluate((el) => getComputedStyle(el).display);
    assert.notEqual(labelDisplayWide, 'none', 'The label is visible at desktop width.');
    await page.setViewportSize({ width: 360, height: 800 });
    await page.waitForTimeout(300);
    const labelDisplayNarrow = await settingsButton.locator('.pandat69-board-settings-label').evaluate((el) => getComputedStyle(el).display);
    assert.equal(labelDisplayNarrow, 'none', 'The label collapses away in a narrow container.');
    assert.equal(await page.getByRole('button', { name: 'Board settings', exact: true }).count(), 1, 'The accessible name stays when only the icon shows.');
    const narrowBox = await settingsButton.boundingBox();
    assert.ok(narrowBox && narrowBox.width >= 44 && narrowBox.height >= 44, 'The icon-only button keeps a touch target.');
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.waitForTimeout(300);

    // The status filter hides archived statuses no task uses, keeps the
    // ones still in use, and calls the whole list All statuses. The
    // fixture starts with status '' against the 'open' default, so the
    // button already carries its active-filter count in its name.
    const filterSection = page.getByRole('region', { name: 'Status filter', exact: true });
    await filterSection.scrollIntoViewIfNeeded();
    await filterSection.getByRole('button', { name: /^Filter by status/ }).click();
    await page.getByRole('menuitemradio', { name: 'All statuses', exact: true }).waitFor();
    assert.equal(await page.getByRole('menuitemradio', { name: 'Old review (archived)', exact: true }).count(), 0, 'An archived status with no tasks is missing from the filter.');
    assert.equal(await page.getByRole('menuitemradio', { name: 'Used old status (archived)', exact: true }).count(), 1, 'An archived status still in use stays in the filter.');
    await page.keyboard.press('Escape');

    // Board settings dialog: title, tabs, fixed height across tabs.
    await settingsButton.scrollIntoViewIfNeeded();
    await settingsButton.click();
    const dialog = page.getByRole('dialog', { name: 'Board settings', exact: true });
    await dialog.waitFor();
    assert.equal(await dialog.getByRole('tab', { name: 'Categories', exact: true }).count(), 1);
    assert.equal(await dialog.getByRole('tab', { name: 'Statuses', exact: true }).count(), 1);
    assert.equal(await dialog.getByRole('tab', { name: 'Work types', exact: true }).count(), 0, 'Work types moved out of board settings.');
    const categoriesHeight = (await dialog.boundingBox()).height;

    // Categories: add keeps focus on the name field, rename returns it to
    // the row Rename button.
    const newCategoryInput = dialog.getByLabel('New task category', { exact: true });
    await newCategoryInput.fill('Outreach');
    await dialog.getByRole('button', { name: 'Add category', exact: true }).click();
    await dialog.locator('.pandat69-settings-name').filter({ hasText: 'Outreach' }).waitFor();
    assert.equal(await isActive(page, newCategoryInput), true, 'Focus stays on the category name field after adding.');
    await dialog.getByRole('button', { name: 'Rename Outreach', exact: true }).click();
    await dialog.getByRole('textbox', { name: 'Category name', exact: true }).fill('Community outreach');
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    const renamedCategory = dialog.getByRole('button', { name: 'Rename Community outreach', exact: true });
    await renamedCategory.waitFor();
    assert.equal(await isActive(page, renamedCategory), true, 'Saving a rename returns focus to the row Rename button.');

    // Statuses tab: the dialog keeps its height.
    await dialog.getByRole('tab', { name: 'Statuses', exact: true }).click();
    await page.waitForTimeout(300);
    const statusesHeight = (await dialog.boundingBox()).height;
    assert.ok(Math.abs(statusesHeight - categoriesHeight) <= 1, `The dialog height is fixed across tabs (${categoriesHeight}px then ${statusesHeight}px).`);
    assert.deepEqual(await statusRowLabels(dialog), ['Pending', 'In progress', 'Blocked', 'Deferred', 'In review', 'Old review', 'Used old status', 'Done']);
    assert.match(await dialog.textContent(), /and Done always stays last\./, 'The statuses help names Done with its capital (I-22).');

    // Reorder by keyboard: Move up on In review (focused, Enter).
    const moveUpInReview = dialog.getByRole('button', { name: 'Move up In review', exact: true });
    await moveUpInReview.focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => {
        const labels = [...document.querySelectorAll('dialog .pandat69-settings-name strong')].map((el) => el.textContent.trim());
        return labels.indexOf('In review') === labels.indexOf('Deferred') - 1;
    });
    assert.deepEqual(await statusRowLabels(dialog), ['Pending', 'In progress', 'Blocked', 'In review', 'Deferred', 'Old review', 'Used old status', 'Done']);
    await page.waitForFunction(() => document.activeElement?.textContent?.includes('Move up') && document.activeElement?.textContent?.includes('In review'));
    assert.equal(await isActive(page, moveUpInReview), true, 'Focus lands on the same Move up button after moving a status up.');

    // Reorder by click: Move down on Blocked swaps it with In review.
    const blockedBefore = (await statusRowLabels(dialog)).indexOf('Blocked');
    await dialog.getByRole('button', { name: 'Move down Blocked', exact: true }).click();
    await page.waitForFunction((before) => {
        const labels = [...document.querySelectorAll('dialog .pandat69-settings-name strong')].map((el) => el.textContent.trim());
        return labels.indexOf('Blocked') === before + 1;
    }, blockedBefore);
    assert.deepEqual(await statusRowLabels(dialog), ['Pending', 'In progress', 'In review', 'Blocked', 'Deferred', 'Old review', 'Used old status', 'Done']);
    await page.waitForFunction(() => document.activeElement?.textContent?.includes('Move down') && document.activeElement?.textContent?.includes('Blocked'));
    assert.equal(await isActive(page, dialog.getByRole('button', { name: 'Move down Blocked', exact: true })), true, 'Focus lands on the same Move down button after moving a status down.');

    // Reaching the top disables Move up, so focus moves to the row's
    // other move button instead of dropping out of the row.
    const moveUpInProgress = dialog.getByRole('button', { name: 'Move up In progress', exact: true });
    await moveUpInProgress.focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => {
        const labels = [...document.querySelectorAll('dialog .pandat69-settings-name strong')].map((el) => el.textContent.trim());
        return labels[0] === 'In progress';
    });
    assert.deepEqual(await statusRowLabels(dialog), ['In progress', 'Pending', 'In review', 'Blocked', 'Deferred', 'Old review', 'Used old status', 'Done']);
    assert.equal(await dialog.getByRole('button', { name: 'Move up In progress', exact: true }).isDisabled(), true, 'Move up is disabled at the top.');
    await page.waitForFunction(() => document.activeElement?.textContent?.includes('Move down') && document.activeElement?.textContent?.includes('In progress'));
    assert.equal(await isActive(page, dialog.getByRole('button', { name: 'Move down In progress', exact: true })), true, 'Focus lands on the other move button when a status reaches the top.');

    // Done is fixed last with no move or delete controls, and the status
    // second from last cannot move down past it.
    const rows = dialog.locator('.pandat69-settings-list > li');
    const doneRow = rows.last();
    assert.match(await doneRow.textContent(), /Done/);
    assert.equal(await doneRow.getByRole('button', { name: /Move/ }).count(), 0, 'Done has no move buttons.');
    assert.equal(await doneRow.getByRole('button', { name: 'Delete Done', exact: true }).count(), 0, 'Done cannot be deleted.');
    assert.equal(await dialog.getByRole('button', { name: 'Move down Used old status', exact: true }).isDisabled(), true, 'The status before Done cannot move down past it.');

    // Archive leaves focus on its Restore toggle.
    await dialog.getByRole('button', { name: 'Archive Deferred', exact: true }).click();
    const restoreDeferred = dialog.getByRole('button', { name: 'Restore Deferred', exact: true });
    await restoreDeferred.waitFor();
    await page.waitForFunction(() => document.activeElement?.textContent.includes('Restore'));
    assert.equal(await isActive(page, restoreDeferred), true, 'Archiving leaves focus on the row toggle button.');

    // Add a status: focus stays on the new-status field, row lands before Done.
    const newStatusInput = dialog.getByLabel('New status', { exact: true });
    await newStatusInput.fill('Planning');
    await dialog.getByRole('button', { name: 'Add status', exact: true }).click();
    await dialog.locator('.pandat69-settings-name').filter({ hasText: 'Planning' }).waitFor();
    assert.equal(await isActive(page, newStatusInput), true, 'Focus stays on the status name field after adding.');
    assert.equal((await statusRowLabels(dialog)).at(-1), 'Done', 'A new status lands before Done.');

    // Delete an unused archived status: confirmed, gone, focus in the dialog.
    await dialog.getByRole('button', { name: 'Delete Old review', exact: true }).click();
    const confirmDialog = page.getByRole('dialog', { name: 'Delete “Old review”?' });
    await confirmDialog.waitFor();
    await confirmDialog.getByRole('button', { name: 'Delete', exact: true }).click();
    await page.waitForFunction(() => ![...document.querySelectorAll('dialog .pandat69-settings-name strong')].some((el) => el.textContent.trim() === 'Old review'));
    assert.equal(await activeInDialog(page), true, 'Focus stays in the dialog after deleting a status.');

    // A used status offers no Delete at all (its task_count is 2), so
    // the member is never asked to confirm a deletion the server must
    // refuse; Archive remains the offered way to retire it.
    assert.equal(await dialog.getByRole('button', { name: 'Delete In review', exact: true }).count(), 0, 'A status in use offers no Delete button.');
    assert.equal(await dialog.getByRole('button', { name: 'Archive In review', exact: true }).count(), 1, 'A status in use can still be archived.');

    await page.keyboard.press('Escape');
    await dialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(page, settingsButton), true, 'Closing board settings returns focus to its opener.');

    // A manager still gets the inline new-category offer in the task form.
    const taskFormSection = page.getByRole('region', { name: 'Task form', exact: true });
    await taskFormSection.scrollIntoViewIfNeeded();
    assert.equal(await taskFormSection.getByRole('button', { name: 'New category', exact: true }).count(), 1, 'A board manager sees the inline new-category button.');

    // Work types live in the personal Work log now.
    const workSection = page.getByRole('region', { name: 'Personal work log', exact: true });
    await workSection.scrollIntoViewIfNeeded();
    await workSection.getByRole('button', { name: 'Work types', exact: true }).click();
    const workDialog = page.getByRole('dialog', { name: 'Manage work types', exact: true });
    await workDialog.waitFor();
    await workDialog.getByLabel('New work type', { exact: true }).fill('Facilitation');
    await workDialog.getByRole('button', { name: 'Add type', exact: true }).click();
    const workRow = workDialog.locator('li').filter({ hasText: 'Facilitation' });
    await workRow.getByRole('button', { name: 'Rename', exact: true }).click();
    await workDialog.getByRole('textbox', { name: 'Rename Facilitation', exact: true }).fill('Workshop facilitation');
    await workDialog.getByRole('button', { name: 'Save', exact: true }).click();
    await workDialog.locator('li').filter({ hasText: 'Workshop facilitation' }).getByRole('button', { name: 'Archive', exact: true }).click();
    await workDialog.locator('li').filter({ hasText: 'Workshop facilitation' }).getByRole('button', { name: 'Restore', exact: true }).waitFor();
    await page.keyboard.press('Escape');
    await page.close();

    // Member: both lists read-only with the managers line, and no inline
    // new-category offer in the task form.
    const member = await openPage(0);
    await member.getByRole('button', { name: 'Board settings', exact: true }).click();
    const memberDialog = member.getByRole('dialog', { name: 'Board settings', exact: true });
    await memberDialog.waitFor();
    await memberDialog.getByText('Only board managers can change these.', { exact: true }).waitFor();
    assert.match(await memberDialog.textContent(), /Research/, 'A member still sees the category list.');
    assert.equal(await memberDialog.getByRole('button', { name: 'Add category', exact: true }).count(), 0, 'A member cannot add categories.');
    assert.equal(await memberDialog.getByRole('button', { name: /^Rename/ }).count(), 0, 'A member sees no rename buttons.');
    assert.equal(await memberDialog.getByRole('button', { name: /^Delete/ }).count(), 0, 'A member sees no delete buttons.');
    await memberDialog.getByRole('tab', { name: 'Statuses', exact: true }).click();
    await memberDialog.getByText('Only board managers can change these.', { exact: true }).waitFor();
    assert.match(await memberDialog.textContent(), /In review/, 'A member still sees the status list.');
    assert.equal(await memberDialog.getByRole('button', { name: 'Add status', exact: true }).count(), 0, 'A member cannot add statuses.');
    assert.equal(await memberDialog.getByRole('button', { name: /^Move/ }).count(), 0, 'A member sees no move buttons.');
    assert.equal(await memberDialog.getByRole('button', { name: /^Archive/ }).count(), 0, 'A member sees no archive buttons.');
    await member.keyboard.press('Escape');
    await memberDialog.waitFor({ state: 'detached' });
    const memberForm = member.getByRole('region', { name: 'Task form', exact: true });
    await memberForm.scrollIntoViewIfNeeded();
    await memberForm.getByLabel('Category', { exact: true }).waitFor();
    assert.equal(await memberForm.getByRole('button', { name: 'New category', exact: true }).count(), 0, 'A member no longer sees the inline new-category offer.');
    await member.close();

    assert.deepEqual(errors, []);
    console.log('Board settings UI passed: labelled button collapsing when narrow, dialog title and tabs, fixed height, category add/rename focus, keyboard reorder with Done last, archive focus, delete unused and used statuses, archived-empty filter hiding, inline category for managers only, read-only member view, and Work types from the personal Work log.');
} catch (error) {
    console.error(error);
    console.error('Page errors:', errors);
    process.exitCode = 1;
} finally {
    await browser.close();
    server.close();
    await fs.rm(output, { recursive: true, force: true });
}
