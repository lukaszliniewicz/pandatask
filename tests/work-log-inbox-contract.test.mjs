import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relativePath) => fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');

test('the personal board heading says what My tasks shows', () => {
	const header = read('src/components/Header.jsx');
	assert.match(header, /Assigned to you across boards, plus your private board\./);
	assert.match(header, /isOwnPersonalBoard/);
});

test('the project sidebar is hidden on the work log time screen', () => {
	const shell = read('src/components/board/BoardShell.jsx');
	assert.match(shell, /controller\.currentTab !== 'work'/);
	assert.match(shell, /<ProjectSidebar/);
	const header = read('src/components/Header.jsx');
	assert.match(header, /currentTab === 'work' \? null/);
});

test('the board Report tab is the task report only', () => {
	const report = read('src/components/ReportView.jsx');
	assert.match(report, /TaskReportView/);
	assert.doesNotMatch(report, /WorkLogView|SegmentedControl|initialView/);
});

test('the work log has no hero copy and uses the shared Tabs at control height', () => {
	const view = read('src/components/WorkLogView.jsx');
	assert.doesNotMatch(view, /Record work, review where the time went/);
	assert.doesNotMatch(view, /timesheet theatre/);
	const explorer = read('src/components/work/WorkLogExplorer.jsx');
	assert.match(explorer, /<Tabs[\s\S]*id: "log", label:[\s\S]*Work log/);
	assert.match(explorer, /id: "report", label:[\s\S]*Work report/);
	assert.match(explorer, /role="tabpanel"/);
	assert.doesNotMatch(explorer, /SegmentedControl/);
	const navigationScss = read('assets/scss/components/_ui-navigation.scss');
	assert.match(navigationScss, /\.pandat69-ui-tab \{[\s\S]*min-height: var\(--pandatask-control-md\)/);
});

test('work-log search reaches the suggestions panel', () => {
	const explorer = read('src/components/work/WorkLogExplorer.jsx');
	assert.match(explorer, /search\.trim\(\) \? \{ search: search\.trim\(\) \} : \{\}/);
	const service = read('src/Application/Work/WorkSuggestionService.php');
	assert.match(service, /matchesSearch/);
	const handler = read('src/Http/Rest/V1/WorkRouteHandler.php');
	assert.match(handler, /'search'\s*=>\s*sanitize_text_field\( \$request\['search'\]/);
});

test('group roster totals follow the explorer selection', () => {
	const group = read('src/components/GroupWorkLogsView.jsx');
	assert.match(group, /workSelectionParams/);
	assert.match(group, /selection=\{selection\}/);
	assert.match(group, /with these filters/);
	const service = read('src/Application/Work/WorkLogShareService.php');
	assert.match(service, /personalTotalsForUsers\( \$owner_ids, \$start_date, \$end_date, \$filters \)/);
	const repository = read('src/Infrastructure/Persistence/WorkReportRepository.php');
	assert.match(repository, /function personalTotalsForUsers\( array \$user_ids, \$start_date, \$end_date, array \$filters = array\(\) \)/);
	assert.match(repository, /new WorkLogQueryScope\( \$user_id, \$start_date, \$end_date, \$filters \)/);
});

test('the group roster response explains the off state per role', () => {
	const service = read('src/Application/Work/WorkLogShareService.php');
	assert.match(service, /workLogsStatus/);
	assert.match(service, /This group has not turned them on\./);
	assert.match(service, /admin\/work-log-settings/);
	const policy = read('src/Application/Security/WorkLogShareAccessPolicy.php');
	assert.match(policy, /canReadGroupStatus/);
	const registrar = read('src/Http/Rest/V1/WorkRouteRegistrar.php');
	assert.match(registrar, /canReadGroupStatus/);
	const view = read('src/components/GroupWorkLogsView.jsx');
	assert.match(view, /workLogsOff/);
	assert.match(view, /workLogs\.message/);
});

test('turning shared work logs off keeps grants dormant in the extension source', () => {
	const extension = read('src/Integration/BuddyPress/GroupWorkLogsExtension.php');
	assert.doesNotMatch(extension, /WorkLogShareRepository::deleteForGroup/);
	assert.match(extension, /dormant/);
	assert.match(extension, /This group has not turned them on\./);
	const registrar = read('src/Integration/BuddyPress/BuddyPressRegistrar.php');
	assert.match(registrar, /WorkLogShareRepository::deleteForGroup\(\s*\$group_id\s*\)/, 'deleting the group itself still removes its grants');
});

test('inbox capture keeps focus and announces, rows discard with undo, triage files in one dialog', () => {
	const view = read('src/components/InboxView.jsx');
	assert.match(view, /captureTitleRef\.current\?\.focus\(\)/);
	assert.match(view, /__\( 'Captured “%s”.', 'pandatask' \),[\s\S]*?capturedTitle/);
	assert.match(view, /__\( 'Discarded “%s”.', 'pandatask' \),[\s\S]*?task\.name/);
	assert.match(view, />\s*\{__\( 'Discard', 'pandatask' \)\}\s*</);
	assert.match(view, /triageMode/);
	assert.match(view, /onClick=\{\(\) => setMovingTask\(task\)\}\s*>\s*\{__\( 'Triage', 'pandatask' \)\}/);
	const dialog = read('src/components/TaskMoveDialog.jsx');
	assert.match(dialog, /triageMode/);
	assert.match(dialog, /label=\{__\( 'Project', 'pandatask' \)\}/);
	assert.match(dialog, /label=\{__\( 'Category', 'pandatask' \)\}/);
	assert.match(dialog, /project_id: Number\(projectId/);
	const hook = read('src/hooks/useInbox.js');
	assert.match(hook, /inbox-discard/);
	const service = read('src/Application/Task/InboxService.php');
	assert.match(service, /function setDiscarded/);
	const registrar = read('src/Http/Rest/V1/InboxRouteRegistrar.php');
	assert.match(registrar, /inbox-discard/);
});
