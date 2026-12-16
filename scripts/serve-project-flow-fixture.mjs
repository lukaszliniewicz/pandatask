// Local acceptance fixture for inspection through the connected browser tools.
// Uses the production React components; the temporary API never touches WordPress.
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
const require = createRequire( import.meta.url );
const webpack = require( 'webpack' );
const MiniCssExtractPlugin = require( 'mini-css-extract-plugin' );
const root = path.dirname( path.dirname( fileURLToPath( import.meta.url ) ) );
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-flow-ui-' ) );
const compiler = webpack( {
	mode: 'development', devtool: false, entry: path.join( root, 'tests/fixtures/project-flow.jsx' ),
	output: { path: output, filename: 'fixture.js' },
	plugins: [ new MiniCssExtractPlugin( { filename: 'fixture.css' } ) ],
	resolve: { extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ] },
	module: { rules: [
		{ test: /\.[jt]sx?$/, exclude: /node_modules/, use: { loader: require.resolve( 'babel-loader' ), options: { babelrc: false, configFile: false, presets: [ require.resolve( '@babel/preset-react' ), require.resolve( '@babel/preset-typescript' ) ] } } },
		{ test: /\.css$/, use: [ MiniCssExtractPlugin.loader, require.resolve( 'css-loader' ) ] },
		{ test: /\.scss$/, use: [ MiniCssExtractPlugin.loader, require.resolve( 'css-loader' ), { loader: require.resolve( 'sass-loader' ), options: { sassOptions: { silenceDeprecations: [ 'legacy-js-api' ] } } } ] },
	] },
} );
await new Promise( ( resolve, reject ) => compiler.run( ( error, stats ) => {
	compiler.close( () => {} );
	if ( error || stats.hasErrors() ) reject( error || new Error( stats.toString( { all: false, errors: true } ) ) ); else resolve();
} ) );
await fs.writeFile( path.join( output, 'index.html' ), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pandatask flow acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:24px;background:#f0f4f6;font-family:system-ui}.fixture-main{max-width:1300px;margin:auto}h1{font-size:24px}.fixture-controls{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:20px}.fixture-controls button,.fixture-controls a{padding:6px;border:1px solid #9eb1c0;border-radius:4px;background:white;font-size:12px}.fixture-dialog{max-width:500px!important;padding:24px!important}.fixture-dialog:not([open]){display:none!important}details{margin-top:16px}pre{font-size:12px}@media(max-width:600px){body{padding:8px}.fixture-controls{gap:5px}}</style><div id="root"></div><script src="fixture.js"></script></html>` );
let layout = { project_id: 17, revision: 0, density: 'expanded', positions: {}, accents: {} };
let failNext = false;
let delayNext = false;
const server = http.createServer( async ( req, res ) => {
	const pathname = new URL( req.url, 'http://localhost' ).pathname;
	res.setHeader( 'Cache-Control', 'no-store' );
	if ( pathname.startsWith( '/api/' ) ) {
		res.setHeader( 'Content-Type', 'application/json' );
		const reply = ( data, status = 200 ) => { res.statusCode = status; res.end( JSON.stringify( data ) ); };
		if ( pathname === '/api/external-save' ) { layout = { ...layout, revision: layout.revision + 1, accents: { ...layout.accents, 'task-1': 'amber' } }; return reply( layout ); }
		if ( pathname === '/api/delay-next' ) { delayNext = true; return reply( {} ); }
		if ( pathname === '/api/fail-next' ) { failNext = true; return reply( {} ); }
		if ( req.method === 'GET' ) return reply( layout );
		if ( req.headers[ 'x-fixture-role' ] !== 'admin' ) return reply( { message: 'Only group admins can arrange this view.' }, 403 );
		if ( failNext ) { failNext = false; return reply( { message: 'Temporary server failure.' }, 500 ); }
		let body = ''; for await ( const chunk of req ) body += chunk;
		const input = JSON.parse( body );
		if ( delayNext ) { delayNext = false; await new Promise( ( resolve ) => setTimeout( resolve, 5000 ) ); }
		if ( input.expected_revision !== layout.revision ) return reply( { message: 'The shared view changed elsewhere.' }, 409 );
		layout = { project_id: 17, revision: layout.revision + 1, density: input.density, positions: input.positions, accents: input.accents };
		return reply( layout );
	}
	try { const filename = pathname === '/' ? 'index.html' : path.basename( pathname ); res.setHeader( 'Content-Type', filename.endsWith( '.js' ) ? 'text/javascript' : filename.endsWith( '.css' ) ? 'text/css' : 'text/html' ); res.end( await fs.readFile( path.join( output, filename ) ) ); }
	catch { res.writeHead( 404 ).end(); }
} );
await new Promise( ( resolve ) => server.listen( Number( process.env.FLOW_FIXTURE_PORT || 0 ), '127.0.0.1', resolve ) );
console.log( `Flow fixture: http://127.0.0.1:${ server.address().port }` );
const close = () => server.close( async () => { await fs.rm( output, { recursive: true, force: true } ); process.exit( 0 ); } );
process.on( 'SIGINT', close ); process.on( 'SIGTERM', close );
