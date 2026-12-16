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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-details-ui-' ) );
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
	}, { test: /\.scss$/, type: 'asset/source' }, {test: /node_modules[\\/]mermaid[\\/]dist[\\/]/, parser: { dynamicImportMode: 'eager' }} ] },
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
await fs.writeFile( path.join( output, 'index.html' ), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask task details acceptance</title><link rel="stylesheet" href="fixture.css"><style>:where(a[href],button,input,select,textarea,summary,[tabindex]):focus-visible{outline:3px solid #0b5cab;box-shadow:0 0 0 2px #fff}body{margin:0;background:#f4f5f7;padding:24px;font-family:system-ui}.pandat69-container{max-width:1000px;margin:auto;padding:24px;display:block}.fixture-layout{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr);gap:24px}h1{font-size:24px}.pandat69-kanban-card{margin:0}@media(max-width:640px){body{padding:8px}.pandat69-container{padding:14px}.fixture-layout{grid-template-columns:minmax(0,1fr)}}</style><div id="root"></div><script src="fixture.js"></script></html>` );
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
const page = await browser.newPage({viewport: {width: 1200, height: 1000}});
const errors = [];
page.on('pageerror', error => errors.push(error.message));
const time = () => page.locator('.pandat69-task-time-card > .pandat69-ui-disclosure-heading .pandat69-ui-disclosure-trigger');
try {
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.waitForFunction(() => document.querySelector('.pandat69-time-summary')?.textContent.includes('2 h'));
    assert.match(await time().textContent(), /2 h.*logged so far.*Estimated 2 h/);
    assert.equal(await page.getByText('Your itemised time', {exact: true}).isVisible(), false);
    const positions = await page.evaluate(() => ['.pandat69-detail-description-box', '.pandat69-checklist', '.pandat69-task-time-card'].map(selector => document.querySelector(selector).getBoundingClientRect().top));
    assert.ok(positions[0] < positions[1] && positions[1] < positions[2]);
    await page.screenshot({path: path.join(output, 'desktop.png'), fullPage: true});
    await time().focus();
    await page.keyboard.press('Enter');
    await page.getByText('Full time breakdown', {exact: true}).click();
    assert.equal(await page.getByText('Your itemised time', {exact: true}).isVisible(), true);
    await page.screenshot({path: path.join(output, 'time-expanded.png'), fullPage: true});
    await page.getByRole('button', {name: 'Add time', exact: true}).click();
    await page.getByRole('button', {name: 'Log work', exact: true}).waitFor();
    await page.getByRole('button', {name: 'Cancel logging', exact: true}).click();
    await page.getByRole('button', {name: 'Edit Drafting the newsletter', exact: true}).click();
    await page.getByRole('button', {name: 'Save work entry', exact: true}).waitFor();
    await page.getByRole('button', {name: 'Cancel editing', exact: true}).click();
    await time().click();
    await page.getByRole('button', { name: 'Working note Only me', exact: true }).click();
    await page.getByRole('button', {name: 'Edit working note', exact: true}).click();
    const editor = page.getByRole('textbox', {name: 'Working note', exact: true});
    await editor.fill('Useful private working context.');
    await page.getByRole('checkbox', {name: 'Assignees', exact: true}).check();
    await page.screenshot({path: path.join(output, 'note-editor.png'), fullPage: true});
    await page.setViewportSize({width: 390, height: 844});
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    await page.screenshot({path: path.join(output, 'note-editor-mobile.png'), fullPage: true});
    await page.setViewportSize({width: 1200, height: 1000});
    await page.getByRole('button', {name: 'Save working note', exact: true}).click();
    await page.getByText('Working note saved.', {exact: true}).waitFor();
    assert.equal(await page.evaluate(() => window.detailFixture.note().share_with_assignees), true);
    assert.match(await page.locator('.pandat69-detail-description-box').textContent(), /Share the next gathering/);
    await page.getByRole('button', {name: 'Edit working note', exact: true}).click();
    await editor.fill('Keep this draft through the conflict');
    await page.evaluate(() => window.detailFixture.externalEdit());
    await page.getByRole('button', {name: 'Save working note', exact: true}).click();
    await page.getByRole('alert').waitFor();
    assert.match(await editor.textContent(), /Keep this draft/);
    assert.equal(await page.getByRole('button', {name: 'Save working note', exact: true}).isDisabled(), true);
    await page.getByRole('button', {name: 'Load latest saved note', exact: true}).click();
    // Loading the latest must ask before it replaces the draft (B-09):
    // cancelling the confirmation keeps the draft and the conflict.
    await page.locator('.pandat69-ui-confirm-dialog').waitFor();
    await page.locator('[data-confirm-cancel]').click();
    assert.match(await editor.textContent(), /Keep this draft through the conflict/);
    assert.equal(await page.getByRole('button', {name: 'Save working note', exact: true}).isDisabled(), true);
    await page.getByRole('button', {name: 'Load latest saved note', exact: true}).click();
    await page.locator('[data-confirm-primary]').click();
    await page.waitForFunction(() => document.querySelector('[aria-label="Working note"]')?.textContent.includes('A newer saved note'));
    await page.getByRole('button', {name: 'Cancel', exact: true}).click();
    // A permission change noticed on window focus explains itself and
    // keeps the draft readable instead of emptying the editor (B-09).
    await page.getByRole('button', {name: 'Edit working note', exact: true}).click();
    await editor.fill('Draft that must survive a permission change');
    await page.evaluate(() => window.detailFixture.revokeCanEdit());
    await page.getByText(/permission to edit this working note has changed/).waitFor();
    assert.match(await editor.textContent(), /Draft that must survive a permission change/);
    assert.equal(await page.getByRole('button', {name: 'Save working note', exact: true}).isDisabled(), true);
    await page.getByRole('button', {name: 'Cancel', exact: true}).click();
    await page.evaluate(() => window.detailFixture.revoke());
    await page.waitForFunction(() => !document.querySelector('.pandat69-private-note'));
    // A denial noticed on focus while a draft is open keeps the draft
    // visible read-only with the notice, never silently discarded (B-09).
    await page.evaluate(() => window.detailFixture.allowAgain());
    await page.getByRole('button', {name: 'Working note Visible to assignees', exact: true}).waitFor();
    await page.getByRole('button', {name: 'Working note Visible to assignees', exact: true}).click();
    await page.getByRole('button', {name: 'Edit working note', exact: true}).waitFor();
    await page.getByRole('button', {name: 'Edit working note', exact: true}).click();
    await editor.fill('Draft kept after access loss');
    await page.evaluate(() => window.detailFixture.revoke());
    await page.getByText(/access to this working note changed while you were editing/).waitFor();
    assert.match(await page.locator('.pandat69-private-note').textContent(), /Draft kept after access loss/);

    for (const [mode, expected] of [['completed', /2 h 30 min.*recorded.*15 min after completion/], ['multi', /4 h.*recorded/], ['untracked', /0 s.*Your time not tracked/]]) {
        await page.goto(url + '/?mode=' + mode);
        await page.waitForFunction(() => !document.querySelector('.pandat69-time-summary')?.textContent.includes('Loading'));
        await time().waitFor();
        await page.waitForFunction(() => document.querySelector('.pandat69-time-summary')?.textContent.includes('recorded'));
        assert.match(await time().textContent(), expected);
        await time().click();
        await page.getByText('Full time breakdown', {exact: true}).click();
    assert.equal(await page.getByText('Your itemised time', {exact: true}).isVisible(), true);
        if (mode === 'completed') {
            assert.equal(await page.getByText('Unitemised portion of your actual', {exact: true}).isVisible(), true);
            await page.getByRole('button', {name: '#80 · Publish the next issue', exact: true}).waitFor();
            await time().click();
            await page.setViewportSize({width: 390, height: 844});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
            await page.screenshot({path: path.join(output, 'mobile.png'), fullPage: true});
            await page.setViewportSize({width: 1200, height: 1000});
        }
    }
    await page.goto(url + '/?mode=recurrence');
    const recurrence = page.getByRole('button', {name: 'Repeating task', exact: true});
    await recurrence.click();
    await page.getByRole('button', {name: 'Open latest occurrence', exact: true}).waitFor();
    assert.equal(await recurrence.getAttribute('aria-expanded'), 'true');
    await page.goto(url + '/?mode=readonly');
    await page.getByRole('button', { name: 'Working note Visible to assignees', exact: true }).click();
    await page.getByText('Shared with you for reading.', {exact: false}).waitFor();
    assert.equal(await page.getByRole('button', {name: 'Edit working note', exact: true}).count(), 0);
    await page.goto(url + '/?mode=forbidden');
    await time().waitFor();
    assert.equal(await page.locator('.pandat69-private-note').count(), 0);
    await page.goto(url + '/?mode=simple');
    await time().waitFor();
    assert.equal(await page.getByText('No subtasks.', {exact: true}).count(), 0);
    await page.goto(url + '/?mode=work-disabled');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    assert.equal(await time().count(), 0);
    assert.equal(await page.getByRole('button', {name: 'Reopen', exact: true}).isVisible(), true, 'Reopen stays in the header actions even with the work log off (I-07)');

    // A failed Complete from the detail menu shows the save failure
    // toast instead of failing silently.
    await page.goto(url + '/?mode=complete-fails');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.getByRole('button', {name: 'Task actions for Prepare the community newsletter', exact: true}).click();
    await page.getByRole('menuitem', {name: 'Complete', exact: true}).click();
    // The visible toast carries the message; the same text also sits in
    // the persistent visually hidden announcer, so an unscoped getByText
    // resolves to both (I-01).
    await page.locator('.pandat69-ui-toast').filter({hasText: 'The completion could not be saved. Please try again.'}).waitFor({timeout: 10000});
    for (const width of [1440, 400, 360]) {
        await page.setViewportSize({width, height: 844});
        await page.goto(url + '/?mode=long');
        await page.getByRole('heading', {name: 'Context and purpose', level: 4}).waitFor();
        const headingSizes = await page.evaluate(() => ['.pandat69-detail-title-line h2', '.pandat69-description-content h4'].map(selector => parseFloat(getComputedStyle(document.querySelector(selector)).fontSize)));
        assert.ok(headingSizes[0] > headingSizes[1], 'Task title remains the strongest heading');
        await page.getByRole('button', {name: 'Checklist', exact: true}).click();
        const layout = await page.evaluate(() => {
            const rect = selector => {
                const element = document.querySelector(selector);
                return element ? element.getBoundingClientRect().toJSON() : {top: 0, bottom: 0, width: 0, height: 0};
            };
            return {close: rect('.pandat69-modal-close'), header: rect('.pandat69-modal-header'), body: rect('.pandat69-modal-body'), text: rect('.pandat69-checklist-text'), actions: rect('.pandat69-checklist-actions'), edit: rect('.pandat69-detail-title-line button.pandat69-kebab-btn') || rect('.pandat69-task-detail-view button.pandat69-kebab-btn')};
        });
        assert.ok(layout.close.top >= 0 && layout.close.bottom <= layout.body.top, 'Close stays in the header after a section jump');
        assert.ok(layout.edit.width >= 24 && layout.edit.height >= 24, 'The task actions control has a usable hit area');
        if (width < 600) {
            assert.ok(layout.text.width >= width * .55, 'Checklist text gets most of the phone width');
            assert.ok(layout.actions.top >= layout.text.bottom, 'Maintenance controls sit below the text');
        }
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
        await page.screenshot({path: path.join(output, `long-checklist-${width}.png`), fullPage: true});
    }
    await page.goto(url + '/?mode=board');
    await page.getByRole('combobox', {name: 'Board view'}).waitFor();
    const title = await page.locator('.pandat69-compact-title').evaluate(element => ({width: element.getBoundingClientRect().width, whiteSpace: getComputedStyle(element).whiteSpace}));
    assert.ok(title.width >= 200 && title.whiteSpace === 'normal', 'Mobile compact titles are wide and wrap');
    await page.getByRole('combobox', {name: 'Board view'}).selectOption('calendar');
    assert.deepEqual(await page.locator('.pandat69-month-calendar-header > div').allTextContents(), ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']);
    assert.equal(await page.getByText('No tasks this month', {exact: true}).isVisible(), true, 'An empty month says so above its grid (I-13a)');
    assert.equal(await page.locator('.pandat69-month-day-number').first().textContent(), '26', 'A month starting Sunday begins its visible grid on Monday 26 October');
    await page.setViewportSize({width: 1440, height: 900});
    assert.equal(await page.getByRole('combobox', {name: 'Board view'}).isVisible(), false, 'Phone selector stays hidden despite the legacy select reset');
    assert.equal(await page.getByRole('radiogroup', {name: 'Board view'}).getByRole('radio', {name: 'Kanban', exact: true}).isVisible(), true);
    await page.getByRole('radiogroup', {name: 'Board view'}).getByRole('radio', {name: 'Compact', exact: true}).click();
    const longTitle = await page.locator('.pandat69-compact-title').evaluate(element => {
        const label = element.querySelector('span');
        return {title: element.getAttribute('title'), overflow: getComputedStyle(label).textOverflow, clipped: label.scrollWidth > label.clientWidth};
    });
    assert.equal(longTitle.overflow, 'ellipsis', 'A cut compact title ends in an ellipsis');
    assert.match(longTitle.title || '', /^Review the full working document/, 'The full compact title is available on hover');

    // Mention suggestions show the username in muted text so two people with the same display name can be told apart.
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.evaluate(() => document.querySelectorAll('.pandat69-ui-disclosure-trigger[aria-expanded="false"]').forEach(trigger => trigger.click()));
    const commentInput = page.locator('.pandat69-add-comment-form textarea');
    await commentInput.click();
    await commentInput.type('@Lu');
    await page.getByText('@luke2', {exact: true}).waitFor();
    await page.getByText('@luke', {exact: true}).waitFor();
    const mutedClass = await page.evaluate(() => {
        const handle = [...document.querySelectorAll('.pandat69-add-comment-form span')].find(element => element.textContent === '@luke2');
        return handle?.className || '';
    });
    assert.match(mutedClass, /pandat69-ui-mention-handle/, 'The username is shown in the muted appearance colour.');
    await page.getByText('@luke2', {exact: true}).click();
    await page.waitForFunction(() => {
        const value = document.querySelector('.pandat69-add-comment-form textarea')?.value || '';
        return value.includes('Luke') && !value.includes('@Lu');
    });
    await page.getByRole('button', {name: 'Post comment', exact: true}).click();
    await page.waitForFunction(() => window.detailFixture.requests.some(request => request.path === 'tasks/42/comments' && typeof request.body?.comment_text === 'string' && request.body.comment_text.includes('@[Luke](')));
    const postedComment = await page.evaluate(() => window.detailFixture.requests.find(request => request.path === 'tasks/42/comments')?.body?.comment_text || '');
    assert.ok(postedComment.includes('@[Luke](11)'), `Picking a suggestion keeps the mention markup to the display name. Actual comment: ${postedComment}`);
    assert.equal(postedComment.includes('@luke2'), false, 'The username does not leak into the comment text.');

    // Host themes may set a minimum height on every textarea; the comment box must still leave its button clickable.
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.addStyleTag({content: 'textarea{min-height:120px}'});
    await page.evaluate(() => document.querySelectorAll('.pandat69-ui-disclosure-trigger[aria-expanded="false"]').forEach(trigger => trigger.click()));
    const post = page.locator('.pandat69-add-comment-btn');
    await post.scrollIntoViewIfNeeded();
    const commentBox = await page.evaluate(() => {
        const form = document.querySelector('.pandat69-add-comment-form');
        const input = form.querySelector('textarea').getBoundingClientRect();
        const frame = form.querySelector('.pandat69-mentions').getBoundingClientRect();
        const button = form.querySelector('.pandat69-add-comment-btn').getBoundingClientRect();
        const hit = document.elementFromPoint(button.x + button.width / 2, button.y + button.height / 2);
        return {inputInsideFrame: input.bottom <= frame.bottom + 0.5, buttonOnTop: Boolean(hit?.closest('.pandat69-add-comment-btn'))};
    });
    assert.deepEqual(commentBox, {inputInsideFrame: true, buttonOnTop: true}, 'The comment input stays inside its frame and never covers the post button');

    // I-07 relationships: what waits on this task is listed beside what
    // this task waits on, and both keep working as in-page navigation.
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.getByText('Waiting on this task:').waitFor();
    await page.getByRole('button', {name: 'Send the newsletter to the group', exact: true}).waitFor();

    // I-07 subtasks: adding one happens inline in the parent detail, the
    // form names the parent, and focus lands on the new subtask row.
    await page.getByRole('button', {name: 'Add a subtask', exact: true}).click();
    await page.getByText(/New subtask of/).waitFor();
    await page.getByPlaceholder('Subtask name').fill('Book the venue');
    await page.getByRole('button', {name: 'Add subtask', exact: true}).click();
    await page.getByRole('button', {name: 'Book the venue', exact: true}).waitFor();
    assert.match(await page.evaluate(() => document.activeElement?.textContent || ''), /Book the venue/, 'Focus lands on the new subtask row');
    assert.equal(await page.evaluate(() => window.detailFixture.requests.find(request => request.path === 'boards/fixture/tasks')?.body?.parent_task_id), 42);
    // The header menu's Add subtask opens the same inline form.
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.getByRole('button', {name: 'Task actions for Prepare the community newsletter', exact: true}).click();
    await page.getByRole('menuitem', {name: 'Add subtask', exact: true}).click();
    await page.getByText(/New subtask of/).waitFor();
    await page.getByRole('button', {name: 'Cancel', exact: true}).click();
    await page.waitForFunction(() => !document.querySelector('.pandat69-add-subtask-form'));

    // I-07 done tasks: Follow up and Reopen sit in the header actions;
    // adding a subtask is guarded with a reason, while the checklist
    // stays editable with its reason stated.
    await page.goto(url + '/?mode=completed');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.getByRole('button', {name: 'Follow up', exact: true}).waitFor();
    await page.getByRole('button', {name: 'Reopen', exact: true}).waitFor();
    assert.equal(await page.evaluate(() => {
        const row = document.querySelector('.pandat69-detail-status-row');
        return Boolean(row?.querySelector('.pandat69-detail-header-actions'));
    }), true, 'Follow up and Reopen sit in the status row after Done, not beside the title');
    assert.match(await page.locator('.pandat69-detail-add-subtask').textContent(), /Reopen it to add a subtask/);
    assert.equal(await page.getByRole('button', {name: 'Add subtask', exact: true}).count(), 0);
    assert.equal(await page.getByText(/can still be updated/).isVisible(), true);

    // I-07 time card: labelled work types and L-03 dates, seconds kept
    // when an entry is loaded for editing, and Delete beside Edit.
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.waitForFunction(() => document.querySelector('.pandat69-time-summary')?.textContent.includes('logged'));
    await time().click();
    await page.getByText('Proofreading headlines', {exact: true}).waitFor();
    assert.match(await page.locator('.pandat69-task-work-details').textContent(), /13 Sept 2026/);
    assert.match(await page.locator('.pandat69-task-work-details').textContent(), /Research/);
    await page.getByRole('button', {name: 'Edit Proofreading headlines', exact: true}).click();
    assert.equal(await page.getByLabel('Custom duration in minutes', {exact: true}).inputValue(), '7', 'A 7m30s entry loads showing whole minutes, not rounded to 8');
    assert.equal(await page.getByLabel('Custom duration in seconds', {exact: true}).count(), 0, 'There is no visible seconds field: exact seconds are kept underneath until edited');
    await page.getByRole('button', {name: 'Cancel editing', exact: true}).click();
    await page.getByRole('button', {name: 'Delete Drafting the newsletter', exact: true}).click();
    await page.locator('[data-confirm-primary]').click();
    await page.waitForFunction(() => !document.querySelector('.pandat69-task-work-details')?.textContent.includes('Drafting the newsletter'));
    assert.equal(await page.evaluate(() => window.detailFixture.requests.some(request => request.path === 'work-entries/1')), true);

    // I-07 comments: the Markdown subset renders, and a new comment in a
    // long, scrolled discussion scrolls into view with composer focus kept.
    await page.goto(url + '/?mode=comments');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.locator('.pandat69-discussion .pandat69-ui-disclosure-trigger').click();
    const commentList = page.locator('.pandat69-comment-list');
    await commentList.waitFor();
    const firstComment = commentList.locator('li').first();
    assert.equal(await firstComment.locator('strong').first().textContent(), 'Please check');
    assert.equal(await firstComment.locator('a[href="https://example.org/newsletter-figures"]').count(), 1);
    assert.equal(await firstComment.locator('ul li').count(), 3);
    await page.evaluate(() => { document.querySelector('.pandat69-comment-list').scrollTop = 0; });
    await page.locator('.pandat69-add-comment-form textarea').fill('A new point for the discussion.');
    await page.locator('.pandat69-add-comment-btn').click();
    await page.getByText('A new point for the discussion.', {exact: true}).waitFor();
    assert.deepEqual(await page.evaluate(() => {
        const list = document.querySelector('.pandat69-comment-list');
        const items = [...list.querySelectorAll('li')];
        const listRect = list.getBoundingClientRect();
        const itemRect = items[items.length - 1].getBoundingClientRect();
        return {
            composerFocused: document.activeElement === document.querySelector('.pandat69-add-comment-form textarea'),
            inside: itemRect.top >= listRect.top && itemRect.bottom <= listRect.bottom + 1,
        };
    }), {composerFocused: true, inside: true}, 'The new comment scrolls into view and the composer keeps focus');

    // I-07 completion time: a blank actual time is refused until the
    // member enters a time or chooses Not tracked (B-11).
    await page.goto(url + '/?mode=active');
    await page.getByRole('heading', {name: 'Prepare the community newsletter'}).waitFor();
    await page.getByRole('button', {name: 'Task actions for Prepare the community newsletter', exact: true}).click();
    await page.getByRole('menuitem', {name: 'Complete', exact: true}).click();
    await page.locator('#pandat69-completion-hours').waitFor();
    assert.equal(await page.locator('#pandat69-completion-seconds').count(), 0, 'The completion dialog has no visible seconds field');
    await page.locator('#pandat69-completion-hours').fill('');
    await page.locator('#pandat69-completion-minutes').fill('');
    await page.getByRole('button', {name: 'Complete task', exact: true}).click();
    await page.getByText('Enter your actual time, or choose Not tracked.').waitFor();
    assert.equal(await page.evaluate(() => window.detailFixture.requests.some(request => request.path === 'tasks/42/complete')), false);
    await page.getByRole('button', {name: 'Cancel', exact: true}).click();

    // Audit log paging (I-20): newest 50 first, older pages on demand, and
    // focus lands on the first newly shown entry at the end of the list.
    await page.goto(url + '/?mode=history');
    await page.getByRole('button', {name: /Audit log & history/}).click();
    await page.waitForFunction(() => document.querySelectorAll('.pandat69-history-list > li').length === 50);
    const firstPageText = await page.locator('.pandat69-history-list').textContent();
    assert.match(firstPageText, /checked 1 item, unchecked 1 item, added 1 item/);
    assert.match(firstPageText, /12 Dec 2026, \d{2}:\d{2}/);
    assert.doesNotMatch(firstPageText, /\b\d{1,2}:\d{2}:\d{2}\s?(AM|PM)\b/);
    const showOlder = page.getByRole('button', {name: 'Show older', exact: true});
    await showOlder.focus();
    await showOlder.click();
    await page.waitForFunction(() => document.querySelectorAll('.pandat69-history-list > li').length === 100);
    assert.match(await page.evaluate(() => document.activeElement?.textContent || ''), /Show older/);
    await page.getByRole('button', {name: 'Show older', exact: true}).click();
    await page.waitForFunction(() => document.querySelectorAll('.pandat69-history-list > li').length === 130);
    assert.equal(await page.getByRole('button', {name: 'Show older', exact: true}).count(), 0);
    const focusedAfterLastPage = await page.evaluate(() => document.activeElement?.textContent || '');
    assert.match(focusedAfterLastPage, /Later name 30/);
    assert.deepEqual(errors, []);
    console.log(`Task details UI passed: disclosure/keyboard, accounting, multi-user and untracked totals, follow-ups, recurrence, notes save/conflict/revocation/read-only, desktop/mobile. Screenshots: ${output}`);
} catch (error) {
    await page.screenshot({path: path.join(output, 'failure.png'), fullPage: true});
    console.error(`Failure screenshot: ${output}/failure.png`);
    console.error(errors);
    throw error;
} finally {
    await browser.close();
    await new Promise(resolve => server.close(resolve));
}
