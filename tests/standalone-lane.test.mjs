import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { matchesAny, parsePatterns } from '../scripts/public-tree/export.mjs';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(repoRoot, relative), 'utf8');

test('standalone lane is reachable through one npm command backed by scripts/standalone/', () => {
	const pkg = JSON.parse(read('package.json'));
	assert.equal(pkg.scripts['test:standalone'], 'bash scripts/standalone/run.sh');
	assert.ok(pkg.scripts['test:static-policy'].includes('tests/standalone-lane.test.mjs'), 'contract test runs in test:static-policy');
	assert.ok(fs.existsSync(path.join(repoRoot, 'scripts/standalone/run.sh')));
	assert.ok(fs.existsSync(path.join(repoRoot, 'scripts/standalone/smoke.mjs')));
	assert.ok(fs.existsSync(path.join(repoRoot, 'scripts/standalone/docker-compose.yml')));
});

test('run.sh builds the release zip from a fresh public export, then installs it through WP-CLI', () => {
	const run = read('scripts/standalone/run.sh');
	// The CLI container reads the lane temp directory as uid 33: it must be
	// traversable and the copied files readable under any host umask, and the
	// fixture .htaccess must be installed because WP-CLI cannot write one.
	assert.match(run, /chmod 755 "\$WORK\/incoming"/);
	assert.match(run, /chmod 644 "\$WORK\/incoming\/bp-setup\.php"/);
	assert.match(run, /cp \/standalone-input\/wp\.htaccess \/var\/www\/html\/\.htaccess/);
	assert.match(read('scripts/standalone/wp.htaccess'), /RewriteRule \. \/index\.php \[L\]/);
	assert.match(run, /scripts\/public-tree\/export\.mjs/);
	assert.match(run, /npm ci/);
	assert.match(run, /composer install/);
	assert.match(run, /npm run zip/);
	assert.match(run, /check:plugin-package/);
	assert.match(run, /plugin install \/standalone-input\/pandatask\.zip --activate/);
	assert.match(run, /plugin uninstall pandatask/);
	assert.match(run, /setup_pass plain/);
	assert.match(run, /setup_pass buddypress/);
	assert.match(run, /run_uninstall_checks/);
	assert.match(run, /PANDATASK_STANDALONE_BP_ORDERS/);
	assert.match(run, /bp-group-pandatask\|bp-pandatask-group\|pandatask-bp-group/);
	const updater = run.indexOf('bp_version_updater()');
	const componentActivate = run.indexOf('bp component activate');
	assert.ok(updater > -1 && componentActivate > -1 && updater < componentActivate, 'BuddyPress install must complete before components are activated');
});

test('run.sh uses a random loopback Compose project and cleans up only that project', () => {
	const run = read('scripts/standalone/run.sh');
	assert.match(run, /pandatask-standalone-\$\(date \+%s\)-\$\$-\$RANDOM/);
	assert.match(run, /trap cleanup EXIT INT TERM/);
	assert.match(run, /compose down -v --remove-orphans/);
	assert.match(run, /127\.0\.0\.1:\$PORT/);
	assert.doesNotMatch(run, /docker system prune/);
	assert.doesNotMatch(run, /docker volume rm|docker network rm|docker rm /);
});

test('Compose images are pinned by digest and the site stays on loopback', () => {
	const compose = read('scripts/standalone/docker-compose.yml');
	const images = [...compose.matchAll(/image:\s*(\S+)/g)].map((match) => match[1]);
	assert.ok(images.length >= 3, 'db, wordpress and cli services are present');
	for (const image of images) {
		assert.match(image, /@sha256:[0-9a-f]{64}$/, `image is not pinned by digest: ${image}`);
	}
	assert.doesNotMatch(compose, /:latest\b/);
	assert.match(compose, /127\.0\.0\.1:\$\{PANDATASK_STANDALONE_PORT/);
	assert.match(compose, /pandatask-protected:z/);
	assert.match(compose, /standalone-input:ro,z/);
});

test('BuddyPress is pinned by version and the downloaded zip sha256 is verified', () => {
	const run = read('scripts/standalone/run.sh');
	assert.match(run, /BP_VERSION="14\.5\.7"/);
	assert.match(run, /BP_SHA256="[0-9a-f]{64}"/);
	assert.match(run, /downloads\.wordpress\.org\/plugin\/buddypress\.\$\{BP_VERSION\}\.zip/);
	assert.match(run, /sha256sum -c/);
});

test('the lane turns WP_DEBUG_LOG on and fails only on Pandatask lines in debug.log', () => {
	const run = read('scripts/standalone/run.sh');
	assert.match(run, /config set WP_DEBUG true --raw/);
	assert.match(run, /config set WP_DEBUG_LOG true --raw/);
	assert.match(run, /config set WP_DEBUG_DISPLAY false --raw/);
	assert.match(run, /wp-content\/plugins\/pandatask\//);
	assert.match(run, /non-Pandatask debug\.log lines \(reported, not a failure\)/);
});

test('uninstall checks cover data staying put, then tables, options, cron and BuddyPress rows going', () => {
	const run = read('scripts/standalone/run.sh');
	assert.match(run, /pandatask_delete_data_on_uninstall 1/);
	assert.match(run, /information_schema\.TABLES.*pandat69_/);
	assert.match(run, /option_name LIKE 'pandat69_%'/);
	assert.match(run, /option_name LIKE 'pandatask_%'/);
	assert.match(run, /wp_bp_notifications WHERE component_name = 'pandatask'/);
	assert.match(run, /wp_bp_activity WHERE type IN \('pandatask_board_activity', 'pandatask_task'\)/);
	assert.match(run, /cron event list/);
});

test('smoke covers create, open, comment, complete, note, work entry, notification and signed-out visit', () => {
	const smoke = read('scripts/standalone/smoke.mjs');
	for (const expected of [
		'Create task',
		'Task details',
		'Post comment',
		'Not tracked',
		'Complete task',
		'Capture a note',
		'pandat69-ui-toast-message',
		'assigned you to task',
		'Sign in to view this board.',
	]) {
		assert.ok(smoke.includes(expected), `smoke is missing: ${expected}`);
	}
	assert.match(smoke, /response\.status\(\) === 401/);
	assert.match(smoke, /response\.status\(\) === 403/);
	assert.match(smoke, /answered HTTP 200/);
	assert.match(smoke, /action=bpnoaccess/);
	assert.match(smoke, /PT_SA_BP_ORDER/);
});

test('smoke can capture wp-admin settings screenshots only when shots are opted in', () => {
	const smoke = read('scripts/standalone/smoke.mjs');
	const run = read('scripts/standalone/run.sh');
	assert.match(smoke, /PANDATASK_STANDALONE_SHOTS === '1'/);
	assert.match(smoke, /admin\.php\?page=pandatask-settings/);
	assert.match(smoke, /settings-\$\{scheme\}-\$\{width\}\.png/);
	assert.match(run, /PANDATASK_STANDALONE_SHOTS=.*node "\$EXPORT_DIR\/scripts\/standalone\/smoke\.mjs"/s);
});

test('sibling-dependent lanes are behind PANDATASK_WITH_NETWORK=1 and skip before doing work', () => {
	// In the public export the private lane files are absent by design; the
	// gate assertions apply only where those files exist.
	if (!fs.existsSync(path.join(repoRoot, 'scripts/test-native-mcp-integration.sh')) || !fs.existsSync(path.join(repoRoot, 'tests/notes-network-integration.php'))) {
		return;
	}
	const integration = read('scripts/test-native-mcp-integration.sh');
	const gate = integration.indexOf('PANDATASK_WITH_NETWORK');
	assert.ok(gate > -1, 'native MCP integration script has no network gate');
	assert.ok(gate < integration.indexOf('docker info'), 'native MCP gate must run before any Docker work');
	assert.match(integration, /Skipping native MCP integration.*PANDATASK_WITH_NETWORK=1/s);

	const notes = read('tests/notes-network-integration.php');
	const notesGate = notes.indexOf("getenv( 'PANDATASK_WITH_NETWORK' )");
	assert.ok(notesGate > -1, 'notes network test has no network gate');
	assert.ok(notesGate < notes.indexOf('function pandatask_notes_network_fail'), 'notes gate must run before the test body');
	assert.match(notes, /Skipping notes network integration: set PANDATASK_WITH_NETWORK=1/);
});

test('standalone workflow runs on push to main and on demand, with actions pinned by SHA', () => {
	const workflow = read('.github/workflows/standalone.yml');
	assert.match(workflow, /push:\s*\n\s*branches:\s*\n\s*- main/);
	assert.match(workflow, /workflow_dispatch:/);
	assert.match(workflow, /run: npm run test:standalone/);
	const uses = [...workflow.matchAll(/uses:\s*(\S+)/g)].map((match) => match[1]);
	assert.ok(uses.length >= 3, 'checkout, setup-node and setup-php steps are present');
	for (const action of uses) {
		assert.match(action, /@[0-9a-f]{40}$/, `action is not pinned by SHA: ${action}`);
	}
});

test('the documented native MCP command sets the opt-in flag, which reaches the container', () => {
	const pkg = JSON.parse(read('package.json'));
	// Where the private integration script exists (private tree), the npm
	// script must run it full-lane; the export removes the script there.
	if (fs.existsSync(path.join(repoRoot, 'scripts/test-native-mcp-integration.sh'))) {
		assert.equal(pkg.scripts['test:native-mcp-integration'], 'PANDATASK_WITH_NETWORK=1 bash scripts/test-native-mcp-integration.sh');
		assert.match(read('scripts/test-native-mcp-integration.sh'), /docker exec --env "PANDATASK_WITH_NETWORK=/, 'flag must reach WP-CLI processes inside the container');
	} else {
		assert.ok(!pkg.scripts['test:native-mcp-integration'], 'public export has no native MCP integration script');
	}
});

test('public-tree export places the standalone workflow and does not exclude it', async () => {
	if (fs.existsSync(path.join(repoRoot, 'scripts/public-tree/workflows/standalone.yml'))) {
		assert.equal(read('scripts/public-tree/workflows/standalone.yml'), read('.github/workflows/standalone.yml'), 'workflow template and private workflow have drifted');
	} else {
		assert.ok(fs.existsSync(path.join(repoRoot, '.github/workflows/standalone.yml')), 'exported tree carries the standalone workflow');
	}
	assert.match(read('scripts/public-tree/export.mjs'), /'standalone\.yml'/);
	const excludes = parsePatterns(read('scripts/public-tree/exclude.txt'));
	assert.equal(matchesAny(excludes, '.github/workflows/standalone.yml'), false);
});

test('developer docs describe what the standalone lane proves and how to run it', () => {
	const docs = read('docs/ui-testing.md');
	assert.match(docs, /## Standalone lane/);
	assert.match(docs, /npm run test:standalone/);
	assert.match(read('scripts/public-tree/README.md'), /standalone\.yml/);
	assert.match(read('scripts/standalone/README.md'), /npm run test:standalone/);
	assert.match(read('scripts/standalone/README.md'), /PANDATASK_STANDALONE_BP_ORDERS/);
	assert.match(read('scripts/standalone/README.md'), /bp-pandatask-group/);
	assert.match(read('scripts/standalone/README.md'), /pandatask-bp-group/);
});
