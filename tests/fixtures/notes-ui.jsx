import React,{useCallback,useState} from 'react';
import {createRoot} from 'react-dom/client';
import {QueryClient,QueryClientProvider} from '@tanstack/react-query';
import {ConfigProvider} from '../../src/context/ConfigContext';
import NoteDialog from '../../src/components/notes/NoteDialog';
import {AppearanceProvider} from '../../src/appearance/AppearanceContext';
import NoteCollection from '../../src/components/notes/NoteCollection';
import {ConfirmProvider} from '../../src/components/ui/ConfirmDialog';
import ToastProvider from '../../src/components/ui/Toast';

const query=new URLSearchParams(location.search),mode=query.get('mode') || 'new';
const image='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==';
let note={id:101,scope:'private',board_name:'user_1',owner_user_id:1,created_by:1,updated_by:1,title:'Original title',content:'<p>Original body</p>',instructions:'Private instructions',category_id:8,format_version:1,version:1,can_edit:true,can_purge:true,trashed_at:mode==='trash'?'2026-10-15':null,sources:[],references:[],assets:[],frontend_url:'/?note=101'};
if(mode==='rich')note.content='<h2>Code and tabular material</h2><pre><code>'+('very_long_identifier_'.repeat(60))+'</code></pre><table><tbody><tr>'+Array.from({length:8},(_,i)=>'<th>Column '+i+'</th>').join('')+'</tr><tr>'+Array.from({length:8},()=>'<td>Useful material</td>').join('')+'</tr></tbody></table>';
if(mode==='mermaid')note.content='<figure class="iarf-mermaid"><div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">flowchart LR\nA[Capture] --> B[Note] --> C[Task]</code></pre></div></figure>';
if(mode==='audio')note.assets=[{id:202,kind:'audio',filename:'voice-note.wav',download_url:'/synthetic-voice.wav',width:null,height:null,duration_ms:4500,sample_rate:16000,channels:1,description:'A protected original recording'}];
if(mode==='desktop-typed')note.sources=[null,{version:null,method:null,application:null},{version:1,method:'paste',observed_at_ms:1792108800123,application:null}].map((observation,index)=>({id:6+index,kind:'manual',namespace:'pandatask-capture:v1',external_id:'01993a2c-0d40-7000-9000-000000000889',excerpt:'Original **body**',title:'',captured_at:'2026-10-16T09:00:00Z',locator:{excerpt_truncated:false,client_name:'Synthetic laptop',observation}}));
if(mode==='desktop-source')note.sources=[{id:5,kind:'manual',namespace:'pandatask-capture:v1',external_id:'01993a2c-0d40-7000-9000-000000000888',excerpt:'Selected passage',title:'Private document',locator:{excerpt_truncated:false,observation:{version:1,method:'accessibility',observed_at_ms:1792108800123,application:'Writer',window:'Synthetic draft',document_title:'A private document',document_uri:'file:///synthetic/private-draft.odt',file_locator:null}}}];
if(mode==='desktop-kept')note={...note,content:'<blockquote><p>“Selected</p><p>passage”</p></blockquote><p>A remark</p>',sources:[{id:5,kind:'manual',namespace:'pandatask-capture:v1',external_id:'01993a2c-0d40-7000-9000-000000000889',excerpt:'Selected\n\npassage',title:'An article',locator:{observation:{version:1,method:'accessibility',application:'Firefox'}}}]};
if(mode==='asset')note.assets=[{id:201,filename:'discussion.png',alt:'Original description',download_url:image,width:1,height:1}];
// Notes without a title: named after their text, or after what they hold.
const plainText='Ring the printer about the folded programme before Thursday, and ask whether the second batch can wait until January.';
const untitledNotes=mode==='untitled'?[{...note,title:'',display_title:'Ring the printer about the folded programme before Thursday, and ask whether…',content:`<p>${plainText}</p>`,excerpt:plainText},{...note,id:105,title:'',display_title:'Screenshot, 16 October 2026',content:'',excerpt:''},{...note,id:106,title:'Reading list',display_title:'Reading list',excerpt:'Reading list for the spring seminar.'}].map((row)=>({...row,updated_at:'2026-10-15'})):null;
if(untitledNotes)note=untitledNotes[0];
// Drawn images with a real shape, so the viewer has something to fit: wide, tall and one too large for the list.
const picture=(width,height,label)=>'data:image/svg+xml,'+encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="100%" height="100%" fill="#d8e6e0"/><rect x="6%" y="8%" width="88%" height="14%" fill="#2f6f62"/><rect x="6%" y="30%" width="52%" height="58%" fill="#fff"/><rect x="62%" y="30%" width="32%" height="58%" fill="#f3c969"/><text x="9%" y="60%" font-family="sans-serif" font-size="${Math.round(Math.min(width,height)/12)}">${label}</text></svg>`);
const pictures=[{id:211,kind:'screenshot',filename:'agenda.png',alt:'Agenda with three sessions',bytes:48000,download_url:picture(2400,1350,'Agenda'),width:2400,height:1350},{id:212,kind:'image',filename:'poster.png',alt:'',bytes:52000,download_url:picture(900,2000,'Poster'),width:900,height:2000}];
if(mode==='images')note.assets=pictures;
const pictureNotes=mode==='images'?[{...note,title:'Seminar agenda and poster',excerpt:'Two images from the planning call.',image:pictures[0],image_count:2},{...note,id:103,title:'A photograph straight from a phone',excerpt:'Too large to download for a list.',image:{...pictures[1],id:213,bytes:4200000,download_url:'/large-original.png'},image_count:1},{...note,id:104,title:'Text only',excerpt:'Nothing to show beside this one.',image:null,image_count:0}].map((row)=>({...row,updated_at:'2026-10-15'})):null;
// One article read in the morning, kept in fragments, and two notes beside it.
const article={key:'a'.repeat(64),title:'Whose memory is it? Groups, dreams and the social unconscious',url:'https://journal.example.org/articles/whose-memory'};
const paper={key:'b'.repeat(64),title:'Case discussion, second draft.pdf',url:''};
const fragment=(id,source,excerpt,quote,created)=>({...note,id,title:'',display_title:excerpt,content:`<p>${excerpt}</p>`,excerpt,quote,source,source_group:source,sources:source?[{id:id*10,kind:'web',namespace:'web',url:source.url,title:source.title,excerpt:quote||(excerpt.startsWith('“')?excerpt.slice(1,-1):'')}]:[],image:null,image_count:0,created_at:created,updated_at:created});
const readingNotes=mode==='groups'?[
 fragment(301,article,'Read this next to the case we discussed in October: the same silence, told from the other side.','','2026-10-15T12:10:00Z'),
 fragment(302,article,'“A group remembers what none of its members can say alone.”','','2026-10-15T09:12:00Z'),
 fragment(303,article,'This is the move I missed in the seminar.','The dream belongs to the matrix before it belongs to the dreamer, and is told there for the first time.','2026-10-15T09:31:00Z'),
 fragment(304,paper,'“She arrived late, and nobody mentioned it.”','','2026-10-14T16:00:00Z'),
 {...fragment(305,null,'Ring the printer about the folded programme before Thursday.','','2026-10-15T10:00:00Z')},
 ...(query.has('paper')?[fragment(306,paper,'The silence comes back on page nine.','','2026-10-15T14:00:00Z')]:[]),
 ...(query.has('many')?Array.from({length:25},(_,index)=>fragment(400+index,{key:String(index).padStart(64,'c'),title:`Paper ${index+1}`,url:''},`Remark ${index+1}`,'','2026-10-01T08:00:00Z')):[]),
]:null;
if(readingNotes)note=readingNotes[0];
window.notesFixture={calls:[],failAsset:mode==='partial',conflict:mode==='conflict',listTotal:31,noteDelay:0};
const boardCaptureNotes=mode==='board-capture'?[{...note,id:201,scope:'board',board_name:'group_7',owner_user_id:null,title:'Board note',excerpt:'Shared board passage',updated_at:'2026-10-14'},{...note,id:202,scope:'private',board_name:'user_1',title:'Earlier private note',excerpt:'Private passage',updated_at:'2026-10-13'}]:null;
const record=(method,path,body)=>window.notesFixture.calls.push({method,path,body});
const error=(message,status)=>{const result=new Error(message);result.status=status;return result;};
async function listNotes(config){
 const filters=config.params || {},page=Number(filters.page || 1),perPage=Number(filters.per_page||30);
 if(mode==='board-capture'){
  let rows=boardCaptureNotes;
  if(filters.scope==='private')rows=rows.filter((row)=>row.scope==='private');
  else if(filters.scope==='board')rows=rows.filter((row)=>row.scope==='board');
  else rows=rows.filter((row)=>row.scope==='private'||row.board_name==='group_7');
  if(filters.board_name)rows=rows.filter((row)=>row.board_name===filters.board_name);
  rows=[...rows].sort((a,b)=>String(b.updated_at).localeCompare(String(a.updated_at))||b.id-a.id);
  return {notes:rows.slice((page-1)*perPage,page*perPage),total:rows.length,page,per_page:perPage,total_pages:Math.max(1,Math.ceil(rows.length/perPage))};
 }
 if(untitledNotes)return {notes:untitledNotes,total:3,page:1,per_page:30,total_pages:1};
 if(pictureNotes)return {notes:pictureNotes,total:3,page:1,per_page:30,total_pages:1};
 if(readingNotes){let rows=[...readingNotes];if(filters.search)rows=rows.filter((row)=>JSON.stringify(row).toLowerCase().includes(filters.search.toLowerCase()));if(filters.source_key)rows=rows.filter((row)=>row.source?.key===filters.source_key);rows.sort((a,b)=>filters.sort==='newest'||filters.sort==='updated'?b.created_at.localeCompare(a.created_at):a.created_at.localeCompare(b.created_at));if(filters.sort==='reading')rows.sort((a,b)=>Number(b.id===301)-Number(a.id===301));return {notes:rows,total:rows.length,page:1,per_page:filters.per_page,total_pages:1};}
 const total=window.notesFixture.listTotal;
 return {notes:page===1 || total>30?[{...note,title:'Collection note',excerpt:filters.category_id?'Category result':'Source passage',updated_at:'2026-10-15'}]:[],total,page,per_page:30,total_pages:Math.ceil(total/30)};
}
const apiClient={
 async get(path,config={}){
  record('GET',path,config.params);
  if(path==='users/me/boards')return {boards:[{id:'user_1',name:'My private board'},{id:'group_7',name:'Committee'}]};
  if(path.endsWith('/categories'))return {categories:[{id:8,name:'Research'},{id:9,name:'Reading'}]};
  if(path.endsWith('/projects'))return {projects:[]};
  if(path==='notes/groups'){
   if(!readingNotes){const listed=await listNotes(config);return {...listed,notes:undefined,groups:listed.notes.map((latest)=>({source:latest.source||null,count:1,updated_at:latest.updated_at,latest}))};}
   const entries=new Map();for(const row of [...readingNotes].sort((a,b)=>b.created_at.localeCompare(a.created_at))){if(config.params?.search&&!JSON.stringify(row).toLowerCase().includes(config.params.search.toLowerCase()))continue;const key=row.source?.key||row.id,entry=entries.get(key);if(entry)entry.count++;else entries.set(key,{source:row.source,count:1,updated_at:row.updated_at,latest:row});}
   return {groups:[...entries.values()].slice(0,config.params?.per_page||30),total:entries.size,page:1,per_page:30,total_pages:1};
  }
  if(path==='notes')return listNotes(config);
  if(path.endsWith('/export'))return {format:'pandatask-note',format_version:1,exported_at:'2026-10-15T10:00:00Z',note};
  if(path.includes('/revisions/'))return {revision:{version:1,note:{...note,title:'Historical title',content:'<p>Historical body</p>',instructions:'Historical instructions',category_id:9,sources:[{id:1,kind:'web',namespace:'web',url:'https://example.org/history',excerpt:'Historical passage'}],references:[{target_type:'project',target_id:5,relation_type:'related',name:'Historical project'}]}}};
  if(path.endsWith('/revisions'))return {revisions:[{version:1,event:'capture',created_at:'2026-10-14'}],page:1,total_pages:1};
  // A slow server read, so the note view's content arrives after the dialog has opened.
  if(window.notesFixture.noteDelay)await new Promise((resolve)=>setTimeout(resolve,window.notesFixture.noteDelay));
  if(readingNotes)note=readingNotes.find((row)=>row.id===Number(path.split('/')[1]))||note;
  return {note};
 },
 async post(path,body){
  record('POST',path,body);
  if(path==='notes'&&readingNotes){const from=body.sources?.[0]?.url===article.url?article:null,added=fragment(306,from,body.content.replace(/<[^>]+>/g,''),'','2026-10-15T13:00:00Z');readingNotes.push(added);note=added;return {note,persisted:true,replayed:false};}
  if(path==='notes'){if(mode==='board-capture'){const created={...note,id:555,scope:body.scope||'private',board_name:body.scope==='board'?body.board_name:'user_1',title:body.title||'',content:body.content||'',excerpt:'Captured from the board',updated_at:'2026-10-16',version:1};boardCaptureNotes.unshift(created);note=created;return {note:created,persisted:true};}note={...note,...body,category_id:body.category_id || null};return {note,persisted:true};}
  if(path.endsWith('/assets')){if(window.notesFixture.failAsset)throw error('Invalid note image request.',400);const asset={id:201,filename:body.filename,alt:body.alt,download_url:image,width:1,height:1};note={...note,version:note.version+1,assets:[...note.assets,asset]};return {note,asset,persisted:true};}
  if(path.endsWith('/actions')){note={...note,version:note.version+1,references:[{target_type:'task',target_id:301,relation_type:'related',name:body.name,frontend_url:'/?task=301'}]};return {note,task:{id:301,name:body.name,board_name:body.board_name,frontend_url:'/?task=301'},persisted:true,replayed:false};}
  if(path.endsWith('/source')){const id=Number(path.split('/')[1]),like=readingNotes.find((row)=>row.id===body.like_note_id),moved=readingNotes?.find((row)=>row.id===id)||note;moved.source=moved.source_group=like?like.source:null;note={...moved};return {note};}
  if(path.endsWith('/publish'))return {note:{...note,id:102,scope:'board',board_name:body.board_name},persisted:true};
  note={...note,version:path.endsWith('/trash')||path.endsWith('/restore')?note.version:note.version+1,trashed_at:path.endsWith('/trash')?'2026-10-15':null};return {note};
 },
 async patch(path,body){
  record('PATCH',path,body);
  if(window.notesFixture.conflict){window.notesFixture.conflict=false;note={...note,title:'Server title',instructions:'Server instructions',sources:[{id:4,url:'https://example.org/conflict',excerpt:'Server passage'}],version:2};throw error('Version conflict',409);}
  note=path.includes('/assets/')?{...note,version:note.version+1,assets:note.assets.map((asset)=>({...asset,alt:body.alt}))}:{...note,...body,version:note.version+1};return {note};
 },
 async delete(path,body){record('DELETE',path,body);return path===`notes/${note.id}`?{deleted:true,id:note.id,persisted:true}:{note};}
};
const client=new QueryClient({defaultOptions:{queries:{retry:false}}});
window.notesFixture.refresh=()=>client.invalidateQueries({queryKey:['notes']});
window.notesFixture.forgetNote=()=>client.removeQueries({queryKey:['notes',1,'detail']});
const rejectedKind=mode==='rejected-action'?'action':mode==='rejected-publication'?'publish':null;
if(rejectedKind)note.version=2;
const initialCapture=rejectedKind?{account:'notes-ui-synthetic|1',captureId:'rejected-previous-request',payload:{kind:rejectedKind,phase:'pending',sourceNoteId:101,failure:{definitive:true,status:409,stage:rejectedKind==='action'?'capture':'publish'},...(rejectedKind==='action'?{actionRequest:{capture_id:'rejected-previous-request',expected_version:1,board_name:'user_1',name:'A task'}}:{publicationRequest:{capture_id:'rejected-previous-request',expected_version:1,board_name:'group_7',include_instructions:false}})}}:null;
function BoardCaptureApp(){const [tab,setTab]=useState('tasks'),[captureOpen,setCaptureOpen]=useState(false),[noteFocus,setNoteFocus]=useState(null);const focusNote=useCallback((id)=>{const noteId=Number(id);if(Number.isInteger(noteId)&&noteId>0)setNoteFocus({noteId});},[]),clearNoteFocus=useCallback(()=>setNoteFocus(null),[]);return <><div><button type="button" onClick={()=>setTab('tasks')}>Board tasks tab</button><button type="button" onClick={()=>setTab('notes')}>Board notes tab</button></div>{tab==='tasks'?<div><p>Tasks on the Committee board</p><button type="button" onClick={()=>setCaptureOpen(true)}>+ Create note</button></div>:<NoteCollection showPending focusNoteId={noteFocus?.noteId||null} onFocusConsumed={clearNoteFocus} />}{captureOpen&&<NoteDialog onClose={()=>setCaptureOpen(false)} onSaved={(saved)=>focusNote(saved.id)} onShowSavedNote={(saved)=>{focusNote(saved.id);setCaptureOpen(false);setTab('notes');}} />}</>;}
function App(){const [open,setOpen]=useState(true);return <ConfigProvider config={{apiClient,boardName:'group_7',currentUser:{id:1},captureAccount:'notes-ui-synthetic|1'}}><QueryClientProvider client={client}><ToastProvider><ConfirmProvider><div className="pandat69-container">{mode==='board-capture'?<BoardCaptureApp/>:['collection','untitled','images','groups'].includes(mode)?<NoteCollection showPending={mode==='groups'} focusNoteId={Number(query.get('focus'))||null}/>:open?<NoteDialog noteId={['new','partial'].includes(mode)?null:101} initialCapture={initialCapture} onClose={()=>setOpen(false)}/>:<p>Dialog closed</p>}</div></ConfirmProvider></ToastProvider></QueryClientProvider></ConfigProvider>;}
const owner=document.getElementById('root');
createRoot(owner).render(<AppearanceProvider owner={owner}><App/></AppearanceProvider>);
