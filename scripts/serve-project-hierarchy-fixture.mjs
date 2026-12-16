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
const output = await fs.mkdtemp( path.join( os.tmpdir(), 'pandatask-hierarchy-ui-' ) );
const compiler = webpack( {
	mode: 'development', devtool: false, entry: path.join( root, 'tests/fixtures/project-hierarchy.jsx' ),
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
await fs.writeFile(path.join(output, 'index.html'), `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pandatask nested projects acceptance</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:24px;background:#f0f4f6;font-family:system-ui}.fixture-layout{display:flex;gap:24px}.fixture-header{display:flex;justify-content:space-between;align-items:center;margin-bottom:20px}.fixture-header h1{font-size:24px}.fixture-workspace{flex:1;min-width:0}.pandat69-container{width:100%;max-width:1400px;box-sizing:border-box;margin:auto}@media(max-width:768px){body{padding:10px}.fixture-header h1{font-size:19px}}</style><div id="root"></div><script src="fixture.js"></script></html>`);
// Synthetic data only. PHP/MySQL correctness is checked separately by integration tests.
let nextId = 10;
let projects = [
 {id:1, name:'Autumn programme', description:'A shared home for the gathering, learning resources, and community outreach.', parent_project_id:null, deadline:'2026-11-01'},
 {id:2, name:'Gathering', description:'Prepare the annual gathering.', parent_project_id:1},
 {id:3, name:'Venue and accessibility', description:'Room access, captions, and travel details.', parent_project_id:2},
 {id:4, name:'Learning resources', description:'Reading and recordings for participants.', parent_project_id:1},
 {id:5, name:'Operations', description:'Ongoing organisational work.', parent_project_id:null},
].map(p=>({...p,board_name:'group_1',board_scope:'group',board_display_name:'Example community',can_manage:true,tasks:[],assigned_user_ids:[],supervisor_user_ids:[]}));
const server = http.createServer(async(req,res)=>{
 const pathname = new URL(req.url, 'http://localhost').pathname;
 res.setHeader('Cache-Control','no-store');
 if (pathname.startsWith('/api/')) {
  res.setHeader('Content-Type','application/json');
  const reply=(data,status=200)=>{res.statusCode=status;res.end(JSON.stringify(data));};
  if (pathname.endsWith('/users')) return reply({users:[]});
  if (pathname.endsWith('/tasks')) return reply({tasks:[]});
  const match=pathname.match(/^\/api\/projects\/(\d+)(\/workspace)?$/);
  const project=match ? projects.find(p=>p.id===Number(match[1])) : null;
  if(req.method==='GET'){
   if (pathname.endsWith('/workspace')) return reply({project,tasks:[],references:[],dependencies:[],counts:{native:0,external:0}});
   return reply({projects});
  }
  if(req.method==='DELETE'){
   if(projects.some(p=>p.parent_project_id===project?.id)) return reply({message:'Move or delete this project’s subprojects first.'},409);
   projects=projects.filter(p=>p!==project);return reply({message:'Deleted'});
  }
  let body='';for await(const chunk of req)body+=chunk;
  const data=JSON.parse(body);
  let cursor=projects.find(p=>p.id===data.parent_project_id);
  const seen=new Set();
  while(cursor){if(cursor.id===project?.id || seen.has(cursor.id))return reply({message:'A project cannot be moved under itself or a subproject.'},422);seen.add(cursor.id);cursor=projects.find(p=>p.id===cursor.parent_project_id);}
  const updated={...(project || {id:nextId++,tasks:[],can_manage:true,board_scope:'group',board_display_name:'Example community'}),...data};
  projects=project ? projects.map(p=>p===project ? updated : p) : [...projects,updated];
  return reply({project:updated});
 }
 try{const filename=pathname==='/'?'index.html':path.basename(pathname);res.setHeader('Content-Type',filename.endsWith('.js')?'text/javascript':filename.endsWith('.css')?'text/css':'text/html');res.end(await fs.readFile(path.join(output,filename)));}catch{res.writeHead(404).end();}
});
await new Promise(resolve=>server.listen(Number(process.env.HIERARCHY_FIXTURE_PORT || 0),'127.0.0.1',resolve));
console.log(`Hierarchy fixture: http://127.0.0.1:${server.address().port}`);
const close=()=>server.close(async()=>{await fs.rm(output,{recursive:true,force:true});process.exit(0);});
process.on('SIGINT',close);process.on('SIGTERM',close);
