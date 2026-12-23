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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-focus-keyboard-ui-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/focus-keyboard.jsx'),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask focus and keyboard acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px}</style><div id="root"></div><script src="fixture.js"></script></html>`);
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
    await page.getByRole('heading', { name: 'Focus and keyboard fixture' }).waitFor({ timeout: 15000 });
    return page;
};
const isActive = (locator) => locator.evaluate((element) => element === document.activeElement);
const waitActiveLabel = async (page, label) => {
    await page.waitForFunction((expected) => document.activeElement?.getAttribute('aria-label') === expected, label, { timeout: 10000 });
};
const waitActiveText = async (page, text) => {
    await page.waitForFunction((expected) => document.activeElement?.tagName === 'BUTTON' && document.activeElement?.textContent?.trim() === expected, text, { timeout: 10000 });
};
const waitActive = async (page, testId) => {
    await page.waitForFunction((id) => document.activeElement?.id === id, testId, { timeout: 10000 });
};
const shot = async (page, name) => {
    await page.screenshot({ animations: 'disabled', path: path.join(output, name) });
    if (process.env.PANDATASK_FOCUS_SHOTS) {
        await fs.mkdir(process.env.PANDATASK_FOCUS_SHOTS, { recursive: true });
        await fs.copyFile(path.join(output, name), path.join(process.env.PANDATASK_FOCUS_SHOTS, name));
    }
};

try {
    const page = await openPage(1280, 900);

    // A dialog focuses its first field and returns focus to its opener.
    const focusOpener = page.getByRole('button', { name: 'Open focus dialog' });
    await focusOpener.click();
    const focusDialog = page.getByRole('dialog', { name: 'Focus dialog' });
    await focusDialog.waitFor();
    await waitActive(page, 'fk-dialog-field');
    await page.keyboard.press('Escape');
    await focusDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(focusOpener), true, 'Closing a dialog returns focus to the element that opened it.');

    // When the opener unmounted while the dialog was open, focus lands on
    // the board container, never on <body>.
    await page.getByRole('button', { name: 'Open dialog that removes its opener' }).click();
    const removerDialog = page.getByRole('dialog', { name: 'Remover dialog' });
    await removerDialog.waitFor();
    await page.keyboard.press('Escape');
    await removerDialog.waitFor({ state: 'detached' });
    const fallbackIsContainer = await page.evaluate(() => document.activeElement?.classList.contains('pandat69-container') === true);
    assert.equal(fallbackIsContainer, true, 'Focus falls back to the board container when the opener is gone, not to <body>.');

    // Escape closes a suggestion list first; the dialog stays for a second Escape.
    const pickerOpener = page.getByRole('button', { name: 'Open picker dialog' });
    await pickerOpener.click();
    const pickerDialog = page.getByRole('dialog', { name: 'Picker dialog' });
    await pickerDialog.waitFor();
    const dialogPeople = pickerDialog.getByLabel('Search people in dialog');
    await dialogPeople.fill('Ben');
    await pickerDialog.getByRole('option', { name: 'Ben Example' }).waitFor({ timeout: 10000 });
    await page.keyboard.press('Escape');
    assert.equal(await pickerDialog.getByRole('option', { name: 'Ben Example' }).count(), 0, 'Escape closes the suggestion list.');
    assert.equal(await pickerDialog.count(), 1, 'The dialog stays open after Escape closed the list.');
    await page.keyboard.press('Escape');
    await pickerDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(pickerOpener), true, 'The second Escape closes the dialog and returns focus to its opener.');

    // Escape closes a menu inside a dialog first and returns focus to its trigger.
    const menuOpener = page.getByRole('button', { name: 'Open menu dialog' });
    await menuOpener.click();
    const menuDialog = page.getByRole('dialog', { name: 'Menu dialog' });
    await menuDialog.waitFor();
    const dialogMenuTrigger = menuDialog.getByRole('button', { name: 'Dialog actions' });
    await dialogMenuTrigger.click();
    const menuItem = menuDialog.getByRole('menuitem', { name: 'Refresh list' });
    await menuItem.waitFor();
    assert.equal(await isActive(menuItem), true, 'Opening a menu focuses its first item.');
    await page.keyboard.press('Escape');
    await menuItem.waitFor({ state: 'detached' });
    assert.equal(await menuDialog.count(), 1, 'The dialog stays open after Escape closed its menu.');
    assert.equal(await isActive(dialogMenuTrigger), true, 'Escape returns menu focus to the trigger.');
    await page.keyboard.press('Escape');
    await menuDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(menuOpener), true, 'The next Escape closes the dialog.');

    // Task-form tabs: arrows move and select, Home and End jump.
    const tabsSection = page.getByRole('region', { name: 'Task form tabs' });
    const generalTab = tabsSection.getByRole('tab', { name: 'General details' });
    const scheduleTab = tabsSection.getByRole('tab', { name: 'Schedule & rules' });
    const peopleTab = tabsSection.getByRole('tab', { name: 'People & files' });
    await generalTab.focus();
    await page.keyboard.press('ArrowRight');
    assert.equal(await scheduleTab.getAttribute('aria-selected'), 'true', 'ArrowRight selects the next tab.');
    assert.equal(await isActive(scheduleTab), true, 'ArrowRight moves focus to the next tab.');
    assert.equal(await generalTab.getAttribute('tabindex'), '-1', 'Unselected tabs leave the tab order.');
    await page.keyboard.press('End');
    assert.equal(await isActive(peopleTab), true, 'End moves focus to the last tab.');
    assert.equal(await peopleTab.getAttribute('aria-selected'), 'true', 'End selects the last tab.');
    await page.keyboard.press('ArrowLeft');
    assert.equal(await isActive(scheduleTab), true, 'ArrowLeft moves focus back.');
    await page.keyboard.press('Home');
    assert.equal(await isActive(generalTab), true, 'Home moves focus to the first tab.');
    assert.equal(await generalTab.getAttribute('aria-controls'), 'fk-general-panel', 'The tab controls its panel.');

    // A closed combobox opens on ArrowDown with the first option active.
    const fruit = page.locator('#fk-fruit');
    await fruit.focus();
    await page.locator('#fk-fruit-listbox').waitFor();
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('#fk-fruit-listbox').count(), 0, 'Escape closes the combobox list.');
    await page.keyboard.press('ArrowDown');
    await page.waitForFunction(() => document.getElementById('fk-fruit')?.getAttribute('aria-activedescendant')?.endsWith('-option-0') === true, null, { timeout: 5000 });
    assert.equal(await page.getByRole('option', { name: 'Apple' }).getAttribute('aria-selected'), 'true', 'ArrowDown from closed highlights the first option.');
    await page.keyboard.press('ArrowDown');
    await page.getByRole('option', { name: 'Apricot' }).waitFor();
    assert.equal(await page.getByRole('option', { name: 'Apricot' }).getAttribute('aria-selected'), 'true', 'ArrowDown moves the active option.');
    await page.keyboard.press('Home');
    assert.equal(await page.getByRole('option', { name: 'Apple' }).getAttribute('aria-selected'), 'true', 'Home highlights the first option.');
    await page.keyboard.press('End');
    assert.equal(await page.getByRole('option', { name: 'Cherry' }).getAttribute('aria-selected'), 'true', 'End highlights the last option.');
    await page.keyboard.press('Enter');
    assert.equal(await fruit.inputValue(), 'Cherry', 'Enter picks the active option.');
    assert.equal(await isActive(fruit), true, 'Focus stays on the combobox input after a pick.');

    // Picking a user keeps focus on the search input; removing the chip
    // with the keyboard returns focus to the input too.
    const peopleSection = page.getByRole('region', { name: 'People picker' });
    const peopleInput = peopleSection.getByLabel('Search people');
    await peopleInput.fill('Ben');
    await peopleSection.getByRole('option', { name: 'Ben Example' }).waitFor({ timeout: 10000 });
    // The debounced search refilters the list; pick only once Ada is gone.
    await peopleSection.getByRole('option', { name: 'Ada Example' }).waitFor({ state: 'detached', timeout: 10000 });
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    const removeBen = peopleSection.getByRole('button', { name: 'Remove Ben Example' });
    await removeBen.waitFor();
    assert.equal(await isActive(peopleInput), true, 'Picking a user returns focus to the search input.');
    await removeBen.focus();
    await page.keyboard.press('Enter');
    await removeBen.waitFor({ state: 'detached' });
    assert.equal(await isActive(peopleInput), true, 'Removing a chip returns focus to the search input.');

    // Picking a task in the multiple picker keeps focus on its input.
    const tasksSection = page.getByRole('region', { name: 'Task pickers' });
    const multipleInput = tasksSection.getByLabel('Search for tasks to wait on');
    await multipleInput.fill('venue');
    await tasksSection.getByRole('option', { name: /Book the venue/ }).waitFor({ timeout: 10000 });
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await tasksSection.getByRole('button', { name: 'Remove Book the venue' }).waitFor();
    assert.equal(await isActive(multipleInput), true, 'Picking a task in the multiple picker keeps focus on the input.');

    // Picking a task in the single picker replaces the input with a chip;
    // focus lands on the chip remove button.
    const singleInput = tasksSection.getByLabel('Search for a parent task');
    await singleInput.fill('report');
    await tasksSection.getByRole('option', { name: /File the report/ }).waitFor({ timeout: 10000 });
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    const removeParent = tasksSection.getByRole('button', { name: 'Remove File the report' });
    await removeParent.waitFor();
    assert.equal(await isActive(removeParent), true, 'Picking in the single picker moves focus to the new chip remove button.');

    // Inline rename: opening focuses the field, Escape cancels inside the
    // dialog and returns focus to the Rename button.
    const categoriesSection = page.getByRole('region', { name: 'Categories' });
    const settingsOpener = categoriesSection.getByRole('button', { name: 'Open board settings' });
    await settingsOpener.click();
    const settingsDialog = page.getByRole('dialog', { name: 'Board settings' });
    await settingsDialog.waitFor();
    const renameEvents = settingsDialog.getByRole('button', { name: 'Rename Events' });
    await renameEvents.click();
    const renameInput = settingsDialog.getByLabel('Category name');
    await renameInput.waitFor();
    assert.equal(await isActive(renameInput), true, 'Opening a rename field focuses it.');
    await renameInput.fill('Events and venues');
    await page.keyboard.press('Escape');
    await renameInput.waitFor({ state: 'detached' });
    assert.equal(await settingsDialog.count(), 1, 'Escape in a rename field does not close the dialog.');
    await waitActiveText(page, 'Rename Events');
    assert.equal(await isActive(renameEvents), true, 'Cancelling a rename returns focus to its Rename button.');

    // Adding a category: the focused Add button becomes disabled on
    // success, so focus moves to the stable name field instead.
    const newCategoryInput = settingsDialog.getByLabel('New task category');
    await newCategoryInput.fill('Outreach');
    await settingsDialog.getByRole('button', { name: 'Add category' }).click();
    await settingsDialog.locator('.pandat69-settings-name').filter({ hasText: 'Outreach' }).waitFor();
    assert.equal(await isActive(newCategoryInput), true, 'Focus stays on the category name field after adding.');
    await page.keyboard.press('Escape');
    await settingsDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(settingsOpener), true, 'Closing board settings returns focus to its opener.');

    // Statuses: the same rename and add patterns as categories, plus
    // archive leaving focus on its own button once it settles.
    const statesSection = page.getByRole('region', { name: 'Task states' });
    await statesSection.getByRole('button', { name: 'Open task states' }).click();
    const statesDialog = page.getByRole('dialog', { name: 'Task states dialog' });
    await statesDialog.waitFor();
    const editPending = statesDialog.getByRole('button', { name: 'Rename Pending' });
    await editPending.click();
    const stateRenameInput = statesDialog.getByLabel('Status name');
    await stateRenameInput.waitFor();
    assert.equal(await isActive(stateRenameInput), true, 'Opening a status rename focuses its field.');
    await page.keyboard.press('Escape');
    await stateRenameInput.waitFor({ state: 'detached' });
    assert.equal(await statesDialog.count(), 1, 'Escape in a state rename does not close the dialog.');
    await waitActiveText(page, 'Rename Pending');
    assert.equal(await isActive(editPending), true, 'Cancelling a status rename returns focus to its Rename button.');
    await statesDialog.getByRole('button', { name: 'Archive Blocked' }).click();
    const restoreBlocked = statesDialog.getByRole('button', { name: 'Restore Blocked' });
    await restoreBlocked.waitFor({ timeout: 10000 });
    await waitActiveText(page, 'Restore Blocked');
    assert.equal(await isActive(restoreBlocked), true, 'Archiving a state leaves focus on its toggle button.');
    const newStateInput = statesDialog.getByLabel('New status', { exact: true });
    await newStateInput.fill('In review');
    await statesDialog.getByRole('button', { name: 'Add status' }).click();
    await statesDialog.locator('.pandat69-settings-name').filter({ hasText: 'In review' }).waitFor({ timeout: 10000 });
    assert.equal(await isActive(newStateInput), true, 'Focus stays on the state name field after adding.');
    await page.keyboard.press('Escape');
    await statesDialog.waitFor({ state: 'detached' });

    // Work types: rename Escape cancels to the Rename button, and adding
    // keeps focus on the new type field.
    const workTypesSection = page.getByRole('region', { name: 'Work types' });
    await workTypesSection.getByRole('button', { name: 'Rename', exact: true }).first().click();
    const workTypeRenameInput = workTypesSection.getByRole('textbox', { name: 'Rename Research' });
    await workTypeRenameInput.waitFor();
    assert.equal(await isActive(workTypeRenameInput), true, 'Opening a work type rename focuses its field.');
    await page.keyboard.press('Escape');
    await workTypeRenameInput.waitFor({ state: 'detached' });
    await waitActiveText(page, 'Rename');
    const newWorkTypeInput = workTypesSection.getByLabel('New work type');
    await newWorkTypeInput.fill('Facilitation');
    await workTypesSection.getByRole('button', { name: 'Add type' }).click();
    await workTypesSection.locator('.pandat69-work-type-name strong').filter({ hasText: 'Facilitation' }).waitFor({ timeout: 10000 });
    assert.equal(await isActive(newWorkTypeInput), true, 'Focus stays on the work type field after adding.');

    // Inline category creation in the task form: focus into the new
    // field, Escape back to the trigger, then create and land back on
    // the trigger with the new category selected.
    const categoryCreateSection = page.getByRole('region', { name: 'New category in task form' });
    const newCategoryTrigger = categoryCreateSection.getByRole('button', { name: 'New category' });
    await newCategoryTrigger.click();
    const categoryNameInput = categoryCreateSection.getByLabel('New category name');
    await categoryNameInput.waitFor();
    // Every visible label names a control that is shown: while the name field
    // replaces the category select, the visible label goes with it.
    const labelsWithoutControl = () => categoryCreateSection.locator('label[for]').evaluateAll((labels) => labels.filter((label) => !document.getElementById(label.htmlFor)).map((label) => label.textContent.trim()));
    assert.deepEqual(await labelsWithoutControl(), [], 'No label in the task fields points at a control that is not shown.');
    assert.deepEqual(await categoryNameInput.evaluate((input) => [...input.labels].filter((label) => !label.classList.contains('pandat69-visually-hidden')).map((label) => label.textContent.trim())), ['New category name'], 'The new category field has a visible label.');
    assert.equal(await isActive(categoryNameInput), true, 'Opening inline category creation focuses the name field.');
    await page.keyboard.press('Escape');
    await categoryNameInput.waitFor({ state: 'detached' });
    assert.equal(await isActive(newCategoryTrigger), true, 'Escape returns focus to the New category trigger.');
    await newCategoryTrigger.click();
    await categoryCreateSection.getByLabel('New category name').fill('Outreach');
    await categoryCreateSection.getByRole('button', { name: 'Create category' }).click();
    await categoryCreateSection.getByRole('option', { name: 'Outreach' }).waitFor({ state: 'attached' });
    assert.equal(await categoryCreateSection.getByLabel('Category', { exact: true }).inputValue(), '2', 'The created category is selected.');
    assert.deepEqual(await labelsWithoutControl(), [], 'Back on the select, no label points at a control that is not shown.');
    assert.equal(await isActive(newCategoryTrigger), true, 'Creating a category returns focus to its trigger.');

    // Deleting a checklist row moves focus to the same control on the
    // neighbouring row, then to the previous row for the last row.
    const checklistSection = page.getByRole('region', { name: 'Checklist' });
    const deleteSend = checklistSection.getByRole('button', { name: 'Delete checklist item: Send test email', exact: true });
    await deleteSend.focus();
    await page.keyboard.press('Enter');
    await checklistSection.getByRole('checkbox', { name: 'Send test email', exact: true }).waitFor({ state: 'detached' });
    await waitActiveLabel(page, 'Delete checklist item: Schedule delivery');
    const deleteSchedule = checklistSection.getByRole('button', { name: 'Delete checklist item: Schedule delivery', exact: true });
    assert.equal(await isActive(deleteSchedule), true, 'Deleting a row focuses the next row delete button.');
    await deleteSchedule.focus();
    await page.keyboard.press('Enter');
    await checklistSection.getByRole('checkbox', { name: 'Schedule delivery', exact: true }).waitFor({ state: 'detached' });
    await waitActiveLabel(page, 'Delete checklist item: Check links');
    const deleteLinks = checklistSection.getByRole('button', { name: 'Delete checklist item: Check links', exact: true });
    assert.equal(await isActive(deleteLinks), true, 'Deleting the last row focuses the previous row delete button.');

    // Editing a checklist item: Escape cancels and returns focus; saving
    // returns focus to the row edit button.
    await checklistSection.getByRole('button', { name: 'Edit checklist item: Check links', exact: true }).click();
    const editInput = checklistSection.getByLabel('Checklist item text', { exact: true });
    await editInput.waitFor();
    assert.equal(await isActive(editInput), true, 'Opening the item editor focuses its field.');
    await editInput.fill('Check every link');
    await page.keyboard.press('Escape');
    await editInput.waitFor({ state: 'detached' });
    await waitActiveLabel(page, 'Edit checklist item: Check links');
    const editLinks = checklistSection.getByRole('button', { name: 'Edit checklist item: Check links', exact: true });
    assert.equal(await isActive(editLinks), true, 'Escape in the item editor returns focus to the row edit button.');
    await editLinks.click();
    const editInputAgain = checklistSection.getByLabel('Checklist item text', { exact: true });
    await editInputAgain.waitFor();
    await editInputAgain.fill('Check every link');
    await checklistSection.getByRole('button', { name: 'Save', exact: true }).click();
    await checklistSection.getByRole('checkbox', { name: 'Check every link', exact: true }).waitFor();
    await waitActiveLabel(page, 'Edit checklist item: Check every link');
    const editSaved = checklistSection.getByRole('button', { name: 'Edit checklist item: Check every link', exact: true });
    assert.equal(await isActive(editSaved), true, 'Saving an item returns focus to its row edit button.');

    // The working note editor takes focus when it opens and returns it to
    // the edit button after saving.
    const noteSection = page.getByRole('region', { name: 'Working note' });
    await noteSection.getByRole('button', { name: /Working note/ }).first().click();
    await noteSection.getByRole('button', { name: 'Add working note' }).waitFor({ timeout: 10000 });
    await noteSection.getByRole('button', { name: 'Add working note' }).click();
    const editor = noteSection.locator('[contenteditable="true"][aria-label="Working note"]');
    await editor.waitFor({ timeout: 15000 });
    // The editor loads on demand and takes focus on the frame after it appears.
    await waitActiveLabel(page, 'Working note');
    assert.equal(await isActive(editor), true, 'Opening the working note editor focuses it.');
    await noteSection.getByRole('button', { name: 'Save working note' }).click();
    await noteSection.getByText('Working note saved.').waitFor({ timeout: 10000 });
    await waitActiveText(page, 'Add working note');
    const editNote = noteSection.getByRole('button', { name: 'Add working note' });
    assert.equal(await isActive(editNote), true, 'Saving the working note returns focus to its edit button.');

    // Posting a comment returns focus to the composer; saving an inline
    // edit returns focus to that comment edit button.
    const commentsSection = page.getByRole('region', { name: 'Discussion' });
    const composer = commentsSection.getByLabel('Add a comment');
    await composer.fill('A new comment');
    await commentsSection.getByRole('button', { name: 'Post comment' }).click();
    await commentsSection.locator('.pandat69-comment-text').filter({ hasText: 'A new comment' }).waitFor({ timeout: 10000 });
    assert.equal(await isActive(composer), true, 'Posting a comment returns focus to the composer.');
    const editComment = commentsSection.getByRole('button', { name: 'Edit comment by Ada Example' }).first();
    await editComment.click();
    const editCommentField = commentsSection.getByRole('textbox', { name: 'Edit comment by Ada Example' });
    await editCommentField.waitFor();
    assert.equal(await isActive(editCommentField), true, 'Opening a comment edit focuses its field.');
    await editCommentField.fill('Edited comment');
    await commentsSection.getByRole('button', { name: 'Save', exact: true }).click();
    await commentsSection.locator('.pandat69-comment-text').filter({ hasText: 'Edited comment' }).waitFor({ timeout: 10000 });
    await page.waitForFunction(() => document.activeElement?.tagName === 'BUTTON' && document.activeElement?.getAttribute('aria-label') === 'Edit comment by Ada Example', null, { timeout: 10000 });
    assert.equal(await isActive(editComment), true, 'Saving a comment edit returns focus to its edit button.');

    // A popover that opened a dialog must not steal focus back when the
    // popover unmounts after the dialog has taken focus.
    const moveSection = page.getByRole('region', { name: 'Menu to dialog' });
    const moveTrigger = moveSection.getByRole('button', { name: 'Move options' });
    await moveTrigger.click();
    // The menu panel portals to the body, outside the section.
    await page.getByRole('menuitem', { name: 'Move task' }).click();
    const moveDialog = page.getByRole('dialog', { name: 'Move task' });
    await moveDialog.waitFor();
    await waitActive(page, 'fk-move-field');
    await page.waitForTimeout(400);
    assert.equal(await page.evaluate(() => document.activeElement?.id === 'fk-move-field'), true, 'The dialog keeps focus after its originating popover unmounts.');
    await page.keyboard.press('Escape');
    await moveDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(moveTrigger), true, 'Closing the dialog returns focus to the popover trigger.');

    // The synchronous menu item pattern also lands in the dialog field.
    const syncSection = page.getByRole('region', { name: 'Sync menu to dialog' });
    const syncTrigger = syncSection.getByRole('button', { name: 'Sync options' });
    await syncTrigger.click();
    await page.getByRole('menuitem', { name: 'Open sync dialog' }).click();
    const syncDialog = page.getByRole('dialog', { name: 'Sync move dialog' });
    await syncDialog.waitFor();
    await waitActive(page, 'fk-sync-field');
    await page.keyboard.press('Escape');
    await syncDialog.waitFor({ state: 'detached' });
    assert.equal(await isActive(syncTrigger), true, 'Closing the sync dialog returns focus to its menu trigger.');

    // Screenshots at the audit widths, in both appearances.
    const wide = await openPage(1280, 900);
    await wide.getByRole('button', { name: 'Open picker dialog' }).click();
    const wideDialog = wide.getByRole('dialog', { name: 'Picker dialog' });
    await wideDialog.waitFor();
    await wideDialog.getByLabel('Search people in dialog').fill('Ben');
    await wideDialog.getByRole('option', { name: 'Ben Example' }).waitFor({ timeout: 10000 });
    await shot(wide, 'focus-1280-light.png');
    await wide.keyboard.press('Escape');
    await wide.keyboard.press('Escape');
    await wide.close();

    const narrow = await openPage(360, 800);
    assert.equal(await narrow.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true, 'No horizontal overflow at 360 px.');
    await shot(narrow, 'focus-360-light.png');
    await narrow.close();

    for (const dark of [false, true]) {
        const phone = await openPage(390, 340, { dark });
        await phone.getByRole('button', { name: 'Open picker dialog' }).click();
        const phoneDialog = phone.getByRole('dialog', { name: 'Picker dialog' });
        await phoneDialog.waitFor();
        await shot(phone, `focus-390x340-${dark ? 'dark' : 'light'}.png`);
        await phone.close();
    }

    const mediumDark = await openPage(768, 900, { dark: true });
    await shot(mediumDark, 'focus-768-dark.png');
    await mediumDark.close();

    assert.deepEqual(errors, []);
    console.log('Focus and keyboard UI: dialog return and opener fallback, Escape inside suggestion lists, menus and rename fields, combobox arrows with aria-activedescendant, user and task picks, task-form tab arrows, category, state and work type managers, inline category creation, checklist delete and edit, working note open and save, comment post and edit, and the popover to dialog hand-off passed with real keyboard input.');
} finally {
    await browser.close();
    server.close();
    await fs.rm(output, { recursive: true, force: true });
}
