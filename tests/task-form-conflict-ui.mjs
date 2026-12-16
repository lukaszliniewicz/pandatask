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
const output = await fs.mkdtemp(
	path.join( os.tmpdir(), 'pandatask-conflict-ui-' )
);
const compiler = webpack( {
	mode: 'development',
	devtool: false,
	entry: path.join( root, 'tests/fixtures/task-form-conflict.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: {
		rules: [
			{
				test: /\.[jt]sx?$/,
				exclude: /node_modules/,
				use: {
					loader: require.resolve( 'babel-loader' ),
					options: {
						babelrc: false,
						configFile: false,
						presets: [
							require.resolve( '@babel/preset-react' ),
							require.resolve( '@babel/preset-typescript' ),
						],
					},
				},
			},
			{ test: /\.scss$/, type: 'asset/source' },
			{
				test: /node_modules[\\/]mermaid[\\/]dist[\\/]/,
				parser: { dynamicImportMode: 'eager' },
			},
		],
	},
} );
await new Promise( ( resolve, reject ) =>
	compiler.run( ( error, stats ) => {
		compiler.close( () => {} );
		if ( error || stats.hasErrors() ) {
			reject(
				error ||
					new Error( stats.toString( { all: false, errors: true } ) )
			);
		} else {
			resolve();
		}
	} )
);
const css = sass.compile( path.join( root, 'assets/scss/main.scss' ), {
	silenceDeprecations: [ 'legacy-js-api' ],
} ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile(
	path.join( output, 'index.html' ),
	`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask task form conflict acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;background:#f4f5f7;padding:24px;font-family:system-ui}.pandat69-container{max-width:1000px;margin:auto;padding:24px;display:block}</style><div id="root"></div><script src="fixture.js"></script></html>`
);
const server = http.createServer( async ( request, response ) => {
	const pathname = new URL( request.url, 'http://localhost' ).pathname;
	const filename =
		pathname === '/' ? 'index.html' : path.basename( pathname );
	response.setHeader( 'Cache-Control', 'no-store' );
	response.setHeader(
		'Content-Type',
		filename.endsWith( '.js' )
			? 'text/javascript'
			: filename.endsWith( '.css' )
				? 'text/css'
				: 'text/html'
	);
	try {
		response.end( await fs.readFile( path.join( output, filename ) ) );
	} catch {
		response.writeHead( 404 ).end();
	}
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const url = `http://127.0.0.1:${ server.address().port }`;
const browser = await chromium.launch( {
	headless: true,
	args: [ '--disable-gpu', '--disable-dev-shm-usage' ],
} );
const page = await browser.newPage( {
	viewport: { width: 1200, height: 900 },
} );
const errors = [];
page.on( 'pageerror', ( error ) => errors.push( error.message ) );
const dialogIsOpen = () =>
	page.evaluate( () => document.querySelector( 'dialog' )?.open === true );
const taskNameValue = () => page.getByLabel( 'Task name' ).inputValue();
const waitForTaskName = ( expected ) =>
	page.waitForFunction(
		( value ) =>
			[ ...document.querySelectorAll( 'dialog input' ) ].some(
				( input ) => input.value === value
			),
		expected
	);
const conflictRequests = () => page.evaluate( () => window.__conflictRequests );
const expectConflictPanel = async () => {
	await page.getByRole( 'alertdialog' ).waitFor();
	await page
		.getByRole( 'heading', {
			name: 'This task changed while you were editing',
			exact: true,
		} )
		.waitFor();
	assert.equal(
		await page.locator( '.pandat69-modal-discard-box p' ).textContent(),
		'Someone else saved it after you opened it. Reload to see their version, or save yours over it.'
	);
	await page.waitForFunction(
		() => document.activeElement?.textContent?.trim() === 'Save anyway'
	);
};
try {
	await page.goto( url );

	// An untouched task whose stored description TipTap serialises
	// differently (a bare list item, <b>) closes on Escape without asking
	// to discard; an edited description still asks.
	await page.evaluate( () =>
		window.__setServerTask( {
			description: '<ul><li>One</li><li>Two</li></ul><p>Plain <b>bold</b></p>',
		} )
	);
	for ( const edited of [ false, true ] ) {
		await page
			.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
			.click();
		await waitForTaskName( 'Original name' );
		const description = page.locator( 'dialog .pandat69-rich-editor-content' );
		await description.getByText( 'bold', { exact: true } ).waitFor();
		await page.evaluate( () => new Promise( ( resolve ) => requestAnimationFrame( () => requestAnimationFrame( resolve ) ) ) );
		if ( edited ) {
			await description.getByText( 'Two', { exact: true } ).click();
			await page.keyboard.type( ' more' );
		}
		await page.getByLabel( 'Task name' ).focus();
		await page.keyboard.press( 'Escape' );
		if ( edited ) {
			await page.getByRole( 'heading', { name: 'Discard your changes?', exact: true } ).waitFor();
			await page.getByRole( 'button', { name: 'Discard', exact: true } ).click();
		} else {
			await page.waitForFunction( () => document.querySelector( 'dialog' )?.open !== true );
			assert.equal( await page.getByRole( 'alertdialog' ).count(), 0, 'An untouched Edit dialog closes without asking to discard.' );
		}
		await page.waitForFunction( () => document.querySelector( 'dialog' )?.open !== true );
	}

	// Escape from inside the description editor itself takes the dialog's
	// normal close path (I-22): ProseMirror otherwise swallows the key, so
	// neither the close nor the discard check ran. Clean closes silently;
	// edited asks first, and Keep editing puts the member back in the
	// editor to be asked again.
	for ( const edited of [ false, true ] ) {
		await page
			.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
			.click();
		await waitForTaskName( 'Original name' );
		const description = page.locator( 'dialog .pandat69-rich-editor-content' );
		await description.getByText( 'bold', { exact: true } ).waitFor();
		await page.evaluate( () => new Promise( ( resolve ) => requestAnimationFrame( () => requestAnimationFrame( resolve ) ) ) );
		await description.getByText( 'Two', { exact: true } ).click();
		if ( edited ) {
			await page.keyboard.type( ' more' );
		}
		await page.keyboard.press( 'Escape' );
		if ( edited ) {
			await page.getByRole( 'heading', { name: 'Discard your changes?', exact: true } ).waitFor();
			await page.getByRole( 'button', { name: 'Keep editing', exact: true } ).click();
			assert.equal( await dialogIsOpen(), true, 'Keep editing after an editor Escape leaves the dialog open.' );
			await page.keyboard.press( 'Escape' );
			await page.getByRole( 'heading', { name: 'Discard your changes?', exact: true } ).waitFor();
			await page.getByRole( 'button', { name: 'Discard', exact: true } ).click();
		} else {
			assert.equal( await page.getByRole( 'alertdialog' ).count(), 0, 'A clean editor Escape closes without asking to discard.' );
		}
		await page.waitForFunction( () => document.querySelector( 'dialog' )?.open !== true );
	}

	// Innermost first: Escape closes what the editor opened (the link
	// field, the More menu, the Mermaid editor) without closing the task
	// dialog; a second Escape, back in the clean editor, closes it.
	const reopenCleanEditor = async () => {
		await page
			.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
			.click();
		await waitForTaskName( 'Original name' );
		const description = page.locator( 'dialog .pandat69-rich-editor-content' );
		await description.getByText( 'bold', { exact: true } ).waitFor();
		await page.evaluate( () => new Promise( ( resolve ) => requestAnimationFrame( () => requestAnimationFrame( resolve ) ) ) );
		await description.click();
		return description;
	};
	const expectTaskDialogClosed = async () => {
		await page.waitForFunction( () => document.querySelector( 'dialog' )?.open !== true );
	};

	await reopenCleanEditor();
	await page.locator( 'dialog' ).getByRole( 'button', { name: 'Link', exact: true } ).click();
	await page.getByRole( 'dialog', { name: 'Add link' } ).waitFor();
	await page.keyboard.press( 'Escape' );
	await page.getByRole( 'dialog', { name: 'Add link' } ).waitFor( { state: 'detached' } );
	assert.equal( await dialogIsOpen(), true, 'Escape in the link field closes only the link dialog.' );
	await page.keyboard.press( 'Escape' );
	await expectTaskDialogClosed();

	await reopenCleanEditor();
	await page.locator( 'dialog' ).getByRole( 'button', { name: 'More', exact: true } ).click();
	await page.getByText( 'Diagram', { exact: true } ).waitFor();
	await page.keyboard.press( 'Escape' );
	await page.getByText( 'Diagram', { exact: true } ).waitFor( { state: 'detached' } );
	assert.equal( await dialogIsOpen(), true, 'Escape in the formatting menu closes only the menu.' );
	await page.keyboard.press( 'Escape' );
	await expectTaskDialogClosed();

	await reopenCleanEditor();
	await page.locator( 'dialog' ).getByRole( 'button', { name: 'More', exact: true } ).click();
	await page.getByText( 'Diagram', { exact: true } ).click();
	await page.getByRole( 'dialog', { name: 'Mermaid diagram' } ).waitFor( { timeout: 20000 } );
	await page.keyboard.press( 'Escape' );
	await page.getByRole( 'dialog', { name: 'Mermaid diagram' } ).waitFor( { state: 'detached' } );
	assert.equal( await dialogIsOpen(), true, 'Escape in the Mermaid editor closes only that dialog.' );
	await page.keyboard.press( 'Escape' );
	await expectTaskDialogClosed();

	await page.evaluate( () => window.__setServerTask( { description: '' } ) );

	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await page
		.getByRole( 'heading', { name: 'Edit Task', exact: true } )
		.waitFor();
	await waitForTaskName( 'Original name' );
	assert.equal( await taskNameValue(), 'Original name' );

	// Another member saves first, while this form is still open.
	await page.evaluate( () =>
		window.__setServerTask( {
			name: 'Server changed name',
			updated_at: '2026-12-12 11:00:00',
		} )
	);
	await page.getByLabel( 'Task name' ).fill( 'My edited name' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await expectConflictPanel();
	assert.equal(
		await taskNameValue(),
		'My edited name',
		'A conflict must keep the member edits in the open dialog.'
	);
	assert.equal(
		( await conflictRequests() )[ 0 ].body.expected_updated_at,
		'2026-12-12 10:00:00'
	);

	// Escape closes only the panel.
	await page.keyboard.press( 'Escape' );
	await page.getByRole( 'alertdialog' ).waitFor( { state: 'hidden' } );
	assert.equal(
		await dialogIsOpen(),
		true,
		'Escape on the conflict panel must not close the dialog.'
	);
	assert.equal( await taskNameValue(), 'My edited name' );

	// Saving again still conflicts with the original value, then Save anyway
	// resends the same edit against the server value.
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await expectConflictPanel();
	await page
		.getByRole( 'button', { name: 'Save anyway', exact: true } )
		.click();
	await page.locator( 'dialog' ).waitFor( { state: 'hidden' } );
	const afterOverwrite = await conflictRequests();
	assert.equal(
		afterOverwrite[ 1 ].body.expected_updated_at,
		'2026-12-12 10:00:00'
	);
	assert.equal(
		afterOverwrite[ 2 ].body.expected_updated_at,
		'2026-12-12 11:00:00'
	);
	assert.equal( afterOverwrite[ 2 ].body.name, 'My edited name' );

	// Reopen, let the server move again, then Reload resets the form.
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'My edited name' );
	await page.evaluate( () =>
		window.__setServerTask( {
			name: 'Reloaded server name',
			updated_at: '2026-12-12 13:00:00',
		} )
	);
	await page.getByLabel( 'Task name' ).fill( 'My second edit' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await expectConflictPanel();
	assert.equal(
		( await conflictRequests() )[ 3 ].body.expected_updated_at,
		'2026-12-12 12:00:01'
	);
	await page.getByRole( 'button', { name: 'Reload', exact: true } ).click();
	await page.getByRole( 'alertdialog' ).waitFor( { state: 'hidden' } );
	await waitForTaskName( 'Reloaded server name' );
	assert.equal( await dialogIsOpen(), true );

	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page.locator( 'dialog' ).waitFor( { state: 'hidden' } );
	const allRequests = await conflictRequests();
	assert.equal(
		allRequests[ 4 ].body.expected_updated_at,
		'2026-12-12 13:00:00'
	);
	assert.equal( allRequests[ 4 ].body.name, 'Reloaded server name' );

	// Reason dialog: waits for the save, ignores a second click while
	// it runs, and keeps the typed reason when the save fails (B-04, B-23).
	await page.evaluate( () => window.__failNextSave( 2500 ) );
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'Reloaded server name' );
	await page.getByLabel( 'Status', { exact: true } ).selectOption( 'in-progress' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page
		.getByRole( 'heading', { name: 'Reason for change', exact: true } )
		.waitFor();
	await page
		.getByPlaceholder( 'Add context for this change' )
		.fill( 'Status changed after the venue rang.' );
	const reasonSave = page
		.locator( '.pandat69-reason-modal-content' )
		.getByRole( 'button', { name: 'Save changes', exact: true } );
	const requestsBeforeReasonSave = ( await conflictRequests() ).length;
	// Two clicks in one task: the second lands while the first save is
	// still running, before the pending button has even re-rendered.
	await page.evaluate( () => {
		const button = [
			...document.querySelectorAll( '.pandat69-reason-modal-content button' ),
		].find( ( candidate ) => candidate.textContent.includes( 'Save changes' ) );
		button.click();
		button.click();
	} );
	await page.waitForTimeout( 150 );
	assert.equal(
		( await conflictRequests() ).length,
		requestsBeforeReasonSave + 1,
		'A second click while saving does not save again.'
	);
	await page.waitForFunction(
		() =>
			[ ...document.querySelectorAll( '.pandat69-reason-modal-content button' ) ].some(
				( button ) => button.getAttribute( 'aria-disabled' ) === 'true'
			)
	);
	await page.waitForFunction(
		() =>
			document
				.querySelector( '.pandat69-reason-modal-content' )
				?.textContent.includes(
					'The change could not be saved. Your reason is still here.'
				)
	);
	assert.equal(
		await page.getByPlaceholder( 'Add context for this change' ).inputValue(),
		'Status changed after the venue rang.',
		'The typed reason is kept when the save fails.'
	);
	assert.equal(
		( await conflictRequests() ).at( -1 ).body.change_comment,
		'Status changed after the venue rang.'
	);
	await reasonSave.click();
	await page.waitForFunction(
		() => ![ ...document.querySelectorAll( 'dialog' ) ].some( ( dialog ) => dialog.open )
	);
	assert.equal(
		( await conflictRequests() ).at( -1 ).body.change_comment,
		'Status changed after the venue rang.',
		'The retry sends the same reason.'
	);

	// Reason dialog plus an edit conflict: the reason dialog closes
	// so the conflict panel is reachable and focused, and Save
	// anyway saves with the typed reason.
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'Reloaded server name' );
	// Another member saves first, while the reason dialog is pending.
	await page.evaluate( () =>
		window.__setServerTask( {
			name: 'Server moved again',
			updated_at: '2026-12-12 14:00:00',
		} )
	);
	await page.getByLabel( 'Status', { exact: true } ).selectOption( 'in-progress' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page
		.getByRole( 'heading', { name: 'Reason for change', exact: true } )
		.waitFor();
	await page
		.getByPlaceholder( 'Add context for this change' )
		.fill( 'Venue rang again.' );
	await page
		.locator( '.pandat69-reason-modal-content' )
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await expectConflictPanel();
	assert.equal(
		await page.getByRole( 'heading', { name: 'Reason for change', exact: true } ).count(),
		0,
		'The reason dialog closes so the conflict panel is reachable.'
	);
	assert.equal(
		await taskNameValue(),
		'Reloaded server name',
		'The task form stays open behind the conflict panel.'
	);
	await page
		.getByRole( 'button', { name: 'Save anyway', exact: true } )
		.click();
	await page.locator( 'dialog' ).waitFor( { state: 'hidden' } );
	const overwriteWithReason = ( await conflictRequests() ).at( -1 );
	assert.equal(
		overwriteWithReason.body.expected_updated_at,
		'2026-12-12 14:00:00'
	);
	assert.equal(
		overwriteWithReason.body.change_comment,
		'Venue rang again.',
		'Save anyway sends the reason typed in the dialog.'
	);
	assert.equal( overwriteWithReason.body.status, 'in-progress' );

	// The same conflict ending in Reload: the form takes the latest
	// server version, and saving it sends no reason.
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'Reloaded server name' );
	await page.evaluate( () =>
		window.__setServerTask( {
			name: 'Reloaded again',
			updated_at: '2026-12-12 15:00:00',
		} )
	);
	await page.getByLabel( 'Status', { exact: true } ).selectOption( 'in-progress' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page
		.getByRole( 'heading', { name: 'Reason for change', exact: true } )
		.waitFor();
	await page
		.getByPlaceholder( 'Add context for this change' )
		.fill( 'Second reason.' );
	await page
		.locator( '.pandat69-reason-modal-content' )
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await expectConflictPanel();
	assert.equal(
		await page.getByRole( 'heading', { name: 'Reason for change', exact: true } ).count(),
		0,
		'The reason dialog closes so the conflict panel is reachable.'
	);
	assert.equal(
		( await conflictRequests() ).at( -1 ).body.change_comment,
		'Second reason.'
	);
	await page.getByRole( 'button', { name: 'Reload', exact: true } ).click();
	await page.getByRole( 'alertdialog' ).waitFor( { state: 'hidden' } );
	await waitForTaskName( 'Reloaded again' );
	assert.equal(
		await taskNameValue(),
		'Reloaded again',
		'Reload replaces the form with the latest server version.'
	);
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page.locator( 'dialog' ).waitFor( { state: 'hidden' } );
	const reloadedSave = ( await conflictRequests() ).at( -1 );
	assert.equal(
		reloadedSave.body.expected_updated_at,
		'2026-12-12 15:00:00'
	);
	assert.equal(
		reloadedSave.body.change_comment,
		undefined,
		'The typed reason is not carried into the reloaded save.'
	);

	// Opening an existing recurring task that waits on another leaves
	// the form clean and repeating: a waiting-on link alone does not
	// conflict with recurrence, because the server copies those links
	// into each new occurrence. Only switching to dynamic scheduling
	// (which drops the deadline recurrence needs) clears it.
	await page.evaluate( () =>
		window.__setServerTask( {
			name: 'Recurring waiting task',
			description: '',
			status: 'pending',
			is_recurring: 1,
			start_date: '2027-01-04',
			deadline: '2027-01-06',
			deadline_days_after_start: null,
			predecessor_ids: [ 31 ],
			recurrence_frequency: 'weekly',
			recurrence_interval: 1,
			updated_at: '2026-12-12 16:00:00',
		} )
	);
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'Recurring waiting task' );
	await page.getByLabel( 'Task name' ).focus();
	await page.keyboard.press( 'Escape' );
	await page.waitForFunction(
		() => document.querySelector( 'dialog' )?.open !== true
	);
	assert.equal(
		await page.getByRole( 'heading', { name: 'Discard your changes?', exact: true } ).count(),
		0,
		'Opening a recurring task with a waiting-on task does not dirty the form.'
	);
	await page
		.getByRole( 'button', { name: 'Edit fixture task', exact: true } )
		.click();
	await waitForTaskName( 'Recurring waiting task' );
	await page
		.getByRole( 'tab', { name: 'Schedule & rules', exact: true } )
		.click();
	const repeating = page.getByRole( 'checkbox', {
		name: /Make this a repeating task/,
	} );
	assert.equal(
		await repeating.isChecked(),
		true,
		'The existing task stays repeating.'
	);
	assert.equal(
		await repeating.isDisabled(),
		false,
		'A waiting-on task alone does not disable recurrence.'
	);
	await page.getByLabel( 'Repeat pattern', { exact: true } ).waitFor();
	await page.getByRole( 'radio', { name: 'Dynamic', exact: true } ).click();
	await page.waitForFunction( () =>
		document.body.innerText.includes(
			'Recurrence needs fixed start and deadline dates, so it is not available with dynamic scheduling.'
		)
	);
	await page.waitForFunction( () => {
		const box = [
			...document.querySelectorAll( 'input[type="checkbox"]' ),
		].find( ( candidate ) =>
			candidate
				.closest( 'label' )
				?.textContent.includes( 'Make this a repeating task' )
		);
		return box?.disabled === true && box.checked === false;
	} );
	assert.equal(
		await repeating.isDisabled(),
		true,
		'Recurrence is disabled in dynamic mode.'
	);
	assert.equal(
		await repeating.isChecked(),
		false,
		'Switching to dynamic scheduling clears recurrence.'
	);
	await page
		.getByRole( 'radio', { name: 'Fixed dates', exact: true } )
		.click();
	await page.waitForFunction(
		() =>
			! document.body.innerText.includes(
				'Recurrence needs fixed start and deadline dates'
			)
	);
	assert.equal(
		await page.getByLabel( 'Start date', { exact: true } ).inputValue(),
		'2027-01-04',
		'The start date survives the schedule round trip.'
	);
	assert.equal(
		await page.getByLabel( 'Deadline date', { exact: true } ).inputValue(),
		'2027-01-06',
		'The deadline survives the schedule round trip.'
	);
	assert.equal(
		await repeating.isDisabled(),
		false,
		'Recurrence is available again with fixed dates.'
	);
	await repeating.click();
	assert.equal( await repeating.isChecked(), true );
	await page
		.getByRole( 'tab', { name: 'General details', exact: true } )
		.click();
	await page.getByLabel( 'Task name' ).fill( 'Recurring waiting task renamed' );
	await page
		.getByRole( 'button', { name: 'Save changes', exact: true } )
		.click();
	await page.locator( 'dialog' ).waitFor( { state: 'hidden' } );
	const recurringSave = ( await conflictRequests() ).at( -1 );
	assert.equal(
		recurringSave.body.is_recurring,
		1,
		'Saving an unrelated edit keeps the task repeating.'
	);
	assert.deepEqual(
		recurringSave.body.predecessors,
		[ 31 ],
		'The waiting-on link is saved unchanged.'
	);

	assert.deepEqual( errors, [] );
	console.log(
		`Task form conflict UI: panel, kept edits, Escape, Save anyway and Reload passed. Evidence: ${ output }`
	);
} catch ( error ) {
	await page
		.screenshot( {
			path: path.join( output, 'failure.png' ),
			fullPage: true,
		} )
		.catch( () => {} );
	console.error( `Failure screenshot: ${ output }/failure.png` );
	console.error( errors );
	throw error;
} finally {
	await browser.close();
	await new Promise( ( resolve ) => server.close( resolve ) );
}
