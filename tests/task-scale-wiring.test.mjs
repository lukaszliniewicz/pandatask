import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.join( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const read = ( relative ) => fs.readFileSync( path.join( root, relative ), 'utf8' );

test( 'main task query only runs on the tasks tab', () => {
	const controller = read( 'src/hooks/useBoardController.js' );
	assert.match( controller, /useTasks\( activeFilters, undefined, \{\s+enabled: navigation\.currentTab === 'tasks',\s+\} \)/ );
	const useTasks = read( 'src/hooks/useTasks.js' );
	assert.match( useTasks, /enabled: !! activeBoard && options\.enabled !== false/ );
} );

test( 'task collection hook forwards an overlap range', () => {
	const useTasks = read( 'src/hooks/useTasks.js' );
	assert.match( useTasks, /params\.append\( 'overlap_from', filters\.overlapFrom \)/ );
	assert.match( useTasks, /params\.append\( 'overlap_to', filters\.overlapTo \)/ );
} );

test( 'overview fetches only the visible period', () => {
	const overview = read( 'src/components/OverviewView.jsx' );
	assert.match( overview, /overlapFrom: visibleFrom/ );
	assert.match( overview, /overlapTo: visibleTo/ );
	assert.match( overview, /period === 'week' \? formatIsoDate\(weekStartInstant\) : formatIsoDate\(monthStartInstant\)/ );
	assert.match( overview, /addCalendarDays\(monthStartInstant, 41\)/ );
	assert.doesNotMatch( overview, /useTasks\(\{ archived: false \}\)/ );
} );

test( 'parent picker searches on the server while predecessors keep the collection', () => {
	const taskSelect = read( 'src/components/TaskSelect.jsx' );
	assert.match( taskSelect, /const isServerSearch = mode === 'single'/ );
	assert.match( taskSelect, /enabled: !isServerSearch/ );
	assert.match( taskSelect, /boards\/\$\{activeBoard\}\/potential-parents/ );
	assert.match( taskSelect, /params\.set\('limit', '20'\)/ );
	assert.match( taskSelect, /params\.set\('search', debouncedSearch\)/ );
	assert.match( taskSelect, /params\.set\('task_id', String\(selectedSingleId\)\)/ );
} );
