import {notesApi} from '../../src/api/notes';
import type {ApiClient} from '../../src/api/client';
import type {NoteFilters} from '../../src/types/notes';
declare const client: ApiClient;
const api=notesApi(client);
void api.update(1,{expected_version:2,sources:[{kind:'web',namespace:'web',excerpt:'A passage',locator:{page:4}}]});
void api.createTask(1,{expected_version:2,capture_id:'stable-action-id',board_name:'user_1',name:'Follow up'});
void api.purge(1,2,'delete_permanently');
// @ts-expect-error Every note replacement requires an optimistic version.
void api.update(1,{title:'Missing version'});
// @ts-expect-error Permanent deletion requires the exact explicit confirmation.
void api.purge(1,2,'yes');
// @ts-expect-error Audience vocabulary is intentionally bounded.
const invalidScope: NoteFilters={scope:'public'};
void invalidScope;
