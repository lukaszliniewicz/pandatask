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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-attachment-ui-' ) );
const compiler = webpack( {
    mode: 'development',
    devtool: false,
    entry: path.join( root, 'tests/fixtures/task-attachment-form.jsx' ),
    output: { path: output, filename: 'fixture.js' },
    resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
    module: { rules: [{
        test: /\.[jt]sx?$/,
        exclude: /node_modules/,
        use: { loader: require.resolve( 'babel-loader' ), options: {
            babelrc: false,
            configFile: false,
            presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ],
        } },
    }, { test: /\.scss$/, type: 'asset/source' }, { test: /node_modules[\\/]mermaid[\\/]dist[\\/]/, parser: { dynamicImportMode: 'eager' } }] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
    compiler.close( () => {} );
    if ( error || stats.hasErrors() ) {
        reject( error || new Error( stats.toString( { all: false, errors: true } ) ) );
    } else {
        resolve();
    }
} ) );
const css = sass.compile( path.join( root, 'assets/scss/components/_rich-content.scss' ) ).css + sass.compile( path.join( root, 'assets/scss/main.scss' ), { silenceDeprecations: [ 'legacy-js-api' ] } ).css;
await fs.writeFile( path.join( output, 'fixture.css' ), css );
await fs.writeFile( path.join( output, 'index.html' ), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pandatask attachment form acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;background:#f4f5f7;padding:24px;font-family:system-ui}.pandat69-container{max-width:1000px;margin:auto;padding:24px;display:block}</style><div id="root"></div><script src="fixture.js"></script></html>` );
const mediaRequests = [];
const server = http.createServer( async ( request, response ) => {
    const pathname = new URL( request.url, 'http://localhost' ).pathname;
    if ( pathname.endsWith( '/wp/v2/media' ) && request.method === 'POST' ) {
        const chunks = [];
        for await ( const chunk of request ) chunks.push( chunk );
        mediaRequests.push( {
            nonce: request.headers[ 'x-wp-nonce' ] || '',
            body: Buffer.concat( chunks ).toString( 'latin1' ),
        } );
        response.setHeader( 'Content-Type', 'application/json' );
        response.writeHead( 201 ).end( JSON.stringify( {
            id: 555,
            source_url: 'https://files.example/fallback-uploaded.pdf',
            media_details: { file: '2026/12/fallback-uploaded.pdf' },
        } ) );
        return;
    }
    const filename = pathname === '/' ? 'index.html' : path.basename( pathname );
    response.setHeader( 'Cache-Control', 'no-store' );
    response.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' );
    try {
        response.end( await fs.readFile( path.join( output, filename ) ) );
    } catch {
        response.writeHead( 404 ).end();
    }
} );
await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
const url = `http://127.0.0.1:${ server.address().port }`;
const browser = await chromium.launch( { headless: true, args: ['--disable-gpu', '--disable-dev-shm-usage'] } );
const page = await browser.newPage( { viewport: { width: 1200, height: 900 } } );
const errors = [];
page.on( 'pageerror', error => errors.push( error.message ) );
const dialogIsOpen = () => page.evaluate( () => document.querySelector( 'dialog' )?.open === true );
const taskNameValue = () => page.getByLabel( 'Task name' ).inputValue();
try {
    await page.goto( url );
    await page.getByRole( 'button', { name: 'Create task', exact: true } ).click();
    await page.getByRole( 'heading', { name: 'Create task', exact: true } ).waitFor();
    await page.getByLabel( 'Task name' ).fill( 'Keep me through the media frame' );

    await page.getByRole( 'tab', { name: 'People & files', exact: true } ).click();
    await page.getByLabel( 'Link URL' ).check();
    await page.getByLabel( 'Attachment URL' ).fill( 'https://example.test/news/story' );
    assert.equal( await page.locator( '.pandat69-attachment-info a' ).textContent(), 'example.test/news/story' );
    await page.getByLabel( 'Upload file' ).check();
    await page.getByLabel( 'Link URL' ).check();
    assert.equal( await page.getByLabel( 'Attachment URL' ).inputValue(), 'https://example.test/news/story' );

    await page.getByLabel( 'Upload file' ).check();
    await page.getByRole( 'button', { name: 'Select or upload file', exact: true } ).click();
    await page.getByText( 'Media frame stub', { exact: true } ).waitFor();
    assert.equal( await page.evaluate( () => window.__mediaFrameOpen ), true );
    assert.equal( await dialogIsOpen(), false, 'The dialog must leave the top layer while the media frame is open.' );
    await page.getByRole( 'button', { name: 'Cancel media frame', exact: true } ).click();
    assert.equal( await dialogIsOpen(), true, 'The dialog must reopen when the media frame closes.' );
    assert.equal( await taskNameValue(), 'Keep me through the media frame' );
    assert.equal( await page.evaluate( () => document.activeElement?.textContent?.trim() ), 'Select or upload file' );

    await page.getByRole( 'button', { name: 'Select or upload file', exact: true } ).click();
    await page.getByText( 'Media frame stub', { exact: true } ).waitFor();
    assert.equal( await dialogIsOpen(), false, 'The dialog must leave the top layer when the media frame reopens.' );
    await page.getByRole( 'button', { name: 'Use fixture file', exact: true } ).click();
    assert.equal( await dialogIsOpen(), true, 'The dialog must reopen after a file is selected.' );
    assert.equal( await page.locator( '.pandat69-attachment-info a' ).textContent(), 'report.pdf' );
    assert.equal( await page.evaluate( () => document.activeElement?.textContent?.trim() ), 'Select or upload file' );

    await page.mouse.click( 5, 5 );
    await page.getByRole( 'alertdialog' ).waitFor();
    await page.getByRole( 'button', { name: 'Keep editing', exact: true } ).click();
    assert.equal( await dialogIsOpen(), true );

    await page.getByRole( 'tab', { name: 'General details', exact: true } ).click();
    await page.getByLabel( 'Task name' ).focus();
    await page.keyboard.press( 'Escape' );
    const discardDialog = page.getByRole( 'alertdialog' );
    await discardDialog.waitFor();
    await page.getByRole( 'heading', { name: 'Discard your changes?', exact: true } ).waitFor();
    assert.equal( await page.evaluate( () => document.activeElement?.textContent?.trim() ), 'Keep editing' );
    await page.getByRole( 'button', { name: 'Keep editing', exact: true } ).click();
    await discardDialog.waitFor( { state: 'hidden' } );
    assert.equal( await dialogIsOpen(), true );
    assert.equal( await taskNameValue(), 'Keep me through the media frame' );

    await page.getByRole( 'tab', { name: 'Schedule & rules', exact: true } ).click();
    await page.getByRole( 'radio', { name: 'Dynamic', exact: true } ).click();
    const predecessorSearch = page.getByLabel( 'Search for tasks to wait on', { exact: true } );
    await predecessorSearch.fill( 'Collect' );
    await page.getByRole( 'option', { name: /Collect stories/ } ).waitFor();
    await page.keyboard.press( 'Escape' );
    assert.equal( await page.getByRole( 'option', { name: /Collect stories/ } ).count(), 0 );
    assert.equal( await dialogIsOpen(), true, 'Escape in the predecessor search must not close the dialog.' );
    assert.equal( await page.getByRole( 'alertdialog' ).count(), 0 );

    await page.keyboard.press( 'Escape' );
    await page.getByRole( 'alertdialog' ).waitFor();
    await page.getByRole( 'button', { name: 'Discard', exact: true } ).click();
    assert.equal( await page.locator( 'dialog' ).count(), 0 );

    await page.getByRole( 'button', { name: 'Create project', exact: true } ).click();
    await page.getByLabel( 'Project name' ).fill( 'Library project' );
    await page.keyboard.press( 'Escape' );
    await page.getByRole( 'alertdialog' ).waitFor();
    await page.getByRole( 'button', { name: 'Keep editing', exact: true } ).click();
    assert.equal( await page.getByLabel( 'Project name' ).inputValue(), 'Library project' );
    await page.getByRole( 'button', { name: 'Cancel', exact: true } ).click();
    await page.getByRole( 'alertdialog' ).waitFor();
    await page.getByRole( 'button', { name: 'Discard', exact: true } ).click();
    assert.equal( await page.locator( 'dialog' ).count(), 0 );

    // Selected-user chips keep their data while the users query refetches and fails.
    await page.getByRole( 'button', { name: 'Create task', exact: true } ).click();
    await page.getByRole( 'heading', { name: 'Create task', exact: true } ).waitFor();
    await page.getByLabel( 'Task name' ).fill( 'Fallback attachment task' );
    await page.getByRole( 'tab', { name: 'People & files', exact: true } ).click();
    const userSearch = page.getByLabel( 'Search people to assign' );
    await userSearch.fill( 'Luke' );
    await page.getByRole( 'option', { name: 'Luke Fixture', exact: true } ).click();
    const chip = page.locator( '.pandat69-ui-combobox-chip' );
    await chip.waitFor();
    assert.match( await chip.textContent(), /Luke Fixture/ );
    await page.evaluate( () => { window.__usersShouldFail = true; } );
    await userSearch.fill( 'nobody' );
    await page.waitForTimeout( 900 );
    assert.match( await chip.textContent(), /Luke Fixture/, 'The chip must survive a failed users refetch.' );
    await page.evaluate( () => { window.__usersShouldFail = false; } );
    await userSearch.fill( '' );

    // A throwing media frame shows the inline fallback with its own file input.
    await page.getByLabel( 'Upload file' ).check();
    await page.evaluate( () => { window.wp = { media: () => { throw new Error( 'Media unavailable in fixture.' ); } }; } );
    await page.getByRole( 'button', { name: 'Select or upload file', exact: true } ).click();
    await page.getByText( 'The media library could not be opened.', { exact: true } ).waitFor();
    const fallbackInput = page.getByLabel( 'Upload a file' );
    await fallbackInput.setInputFiles( { name: 'fallback.pdf', mimeType: 'application/pdf', buffer: Buffer.from( 'fake pdf' ) } );
    await page.locator( '.pandat69-attachment-info a' ).waitFor();
    assert.equal( await page.locator( '.pandat69-attachment-info a' ).textContent(), 'fallback-uploaded.pdf' );
    assert.equal( mediaRequests.length, 1 );
    assert.equal( mediaRequests[0].nonce, 'fixture-nonce' );
    assert.ok( mediaRequests[0].body.includes( 'fallback.pdf' ), 'The fallback upload posts the chosen file.' );
    assert.equal( await taskNameValue(), 'Fallback attachment task' );

    // A missing media frame falls back the same way.
    await page.getByRole( 'button', { name: 'Remove attachment', exact: true } ).click();
    await page.getByLabel( 'Upload file' ).check();
    await page.evaluate( () => { window.wp = undefined; } );
    await page.getByRole( 'button', { name: 'Select or upload file', exact: true } ).click();
    await page.getByText( 'The media library could not be opened.', { exact: true } ).waitFor();
    await fallbackInput.setInputFiles( { name: 'fallback-two.pdf', mimeType: 'application/pdf', buffer: Buffer.from( 'fake pdf two' ) } );
    await page.locator( '.pandat69-attachment-info a' ).waitFor();
    assert.equal( mediaRequests.length, 2 );
    assert.ok( mediaRequests[1].body.includes( 'fallback-two.pdf' ) );

    await page.getByRole( 'button', { name: 'Cancel', exact: true } ).click();
    await page.getByRole( 'alertdialog' ).waitFor();
    await page.getByRole( 'button', { name: 'Discard', exact: true } ).click();
    assert.equal( await page.locator( 'dialog' ).count(), 0 );

    assert.deepEqual( errors, [] );
    console.log( `Task attachment UI: media frame suspension, focus return, discard confirmation, predecessor Escape and link preservation passed. Evidence: ${output}` );
} catch ( error ) {
    await page.screenshot({ path: path.join( output, 'failure.png' ), fullPage: true }).catch( () => {} );
    console.error( `Failure screenshot: ${output}/failure.png` );
    console.error( errors );
    throw error;
} finally {
    await browser.close();
    await new Promise( ( resolve ) => server.close( resolve ) );
}
