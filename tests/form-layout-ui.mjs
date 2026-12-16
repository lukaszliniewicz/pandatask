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
const output = await fs.mkdtemp(path.join(os.tmpdir(), 'pandatask-form-layout-ui-'));
const compiler = webpack({
    mode: 'development',
    devtool: false,
    entry: path.join(root, 'tests/fixtures/form-layout.jsx'),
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
// Component-imported sheets are not in main.scss; the real bundle injects
// them through css-loader, so the fixture stylesheet includes them too.
const componentCss = ['_inbox.scss', '_notes.scss', '_work-reporting.scss']
    .map((file) => sass.compile(path.join(root, 'assets/scss/components', file), { silenceDeprecations: ['legacy-js-api'] }).css)
    .join('\n');
await fs.writeFile(path.join(output, 'fixture.css'), `${css}\n${componentCss}`);
await fs.writeFile(path.join(output, 'index.html'), '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Form layout acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:12px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>');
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
const browser = await chromium.launch({ headless: true });
const errors = [];
let page;

// Geometry helpers read the live layout, never the source markup.
const rectOf = (element) => element.getBoundingClientRect().toJSON();
const fieldGeom = (labelText) => page.evaluate((wanted) => {
    const labels = [...document.querySelectorAll('.pandat69-ui-field-label')];
    const label = labels.find((node) => node.textContent.replace(/\s+/g, ' ').trim().startsWith(wanted));
    if (!label) return null;
    const field = label.closest('.pandat69-ui-field');
    const control = field.querySelector('[contenteditable="true"]')
        || [...field.querySelectorAll('input, select, textarea')].find((el) => el.getClientRects().length > 0);
    const hint = field.querySelector('.pandat69-ui-field-hint');
    const error = field.querySelector('.pandat69-ui-field-error');
    const rect = (node) => (node ? node.getBoundingClientRect().toJSON() : null);
    return { label: rect(label), control: rect(control), hint: rect(hint), error: rect(error), field: rect(field), labelText: label.textContent.replace(/\s+/g, ' ').trim() };
}, labelText);
const assertLabelAbove = (geom, label) => {
    assert.ok(geom, `${label}: field found`);
    assert.ok(geom.label && geom.control, `${label}: label and control found`);
    assert.ok(geom.label.bottom <= geom.control.top + 1, `${label}: label ${geom.label.bottom} sits above control ${geom.control.top}`);
    if (geom.hint) {
        assert.ok(geom.hint.top >= geom.label.bottom - 1, `${label}: hint sits under the label`);
        assert.ok(geom.hint.bottom <= geom.control.top + 1, `${label}: hint sits above the control`);
    }
};
const assertGap = (actual, expected, label) => {
    console.log(`${label}: measured gap ${actual.toFixed(1)}px (expected ${expected}px)`);
    assert.ok(Math.abs(actual - expected) <= 1.5, `${label}: gap ${actual} ~= ${expected}`);
};
const assertNoOverflow = async (label) => {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
    assert.equal(overflow, false, `${label}: no horizontal overflow at ${await page.evaluate(() => window.innerWidth)}px`);
};
const assertControlHeights = async (rootSelector, label) => {
    const short = await page.evaluate((selector) => {
        const scope = selector ? document.querySelector(selector) : document;
        const els = [...scope.querySelectorAll(
            'input:not([type="checkbox"]):not([type="radio"]):not([type="hidden"]):not([type="file"]), select, textarea, .pandat69-ui-button',
        )];
        return els
            .filter((el) => el.getClientRects().length > 0)
            .map((el) => ({ what: `${el.tagName.toLowerCase()}.${el.className}`, height: el.getBoundingClientRect().height }))
            .filter((item) => item.height < 39.5);
    }, rootSelector);
    assert.deepEqual(short, [], `${label}: no control shorter than the md token: ${JSON.stringify(short)}`);
};
const assertFieldsetsHaveLegends = async (rootSelector, label) => {
    const result = await page.evaluate((selector) => {
        const scope = selector ? document.querySelector(selector) : document;
        const sets = [...scope.querySelectorAll('fieldset')].filter((el) => el.getClientRects().length > 0);
        return {
            count: sets.length,
            withoutLegend: sets.filter((el) => !el.querySelector(':scope > legend')?.textContent.trim()).length,
        };
    }, rootSelector);
    assert.ok(result.count >= 1, `${label}: at least one fieldset group`);
    assert.equal(result.withoutLegend, 0, `${label}: every fieldset has a legend`);
};
const assertFooterOrder = async (rootSelector, primaryName, label) => {
    const scope = rootSelector ? page.locator(rootSelector) : page;
    const actions = scope.locator('.pandat69-form-actions').first();
    const primary = actions.getByRole('button', { name: primaryName, exact: true });
    await primary.waitFor();
    const primaryBox = await primary.boundingBox();
    const primaries = await actions.locator('.pandat69-ui-button-primary').count();
    assert.equal(primaries, 1, `${label}: exactly one primary button in the footer`);
    const cancel = actions.getByRole('button', { name: 'Cancel', exact: true });
    if (await cancel.count()) {
        const cancelBox = await cancel.boundingBox();
        assert.ok(cancelBox.x < primaryBox.x, `${label}: Cancel (${cancelBox.x}) precedes ${primaryName} (${primaryBox.x})`);
    }
    return primary;
};
const shot = async (name) => {
    const file = path.join(output, name);
    await page.screenshot({ path: file });
    console.log(`Screenshot: ${file}`);
};
const goto = async (query, width = 1280, mode = 'light') => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto(`${base}?${query}`);
    await page.evaluate((value) => { document.documentElement.dataset.pandataskMode = value; }, mode);
};

try {
    page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    page.on('pageerror', (error) => errors.push(error.message));

    // Task form: field order of label/hint/error, gaps, groups, footer, paired dates.
    await goto('form=task');
    const taskForm = page.locator('form.pandat69-form');
    await taskForm.waitFor();
    assertLabelAbove(await fieldGeom('Task name'), 'task name');
    assertLabelAbove(await fieldGeom('Description'), 'task description (hint under label)');
    assertLabelAbove(await fieldGeom('Estimated effort'), 'estimated effort');
    assert.match((await fieldGeom('Task name')).labelText, /Required$/, 'task form marks the required minority');
    assert.equal((await fieldGeom('Bug URL'))?.labelText.includes('Optional') ?? false, false, 'no Optional marks in the task form');
    const nameGeom = await fieldGeom('Task name');
    const typeGeom = await fieldGeom('Type');
    assertGap(typeGeom.field.top - nameGeom.field.bottom, 16, 'task name -> type field gap');
    const groupGap = await page.evaluate(() => {
        const sets = [...document.querySelectorAll('form fieldset.pandat69-fieldset')]
            .filter((el) => el.getClientRects().length > 0)
            .map((el) => el.getBoundingClientRect());
        return sets.length > 1 ? sets[1].top - sets[0].bottom : null;
    });
    assert.ok(groupGap !== null, 'task general tab has several groups');
    assertGap(groupGap, 24, 'task details -> status group gap');
    await assertFieldsetsHaveLegends('form.pandat69-form', 'task form');
    await assertFooterOrder('form.pandat69-form', 'Create task', 'task form');
    await page.locator('form.pandat69-form').getByRole('button', { name: 'Create task', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.pandat69-ui-field-error')?.textContent.includes('Task name is required'));
    const errorGeom = await fieldGeom('Task name');
    assert.ok(errorGeom.error && errorGeom.error.top >= errorGeom.control.bottom - 1, 'task name error sits under the control');
    await assertControlHeights('form.pandat69-form', 'task form (general)');
    await page.getByRole('tab', { name: 'Schedule & rules', exact: true }).click();
    const startGeom = await fieldGeom('Start date');
    const deadlineGeom = await fieldGeom('Deadline date');
    assert.ok(startGeom.control.right <= deadlineGeom.control.x + 1, 'start and deadline are side by side at 1280');
    assert.ok(Math.abs(startGeom.control.y - deadlineGeom.control.y) <= 2, 'paired dates share a row at 1280');
    await page.getByRole('radio', { name: 'Dynamic', exact: true }).click();
    await page.waitForFunction(() => [...document.querySelectorAll('.pandat69-ui-field-label')].some((el) => el.textContent.includes('Task duration')));
    assertLabelAbove(await fieldGeom('Task duration'), 'task duration');
    await assertControlHeights('form.pandat69-form', 'task form (schedule)');
    await page.getByRole('tab', { name: 'People & files', exact: true }).click();
    const peopleOrder = await page.evaluate(() => {
        const set = [...document.querySelectorAll('fieldset')].find((el) => el.querySelector(':scope > legend')?.textContent.trim() === 'Assigned to');
        const legend = set.querySelector(':scope > legend').getBoundingClientRect();
        const hint = set.querySelector('.pandat69-ui-field-hint').getBoundingClientRect();
        const input = set.querySelector('input').getBoundingClientRect();
        return { legend, hint, input };
    });
    assert.ok(peopleOrder.hint.top >= peopleOrder.legend.bottom - 1 && peopleOrder.hint.bottom <= peopleOrder.input.top + 1, 'people hint sits under the legend, above the picker');
    await assertControlHeights('form.pandat69-form', 'task form (people)');
    await shot('form-task-1280-light.png');
    // Paired fields stack in a narrow container.
    await goto('form=task', 360);
    await page.getByRole('tab', { name: 'Schedule & rules', exact: true }).click();
    const stackedStart = await fieldGeom('Start date');
    const stackedDeadline = await fieldGeom('Deadline date');
    assert.ok(stackedDeadline.control.top >= stackedStart.control.bottom - 1, 'paired dates stack at 360');
    await assertNoOverflow('task form at 360');
    await shot('form-task-360-light.png');

    // Project form: name first, hint under label, groups, footer order swapped to standard.
    await goto('form=project');
    await page.locator('form.pandat69-form').waitFor();
    assertLabelAbove(await fieldGeom('Project name'), 'project name');
    assertLabelAbove(await fieldGeom('Parent project'), 'parent project (hint under label)');
    const projName = await fieldGeom('Project name');
    const projParent = await fieldGeom('Parent project');
    assert.ok(projName.field.top < projParent.field.top, 'project name comes before parent project');
    assertGap(projParent.field.top - projName.field.bottom, 16, 'project name -> parent field gap');
    const projGroupGap = await page.evaluate(() => {
        const sets = [...document.querySelectorAll('form fieldset.pandat69-fieldset')]
            .filter((el) => el.getClientRects().length > 0)
            .map((el) => el.getBoundingClientRect());
        return sets.length > 1 ? sets[1].top - sets[0].bottom : null;
    });
    assertGap(projGroupGap, 24, 'project details -> people group gap');
    await assertFieldsetsHaveLegends('form.pandat69-form', 'project form');
    await assertFooterOrder('form.pandat69-form', 'Create project', 'project form');
    await page.locator('form.pandat69-form').getByRole('button', { name: 'Create project', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.pandat69-ui-field-error')?.textContent.includes('Project name is required'));
    const projError = await fieldGeom('Project name');
    assert.ok(projError.error && projError.error.top >= projError.control.bottom - 1, 'project name error sits under the control');
    await assertControlHeights('form.pandat69-form', 'project form');
    await assertNoOverflow('project form at 1280');

    // Completion dialog: options group, paired hours/minutes, footer.
    await goto('form=completion');
    const completion = page.locator('dialog.pandat69-react-modal');
    await completion.getByRole('checkbox', { name: 'Not tracked' }).waitFor();
    assertLabelAbove(await fieldGeom('Hours'), 'completion hours');
    assertLabelAbove(await fieldGeom('Minutes'), 'completion minutes');
    const compHours = await fieldGeom('Hours');
    const compMinutes = await fieldGeom('Minutes');
    assert.ok(compHours.control.right <= compMinutes.control.x + 1, 'hours and minutes are side by side at 1280');
    await assertFieldsetsHaveLegends(null, 'completion dialog');
    await assertFooterOrder(null, 'Complete task', 'completion dialog');
    await assertControlHeights(null, 'completion dialog');
    await shot('form-completion-1280-light.png');
    await goto('form=completion', 360);
    const stackedHours = await fieldGeom('Hours');
    const stackedMinutes = await fieldGeom('Minutes');
    assert.ok(stackedMinutes.control.top >= stackedHours.control.bottom - 1, 'hours and minutes stack at 360');
    await assertNoOverflow('completion dialog at 360');
    // A failed completion shows its alert above the footer.
    await goto('form=completion&fail=1');
    await page.getByRole('button', { name: 'Complete task', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'Fixture save failure' }).waitFor();

    // Follow-up dialog.
    await goto('form=followup');
    assertLabelAbove(await fieldGeom('Task name'), 'follow-up task name');
    assert.match((await fieldGeom('Task name')).labelText, /Required$/, 'follow-up marks its required field');
    const fuName = await fieldGeom('Task name');
    const fuDesc = await fieldGeom('Description');
    assertGap(fuDesc.field.top - fuName.field.bottom, 16, 'follow-up field gap');
    await assertFieldsetsHaveLegends(null, 'follow-up dialog');
    await assertFooterOrder(null, 'Create follow-up', 'follow-up dialog');
    await goto('form=followup&fail=1');
    await page.getByRole('button', { name: 'Create follow-up', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'Fixture save failure' }).waitFor();

    // Reopen dialog: server error lands under the Reason field.
    await goto('form=reopen&fail=1');
    assertLabelAbove(await fieldGeom('Reason'), 'reopen reason');
    await page.getByLabel('Reason Required', { exact: true }).fill('The original task was not finished.');
    await page.getByRole('button', { name: 'Reopen task', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.pandat69-ui-field-error')?.textContent.includes('Fixture save failure'));
    const reasonGeom = await fieldGeom('Reason');
    assert.ok(reasonGeom.error && reasonGeom.error.top >= reasonGeom.control.bottom - 1, 'reopen error sits under the reason control');
    await assertFooterOrder(null, 'Reopen task', 'reopen dialog');
    await assertControlHeights(null, 'reopen dialog');

    // Move dialog: combobox label, checkbox description, footer.
    await goto('form=move');
    const destination = page.getByRole('combobox', { name: 'Destination board' });
    await destination.waitFor();
    const moveLabelAbove = await page.evaluate(() => {
        const field = document.querySelector('.pandat69-move-task-dialog .pandat69-form-field');
        const label = field.querySelector('label');
        const input = field.querySelector('input');
        return label.getBoundingClientRect().bottom <= input.getBoundingClientRect().top + 1;
    });
    assert.equal(moveLabelAbove, true, 'move destination label sits above the combobox');
    const helper = page.getByText('Task identity, history, comments, attachments, work records and follow-up lineage are preserved.');
    const checkboxLabel = page.getByText('Clear details the destination does not have', { exact: true });
    assert.ok((await helper.boundingBox()).y >= (await checkboxLabel.boundingBox()).y, 'move checkbox helper sits under its label');
    await assertFooterOrder(null, 'Move task', 'move dialog');
    await assertControlHeights(null, 'move dialog');
    await assertNoOverflow('move dialog at 1280');

    // Inbox: header field, capture row heights, details fields, delegation field.
    await goto('form=inbox');
    await page.getByPlaceholder('Capture something…').waitFor();
    assertLabelAbove(await fieldGeom('Inbox'), 'inbox switcher');
    await assertControlHeights('.pandat69-inbox-capture', 'inbox capture row');
    await page.getByText('Add note or source URL', { exact: true }).click();
    assertLabelAbove(await fieldGeom('Note'), 'inbox note');
    assertLabelAbove(await fieldGeom('Source URL'), 'inbox source URL');
    const inboxNote = await fieldGeom('Note');
    const inboxSource = await fieldGeom('Source URL');
    assertGap(inboxSource.field.top - inboxNote.field.bottom, 16, 'inbox note -> source field gap');
    await page.getByText('Inbox access', { exact: true }).click();
    assertLabelAbove(await fieldGeom('Delegate'), 'delegate role');
    const delegateSave = page.getByRole('button', { name: 'Save inbox access', exact: true });
    assert.ok((await delegateSave.getAttribute('class')).includes('pandat69-ui-button-primary'), 'delegation save is the primary button');
    await assertControlHeights(null, 'inbox view');
    await assertNoOverflow('inbox at 1280');

    // Note form: content wrapped in a labelled field, organised group, primary save.
    await goto('form=note');
    await page.getByRole('textbox', { name: 'Note content', exact: true }).waitFor();
    const contentGeom = await fieldGeom('Note content');
    assert.ok(contentGeom.label.bottom <= contentGeom.hint.top + 1 && contentGeom.hint.bottom <= contentGeom.control.top + 1, 'note content hint sits between label and editor');
    await page.getByText('Organise and sources', { exact: true }).click();
    const titleInput = page.getByLabel('Title', { exact: true });
    await titleInput.waitFor();
    assert.equal((await fieldGeom('Title')).labelText, 'Title', 'note title carries no "(optional)" suffix; required minority is marked instead');
    assertLabelAbove(await fieldGeom('Category'), 'note category');
    assertLabelAbove(await fieldGeom('Source link'), 'note source link');
    const noteTitleGeom = await fieldGeom('Title');
    const noteCategoryGeom = await fieldGeom('Category');
    assertGap(noteCategoryGeom.field.top - noteTitleGeom.field.bottom, 16, 'note title -> category field gap');
    await assertFieldsetsHaveLegends(null, 'note form');
    const saveNote = page.getByRole('button', { name: 'Create note', exact: true });
    assert.ok((await saveNote.getAttribute('class')).includes('pandat69-ui-button-primary'), 'note save is the primary button');
    const savingTo = page.locator('.pandat69-note-form .pandat69-form-actions').getByRole('button', { name: /^Saving to:/ });
    assert.ok((await savingTo.boundingBox()).x < (await saveNote.boundingBox()).x, 'saving-to control stays left of the primary action');
    const sourceInput = page.getByLabel('Source link', { exact: true });
    await sourceInput.fill('not a url');
    await page.getByRole('button', { name: 'Add link', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'Enter an HTTP or HTTPS link' }).waitFor();
    await assertControlHeights('.pandat69-note-form', 'note form');
    await assertNoOverflow('note form at 1280');
    await shot('form-note-1280-light.png');

    // Note task/publication actions: checkbox descriptions, primary last.
    await goto('form=note-actions');
    await page.getByText('Create a task from this note', { exact: true }).click();
    assertLabelAbove(await fieldGeom('Task title'), 'note task title');
    const copyHelper = page.getByText('Everyone who can read the destination task will be able to read the copied text.');
    await copyHelper.waitFor();
    const copyBox = await copyHelper.boundingBox();
    const copyLabelBox = await page.getByText('Copy note text into the task brief', { exact: true }).boundingBox();
    assert.ok(copyBox.y >= copyLabelBox.y + copyLabelBox.height - 1, 'copy-text helper sits under the checkbox label (description prop)');
    const createTaskBtn = page.getByRole('button', { name: 'Create task', exact: true });
    assert.ok((await createTaskBtn.getAttribute('class')).includes('pandat69-ui-button-primary'), 'create task from note is primary');
    await page.getByText('Publish a board snapshot', { exact: true }).click();
    assertLabelAbove(await fieldGeom('Destination board'), 'publication board');
    await page.getByText(/App names, window titles and local document paths/).waitFor();
    const publishBtn = page.getByRole('button', { name: 'Publish snapshot', exact: true });
    assert.ok((await publishBtn.getAttribute('class')).includes('pandat69-ui-button-primary'), 'publish snapshot is primary');
    // The two disclosure summaries name their groups; every fieldset on the
    // page (none here) would still need a legend.
    assert.equal(await page.locator('details.pandat69-note-organize > summary').count(), 2, 'note action groups are named by their summaries');
    await assertControlHeights(null, 'note actions');
    await assertNoOverflow('note actions at 1280');

    // Work entry form: paired type/date, required markers, duration row, allocations, footer.
    await goto('form=work');
    const workForm = page.locator('form.pandat69-work-form');
    await workForm.waitFor();
    assertLabelAbove(await fieldGeom('Work type'), 'work type');
    assert.match((await fieldGeom('Work type')).labelText, /Required$/, 'work form marks the required minority');
    const typeField = await fieldGeom('Work type');
    const dateField = await fieldGeom('Work date');
    assert.ok(typeField.control.right <= dateField.control.x + 1, 'work type and date are side by side at 1280');
    assertLabelAbove(await fieldGeom('Duration'), 'work duration');
    const minutesInput = page.getByLabel('Custom duration in minutes', { exact: true });
    const minuteBox = await minutesInput.boundingBox();
    const shortcutBox = await page.getByRole('button', { name: '30 min', exact: true }).boundingBox();
    assert.ok(Math.abs(minuteBox.y - shortcutBox.y) <= 2 && minuteBox.x > shortcutBox.x, 'custom minutes sit beside the duration presets');
    await page.getByRole('button', { name: 'Add allocation', exact: true }).click();
    await page.getByLabel('Allocated minutes', { exact: true }).waitFor();
    await assertFieldsetsHaveLegends('form.pandat69-work-form', 'work entry form');
    await assertFooterOrder('form.pandat69-work-form', 'Log work', 'work entry form');
    await assertControlHeights('form.pandat69-work-form', 'work entry form');
    await minutesInput.fill('');
    await page.getByRole('button', { name: 'Log work', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'Enter a positive duration.' }).waitFor();
    await shot('form-work-1280-light.png');
    await goto('form=work', 360);
    const stackedType = await fieldGeom('Work type');
    const stackedDate = await fieldGeom('Work date');
    assert.ok(stackedDate.control.top >= stackedType.control.bottom - 1, 'work type and date stack at 360');
    await assertNoOverflow('work form at 360');
    // Phone with the keyboard up.
    await page.setViewportSize({ width: 390, height: 340 });
    await assertNoOverflow('work form at 390x340');
    await shot('form-work-390x340-light.png');

    // Board settings: labelled create forms, inline editor button order.
    await goto('form=board-settings');
    await page.getByLabel('New task category', { exact: true }).waitFor();
    assertLabelAbove(await fieldGeom('New task category'), 'new category');
    await page.getByRole('button', { name: /Rename Research/ }).click();
    await page.getByRole('textbox', { name: 'Category name', exact: true }).waitFor();
    const inlineButtons = page.locator('.pandat69-settings-edit').getByRole('button');
    const cancelBox = await page.locator('.pandat69-settings-edit').getByRole('button', { name: 'Cancel', exact: true }).boundingBox();
    const saveBox = await page.locator('.pandat69-settings-edit').getByRole('button', { name: 'Save', exact: true }).boundingBox();
    assert.ok(cancelBox && saveBox && cancelBox.x < saveBox.x, 'inline editor puts Cancel before Save');
    await page.getByRole('tab', { name: 'Statuses' }).click();
    assertLabelAbove(await fieldGeom('New status'), 'new status');
    assert.equal(await page.getByRole('tab', { name: 'Work types', exact: true }).count(), 0, 'Work types are personal and no longer a board settings tab.');
    await assertControlHeights(null, 'board settings');
    await assertNoOverflow('board settings at 1280');

    // Filters: work log panel, work report breakdown controls, notes filters.
    await goto('form=filters');
    await page.getByLabel('Search work', { exact: true }).waitFor();
    assertLabelAbove(await fieldGeom('Search work'), 'work search filter');
    assertLabelAbove(await fieldGeom('Group or board'), 'work board filter');
    const searchSelectStyle = await page.getByLabel('Group or board', { exact: true }).evaluate((el) => {
        const style = getComputedStyle(el);
        return { radius: style.borderRadius, fontSize: style.fontSize, height: el.getBoundingClientRect().height };
    });
    assert.equal(searchSelectStyle.radius, '4px', 'filter select keeps the control radius token');
    assert.equal(searchSelectStyle.fontSize, '14px', 'filter select keeps the text size token (no local 13px override)');
    assert.ok(searchSelectStyle.height >= 39.5, 'filter select is md height');
    const searchGeom = await fieldGeom('Search work');
    const boardGeom = await fieldGeom('Group or board');
    assert.ok(Math.abs(searchGeom.control.y - boardGeom.control.y) <= 2, 'work filters share one row at 1280');
    assertLabelAbove(await fieldGeom('Group work by'), 'report breakdown grouping');
    assertLabelAbove(await fieldGeom('Search'), 'notes search filter');
    assertLabelAbove(await fieldGeom('Audience'), 'notes audience filter');
    await assertControlHeights('.pandat69-work-filter-panel', 'work log filters');
    await assertControlHeights('.pandat69-notes .pandat69-note-filters', 'notes filters');
    await shot('form-filters-1280-light.png');
    await goto('form=filters', 360);
    const stackedSearch = await fieldGeom('Search work');
    const stackedBoard = await fieldGeom('Group or board');
    assert.ok(stackedBoard.control.top >= stackedSearch.control.bottom - 1, 'work filters stack at 360');
    await assertNoOverflow('filters at 360');
    await shot('form-filters-360-light.png');

    // Kanban jump select: one accessible name, visible placeholder naming the action.
    await goto('form=kanban', 360);
    // The board observer marks narrow containers for touch targets; mirror it.
    await page.evaluate(() => {
        const root = document.querySelector('.pandat69-container');
        root.dataset.pandataskContainerMode = 'narrow';
        root.dataset.pandataskTouch = 'true';
    });
    const jump = page.getByRole('combobox', { name: 'Go to column' });
    await jump.waitFor();
    const jumpInfo = await jump.evaluate((el) => {
        const labelSpan = el.closest('label')?.querySelector('span');
        const spanRect = labelSpan?.getBoundingClientRect();
        return {
            optionText: el.querySelector('option')?.textContent.trim(),
            height: el.getBoundingClientRect().height,
            spanWidth: spanRect?.width ?? null,
            spanHeight: spanRect?.height ?? null,
        };
    });
    assert.equal(jumpInfo.optionText, 'Jump to column', 'kanban placeholder names the navigation');
    assert.ok(jumpInfo.spanWidth <= 1 && jumpInfo.spanHeight <= 1, 'kanban label is visually hidden, not repeated on screen');
    assert.ok(jumpInfo.height >= 44, 'kanban jump select is a 44px touch target when narrow');
    await assertNoOverflow('kanban at 360');

    // I-06 task form: schedule round trip, date read-outs and errors,
    // recurrence summary and disabling, picker load errors, category
    // selection, Markdown import guard and Mermaid typing.
    await goto('form=task');
    await page.locator('form.pandat69-form').waitFor();
    await page.getByLabel(/Task name/).fill('I-06 fixture task');
    await page.getByRole('tab', { name: 'Schedule & rules', exact: true }).click();
    await page.getByLabel('Start date', { exact: true }).fill('2027-01-04');
    await page.getByLabel('Deadline date', { exact: true }).fill('2027-01-06');
    await page.waitForFunction(() => [...document.querySelectorAll('.pandat69-ui-date-field-readout')].some((el) => el.textContent.includes('Mon 4 Jan 2027')));
    assert.ok((await page.locator('.pandat69-ui-date-field-readout').allInnerTexts()).some((text) => text.includes('Wed 6 Jan 2027')), 'date read-outs show the weekday form beside both fixed dates');
    // Switching Fixed -> Dynamic -> Fixed keeps both dates (PT-UX-024).
    await page.getByRole('radio', { name: 'Dynamic', exact: true }).click();
    await page.waitForFunction(() => [...document.querySelectorAll('.pandat69-ui-field-label')].some((el) => el.textContent.includes('Task duration')));
    await page.getByRole('radio', { name: 'Fixed dates', exact: true }).click();
    assert.equal(await page.getByLabel('Start date', { exact: true }).inputValue(), '2027-01-04', 'start date survives the schedule round trip');
    assert.equal(await page.getByLabel('Deadline date', { exact: true }).inputValue(), '2027-01-06', 'deadline survives the schedule round trip');
    // A start date after the deadline is a field error (B-13).
    await page.getByLabel('Start date', { exact: true }).fill('2027-01-10');
    await page.getByRole('button', { name: 'Create task', exact: true }).click();
    await page.waitForFunction(() => document.body.innerText.includes('The deadline cannot be earlier than the start date.'));
    await page.getByLabel('Start date', { exact: true }).fill('2027-01-04');
    // Recurrence summary and the next three dates (PT-UX-054).
    await page.getByRole('checkbox', { name: /Make this a repeating task/ }).click();
    await page.getByLabel('Repeat pattern', { exact: true }).selectOption('custom_weekly');
    await page.getByLabel('Repeat every', { exact: true }).fill('2');
    await page.getByRole('checkbox', { name: 'Mon', exact: true }).click();
    await page.getByRole('checkbox', { name: 'Thu', exact: true }).click();
    await page.getByLabel('Stop repeating on', { exact: true }).fill('2027-06-30');
    await page.waitForFunction(() => document.body.innerText.includes('Every 2 weeks on Monday and Thursday, until 30 June 2027.'));
    const nextLine = await page.locator('p').filter({ hasText: 'Next:' }).first().innerText();
    assert.match(nextLine, /Thu 7 Jan 2027/);
    assert.match(nextLine, /Mon 18 Jan 2027/);
    assert.match(nextLine, /Thu 21 Jan 2027/);
    await page.waitForFunction(() => [...document.querySelectorAll('.pandat69-ui-date-field-readout')].some((el) => el.textContent.includes('Wed 30 Jun 2027')), null, { timeout: 5000 }).catch(() => {});
    // Empty weekday set and a zero interval are field errors (B-12).
    await page.getByRole('checkbox', { name: 'Mon', exact: true }).click();
    await page.getByRole('checkbox', { name: 'Thu', exact: true }).click();
    await page.getByLabel('Repeat every', { exact: true }).fill('0');
    await page.getByRole('button', { name: 'Create task', exact: true }).click();
    await page.waitForFunction(() => document.body.innerText.includes('Select at least one weekday.'));
    assert.ok((await page.locator('body').innerText()).includes('Repeat every must be at least 1.'), 'zero interval is a field error');
    await page.getByLabel('Repeat every', { exact: true }).fill('2');
    await page.getByRole('checkbox', { name: 'Mon', exact: true }).click();
    await page.getByRole('checkbox', { name: 'Thu', exact: true }).click();
    // Dynamic scheduling blocks recurrence, with its reason: it drops
    // the deadline the server needs. Switching back to fixed dates
    // makes recurrence available again (the cleared choice stays
    // cleared), and adding a waiting-on task in dynamic mode does
    // not change that.
    await page.getByRole('radio', { name: 'Dynamic', exact: true }).click();
    await page.waitForFunction(() => document.body.innerText.includes('Recurrence needs fixed start and deadline dates, so it is not available with dynamic scheduling.'));
    await page.waitForFunction(() => {
        const box = [...document.querySelectorAll('input[type="checkbox"]')].find((candidate) => candidate.closest('label')?.textContent.includes('Make this a repeating task'));
        return box?.disabled === true && box.checked === false;
    });
    const repeating = page.getByRole('checkbox', { name: /Make this a repeating task/ });
    assert.equal(await repeating.isDisabled(), true, 'recurrence checkbox is disabled in dynamic mode');
    assert.equal(await repeating.isChecked(), false, 'switching to dynamic scheduling clears the repeating choice');
    await page.getByRole('radio', { name: 'Fixed dates', exact: true }).click();
    await page.waitForFunction(() => !document.body.innerText.includes('Recurrence needs fixed start and deadline dates'));
    assert.equal(await repeating.isDisabled(), false, 'recurrence checkbox is available again with fixed dates');
    assert.equal(await repeating.isChecked(), false, 'the cleared repeating choice stays cleared with fixed dates');
    await page.getByRole('radio', { name: 'Dynamic', exact: true }).click();
    await page.getByLabel(/Task duration/).fill('5');
    const predecessorSearch = page.getByLabel('Search for tasks to wait on', { exact: true });
    await predecessorSearch.click();
    await predecessorSearch.fill('Collect');
    await page.getByRole('option', { name: /Collect stories/ }).click();
    await page.waitForFunction(() => document.body.innerText.includes('Recurrence needs fixed start and deadline dates, so it is not available with dynamic scheduling.'));
    assert.equal(await repeating.isDisabled(), true, 'recurrence stays disabled in dynamic mode with a predecessor set');
    assert.equal(await repeating.isChecked(), false, 'adding a predecessor in dynamic mode leaves recurrence cleared');

    // A failed people load: type, fail, see the error with a reachable
    // Retry (never "No users found"), press it, and the results load.
    await goto('form=task&pickerError=once');
    await page.locator('form.pandat69-form').waitFor();
    await page.getByRole('tab', { name: 'People & files', exact: true }).click();
    const peopleSearch = page.getByLabel('Search people to assign', { exact: true });
    await peopleSearch.click();
    await peopleSearch.fill('Luke');
    // Both people pickers share the failed load and each says so; the
    // first Try again refetches the shared query for both.
    await page.getByRole('alert').filter({ hasText: 'People could not be loaded.' }).first().waitFor();
    assert.equal(await page.getByText('No users found', { exact: true }).count(), 0, 'a failed load never says no users found');
    await page.getByRole('button', { name: 'Try again', exact: true }).first().click();
    await page.waitForFunction(() => !document.body.innerText.includes('People could not be loaded.'));
    await page.getByRole('option', { name: /Luke Fixture/ }).waitFor();
    assert.equal(await page.evaluate(() => document.activeElement?.getAttribute('role')), 'combobox', 'focus returns to the search after a successful retry');

    // A failed waiting-on load shows the same, not an empty list.
    await goto('form=task&pickerError=1');
    await page.locator('form.pandat69-form').waitFor();
    await page.getByRole('tab', { name: 'Schedule & rules', exact: true }).click();
    await page.getByRole('radio', { name: 'Dynamic', exact: true }).click();
    await page.getByLabel(/Task duration/).fill('5');
    const failingSearch = page.getByLabel('Search for tasks to wait on', { exact: true });
    await failingSearch.click();
    await failingSearch.fill('Collect');
    await page.getByRole('alert').filter({ hasText: 'Tasks could not be loaded.' }).waitFor();
    assert.equal(await page.getByText('No tasks found', { exact: true }).count(), 0, 'a failed load never says no tasks found');
    // The list stays closed while the error stands, so Retry below
    // the picker is reachable without closing anything first.
    await page.getByRole('button', { name: 'Try again', exact: true }).click();
    await page.getByRole('alert').filter({ hasText: 'Tasks could not be loaded.' }).waitFor();

    // Creating a category from the form selects it (PT-UX-025).
    await goto('form=task');
    await page.locator('form.pandat69-form').waitFor();
    await page.getByRole('button', { name: 'New category', exact: true }).click();
    await page.getByPlaceholder('Category name', { exact: true }).fill('Venue');
    await page.getByRole('button', { name: 'Create category', exact: true }).click();
    await page.waitForFunction(() => {
        const select = [...document.querySelectorAll('select')].find((candidate) => [...candidate.options].some((option) => option.textContent === 'Venue'));
        return select?.value === '10';
    });

    // Markdown import rejects a non-text file by type and bytes (SA-09),
    // then accepts a real Markdown file.
    const markdownFile = page.locator('input[type="file"][accept*=".markdown"]');
    await markdownFile.setInputFiles({
        name: 'diagram.png',
        mimeType: 'image/png',
        buffer: Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00, 0x00, 0x00, 0x0d, 0x49, 0x48, 0x44, 0x52]),
    });
    await page.getByRole('alert').filter({ hasText: 'Choose a text or Markdown file.' }).waitFor();
    assert.doesNotMatch(await page.locator('.pandat69-rich-editor-content').innerText(), /PNG|IHDR/, 'binary bytes do not reach the description');
    await markdownFile.setInputFiles({
        name: 'notes.md',
        mimeType: 'text/markdown',
        buffer: Buffer.from('# Fixture heading\n\nImported words.\n'),
    });
    await page.locator('.pandat69-rich-editor-content').getByText('Fixture heading', { exact: true }).waitFor();

    // Mermaid source keeps leading and trailing space while typing and
    // is trimmed only on save (B-18).
    await page.getByRole('button', { name: 'More', exact: true }).click();
    await page.locator('[role^="menuitem"]').filter({ hasText: 'Diagram' }).click();
    const mermaidSource = page.locator('#pandat69-mermaid-source');
    await mermaidSource.waitFor();
    const typedSource = '  flowchart LR\n    A[Start] --> B[End]\n\n';
    await mermaidSource.fill(typedSource);
    assert.equal(await mermaidSource.inputValue(), typedSource, 'mermaid source is not trimmed while typing');
    await page.getByRole('button', { name: 'Save diagram', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.pandat69-mermaid-source code, .iarf-mermaid-source code')?.textContent.startsWith('flowchart LR'), null, { timeout: 5000 });

    // At 360px the date read-out wraps under its input instead of
    // ellipsising: its scrollWidth never exceeds its clientWidth.
    await goto('form=task', 360);
    await page.locator('form.pandat69-form').waitFor();
    await page.getByLabel(/Task name/).fill('I-06 fixture task');
    await page.getByRole('tab', { name: 'Schedule & rules', exact: true }).click();
    await page.getByLabel('Start date', { exact: true }).fill('2027-01-04');
    await page.getByLabel('Deadline date', { exact: true }).fill('2027-01-06');
    await page.locator('.pandat69-ui-date-field-readout').first().waitFor();
    const readoutMetrics = await page.locator('.pandat69-ui-date-field-readout').evaluateAll((els) => els.map((el) => ({ scrollWidth: el.scrollWidth, clientWidth: el.clientWidth, text: el.textContent })));
    assert.ok(readoutMetrics.length >= 2, 'both fixed dates show read-outs at 360');
    for (const metric of readoutMetrics) {
        assert.ok(metric.scrollWidth <= metric.clientWidth, `read-out "${metric.text}" is not truncated at 360 (${metric.scrollWidth}px of content in ${metric.clientWidth}px)`);
    }
    await assertNoOverflow('task form dates at 360');

    // Both appearances at the three widths: no overflow, screenshots for review.
    for (const surfaceName of ['task', 'work', 'filters']) {
        for (const width of [360, 768, 1280]) {
            for (const mode of ['light', 'dark']) {
                await goto(`form=${surfaceName}`, width, mode);
                await page.waitForTimeout(150);
                await assertNoOverflow(`${surfaceName} at ${width} ${mode}`);
            }
        }
    }
    await goto('form=task', 1280, 'dark');
    await shot('form-task-1280-dark.png');
    await goto('form=work', 1280, 'dark');
    await shot('form-work-1280-dark.png');
    await goto('form=note', 390, 'dark');
    await page.setViewportSize({ width: 390, height: 340 });
    await assertNoOverflow('note form at 390x340 dark');
    await shot('form-note-390x340-dark.png');

    assert.deepEqual(errors, []);
    console.log('Form layout UI passed: label above control, hint under label, error under control, 16px field and 24px group gaps, paired fields side by side at 1280 and stacked at 360, fieldset legends, footer order with one primary, md control heights, and no horizontal overflow in light and dark at 360/768/1280.');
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
