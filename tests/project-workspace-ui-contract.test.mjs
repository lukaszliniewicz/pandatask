import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(
	path.dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const read = ( relativePath ) =>
	fs.readFileSync( path.join( repoRoot, relativePath ), 'utf8' );

test( 'project workspaces load as a separate, lazy frontend surface', () => {
	const boardContent = read( 'src/components/board/BoardContent.jsx' );
	const projectsView = read( 'src/components/ProjectsView.jsx' );
	const mainStyles = read( 'assets/scss/main.scss' );

	assert.match(
		boardContent,
		/lazyWithRetry\(\(\) => import\('\.\.\/ProjectsView'\)\)/
	);
	assert.match( projectsView, /assets\/scss\/components\/_projects\.scss/ );
	assert.doesNotMatch( mainStyles, /components\/projects/ );
} );

test( 'project navigation keeps unassigned work useful without inventing project views', () => {
	const projectsView = read( 'src/components/ProjectsView.jsx' );
	const projectIndex = read( 'src/components/projects/ProjectIndex.jsx' );

	assert.match( projectsView, /selectedProjectId === 'none'/ );
	assert.match( projectsView, /project: 'none'/ );
	assert.match( projectsView, /<TaskList/ );
	assert.match( projectIndex, />\{__\( 'No project', 'pandatask' \)\}</ );
	assert.match( projectIndex, /onOpenUnassigned/ );
	assert.doesNotMatch(
		projectsView,
		/UnassignedTasksView[\s\S]*ProjectFlowView/
	);
} );

test( 'project detail uses exclusive views and reserves related context for the list', () => {
	const workspace = read( 'src/components/projects/ProjectWorkspace.jsx' );
	const list = read( 'src/components/projects/ProjectWorkspaceList.jsx' );
	const flow = read( 'src/components/projects/ProjectFlowView.jsx' );

	// The view switcher is the shared SegmentedControl (I-14), sized
	// to its labels instead of the old fixed-width tab buttons.
	assert.match( workspace, /SegmentedControl/ );
	assert.match( workspace, /ariaLabel=\{__\( 'Project view', 'pandatask' \)\}/ );
	assert.match( workspace, /options=\{PROJECT_WORKSPACE_VIEWS\.map/ );
	assert.doesNotMatch( workspace, /pandat69-project-view-tab/ );
	assert.match( workspace, /currentView === "list"/ );
	assert.match( workspace, /currentView === "flow"/ );
	assert.match( workspace, /currentView === "timeline"/ );
	assert.match( list, /Related tasks/ );
	assert.match( list, /Linked tasks/ );
	assert.match( list, /do not appear in the flow map or the timeline/ );
	assert.doesNotMatch( list, /Canonical work/ );
	assert.match( workspace, /lazyWithRetry\(\(\) => import\("\.\/ProjectFlowView"\)\)/ );
	assert.match( workspace, /canManage=\{project\?\.can_manage === true\}/ );
	assert.match( flow, /pandat69-project-flow-portal/ );
	assert.match( flow, /Open flow in focus mode/ );
	assert.match( flow, /nodesConnectable=\{false\}/ );
	assert.match( flow, /edgesReconnectable=\{false\}/ );
	assert.match( flow, /useProjectFlowLayout/ );
	const group = read( 'src/components/projects/ProjectFlowGroup.jsx' );
	assert.match( group, /Focus relations for/ );
	assert.match( group, /pandat69-project-flow-children/ );
	assert.match( group, /task.restricted/ );
} );
