import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { BINARY_EXTENSIONS, filterPotForPublicTree, findMissingScriptPaths, KNOWN_LARGE_FILES, matchesPattern, parseAllowlist, parsePatterns, PLACEHOLDER_EXTENSION_IDENTITY, placeExportWorkflows, publicIdentityFailures, rewriteIdentitiesForPublicTree, rewritePackageScripts, scanText, scanTree, stripPublicTreeBlocks } from '../scripts/public-tree/export.mjs';
import { PLACEHOLDER_DESKTOP_IDENTITY, placeholderIdentityFields } from '../desktop/scripts/sync-identity.mjs';

// Synthetic non-placeholder client identities for the rewrite fixture.
const sampleAppId = 'com.example.pandatask.capture';
const sampleNpmName = '@example/pandatask-capture';
const sampleExtensionId = 'pandatask-capture@example.test';
const sampleBaseUrl = 'https://example.test/downloads/pandatask/capture';
const sampleInterface = 'com.example.CaptureSource';

test('pattern matching covers basenames, directories and globs', () => {
	assert.ok(matchesPattern('AGENTS.md', 'AGENTS.md'));
	assert.ok(matchesPattern('AGENTS.md', 'desktop/AGENTS.md'));
	assert.ok(matchesPattern('PANDATASK_*.md', 'PANDATASK_AUDIT_2026-07-18.md'));
	assert.ok(!matchesPattern('PANDATASK_*.md', 'README.md'));
	assert.ok(matchesPattern('docs/*2026*.md', 'docs/UI_AUDIT_2026-12-12.md'));
	assert.ok(!matchesPattern('docs/*2026*.md', 'docs/sub/UI_2026.md'));
	assert.ok(matchesPattern('build/', 'build/main.js'));
	assert.ok(matchesPattern('docs/audit-evidence/', 'docs/audit-evidence/2026-10-18/task-performance.md'));
	const vendorDir = 'includes/vendor-provider';
	assert.ok(matchesPattern(`${vendorDir}/**`, `${vendorDir}/provider.php`));
	assert.ok(matchesPattern('scripts/public-tree/workflows/', 'scripts/public-tree/workflows/release.yml'));
	assert.ok(!matchesPattern('deploy.ps1', 'scripts/deploy.ps1.md'));
});

test('pattern files ignore comments and blank lines', () => {
	assert.deepEqual(parsePatterns('# comment\n\n ops/ \nfoo.txt\t# reason\n'), ['ops/', 'foo.txt']);
});

test('content scan fails on a POSIX home path and not a generic path', () => {
	const failures = scanText('example.php', [
		'one /home/someone/secret line',
		'two /tmp/someone/clean',
		'five clean',
	].join('\n'));
	assert.deepEqual(failures.map((failure) => failure.kind), ['/home/ path']);
	assert.deepEqual(failures[0].lines, [1]);
});

test('fully exempt paths skip every content check but a plain allow-list entry does not', () => {
	assert.deepEqual(scanText('checker.mjs', '/home/someone https://example.test', { fullyExempt: true }), []);
	assert.equal(scanText('other.php', '/home/someone', { allowListed: true }).length, 1);
});

test('allow-list parsing separates fully exempt paths', () => {
	const parsed = parseAllowlist('plain.txt\t# reason\n!checker/**\t# patterns\n');
	assert.deepEqual(parsed.all, ['plain.txt', 'checker/**']);
	assert.deepEqual(parsed.fullyExempt, ['checker/**']);
});

test('tree scan reports excluded paths, oversized files and iarf counts', async () => {
	const dir = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-tree-'));
	try {
		await mkdir(path.join(dir, 'src'), { recursive: true });
		await writeFile(path.join(dir, 'src', 'ok.php'), "<?php // iarf label iarf-token\n");
		await writeFile(path.join(dir, 'big.bin'), Buffer.alloc(1024 * 1024 + 1, 1));
		const { failures, counts } = await scanTree(dir, ['src/ok.php', 'big.bin', 'deploy.ps1'], {
			excludePatterns: ['deploy.ps1'],
			allowPatterns: [],
		});
		assert.ok(failures.some((failure) => failure.kind === 'excluded path present'));
		const large = failures.find((failure) => failure.kind.startsWith('file over 1 MiB'));
		assert.ok(large, JSON.stringify(failures));
		assert.deepEqual(counts, [{ path: 'src/ok.php', count: 2, allowListed: false }]);
	} finally {
		await rm(dir, { recursive: true, force: true });
	}
});

test('tree scan skips only known binary extensions and decodes UTF-16 text', async () => {
	const dir = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-tree-binary-'));
	try {
		// A text file with an early NUL is scanned, not skipped.
		await writeFile(path.join(dir, 'nul.txt'), Buffer.from([0x61, 0x00, ...Buffer.from('/home/someone/secret')]));
		// UTF-16LE with a BOM is decoded and scanned.
		await writeFile(path.join(dir, 'utf16.txt'), Buffer.concat([
			Buffer.from([0xff, 0xfe]),
			Buffer.from('/home/someone/secret', 'utf16le'),
		]));
		// The same bytes under a known binary extension are not text-scanned.
		await writeFile(path.join(dir, 'fake.png'), Buffer.from([0x89, ...Buffer.from('/home/someone/secret')]));
		const { failures } = await scanTree(dir, ['nul.txt', 'utf16.txt', 'fake.png'], {});
		const homePaths = failures.filter((failure) => failure.kind === '/home/ path').map((failure) => failure.path).sort();
		assert.deepEqual(homePaths, ['nul.txt', 'utf16.txt']);
		assert.ok(BINARY_EXTENSIONS.has('png'));
	} finally {
		await rm(dir, { recursive: true, force: true });
	}
});

test('tree scan refuses absolute and escaping symlinks and scans symlink targets', async () => {
	const dir = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-tree-symlink-'));
	try {
		await mkdir(path.join(dir, 'sub'), { recursive: true });
		await writeFile(path.join(dir, 'real.txt'), 'clean\n');
		await symlink('real.txt', path.join(dir, 'alias.txt'));
		await symlink('/home/someone/target', path.join(dir, 'absolute.txt'));
		await symlink('../../outside.txt', path.join(dir, 'sub', 'escape.txt'));
		const { failures } = await scanTree(dir, ['real.txt', 'alias.txt', 'absolute.txt', 'sub/escape.txt'], {});
		assert.ok(!failures.some((failure) => failure.path === 'alias.txt'), JSON.stringify(failures));
		assert.ok(failures.some((failure) => failure.path === 'absolute.txt' && failure.kind.startsWith('absolute symlink')), JSON.stringify(failures));
		// The absolute target string itself is scanned as text.
		assert.ok(failures.some((failure) => failure.path === 'absolute.txt' && failure.kind === '/home/ path'), JSON.stringify(failures));
		assert.ok(failures.some((failure) => failure.path === 'sub/escape.txt' && failure.kind.startsWith('symlink escapes tree')), JSON.stringify(failures));
	} finally {
		await rm(dir, { recursive: true, force: true });
	}
});

test('package script rewrite drops excluded arguments and emptied scripts', () => {
	const pkg = {
		name: 'fixture',
		scripts: {
			build: 'wp-scripts build',
			'keep-me': 'node scripts/keep.mjs',
			'test:phase2': 'node --test tests/phase2-contract.test.mjs tests/deploy-contract.private.test.mjs',
			'test:private-only': 'PANDATASK_WITH_NETWORK=1 bash scripts/test-native-mcp-integration.sh',
			'with-env': 'PANDATASK_WITH_NETWORK=1 bash scripts/keep.sh',
			chain: 'npm run keep-me && npm run test:private-only && node scripts/keep.mjs',
			zip: 'npm run build && shx cp -r templates build src release/pandatask/ && bestzip ../pandatask.zip pandatask/',
		},
	};
	const rewritten = rewritePackageScripts(pkg, ['tests/deploy-contract.private.test.mjs', 'scripts/test-native-mcp-integration.sh']);
	assert.equal(rewritten.scripts['test:phase2'], 'node --test tests/phase2-contract.test.mjs');
	assert.ok(!('test:private-only' in rewritten.scripts), 'script that only ran an excluded file is removed');
	assert.equal(rewritten.scripts['with-env'], 'PANDATASK_WITH_NETWORK=1 bash scripts/keep.sh');
	assert.equal(rewritten.scripts.chain, 'npm run keep-me && node scripts/keep.mjs');
	assert.equal(rewritten.scripts.zip, pkg.scripts.zip, 'generated-output tokens are untouched');
	assert.equal(rewritten.scripts['keep-me'], 'node scripts/keep.mjs');
});

test('missing script path check names the script and the missing source path', () => {
	const pkg = {
		scripts: {
			ok: 'node scripts/keep.mjs && eslint browser-extension/*.js',
			bad: 'node --test tests/missing.test.mjs',
			chain: 'npm run ok && npm run gone',
			zip: 'bestzip ../pandatask.zip pandatask/ && shx cp -r build release/',
		},
	};
	const failures = findMissingScriptPaths(pkg, ['scripts/keep.mjs', 'browser-extension/popup.js', 'package.json']);
	assert.deepEqual(
		failures.map((failure) => failure.kind).sort(),
		[
			'package.json script "bad" names missing path tests/missing.test.mjs',
			'package.json script "chain" runs missing npm script "gone"',
		],
	);
});

test('tree scan fails when package.json scripts name a path missing from the tree', async () => {
	const dir = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-tree-pkg-'));
	try {
		await writeFile(path.join(dir, 'package.json'), JSON.stringify({ scripts: { bad: 'node tests/missing.test.mjs' } }));
		const { failures } = await scanTree(dir, ['package.json'], {});
		assert.ok(failures.some((failure) => failure.kind.includes('names missing path tests/missing.test.mjs')), JSON.stringify(failures));
	} finally {
		await rm(dir, { recursive: true, force: true });
	}
});

test('the shipped exclusion and allow-list files parse and cover the required paths', async () => {
	const [excludeText, allowText] = await Promise.all([
		readFile(new URL('../scripts/public-tree/exclude.txt', import.meta.url), 'utf8'),
		readFile(new URL('../scripts/public-tree/allowlist.txt', import.meta.url), 'utf8'),
	]);
	const excludes = parsePatterns(excludeText);
	for (const required of ['PANDATASK_*.md', 'AGENTS.md', 'deploy.ps1', 'deploy-dev.ps1', 'ops/', 'docs/audit-evidence/', 'pandatask.zip', 'build/', 'tests/oauth-connect/', 'desktop/.github-workflows/']) {
		assert.ok(excludes.includes(required), required);
	}
	const allows = parseAllowlist(allowText);
	// Client identities are placeholders in the public tree (O-05), so
	// they need no host exemption any more.
	assert.ok(!allows.all.includes('browser-extension/manifest.json'));
	assert.ok(!allows.all.includes('browser-extension/identity.json'));
	assert.ok(!allows.all.includes(['includes/appearance', '-v1/**'].join('')));
	assert.ok(excludes.includes('includes/appearance-*/'));
	assert.ok(excludes.includes('src/appearance-adapter/'));
	assert.ok(excludes.includes('assets/css/appearance-adapter.css'));
	assert.ok(excludes.includes('scripts/appearance-*'));
	for (const excludedTest of ['tests/appearance-provider.php', 'tests/appearance-contract.test.mjs', 'tests/appearance-host-parity-ui.mjs', 'tests/fixtures/appearance-contract-adapter.jsx']) {
		assert.ok(excludes.includes(excludedTest), excludedTest);
	}
	assert.ok(allows.fullyExempt.includes('tests/public-tree.test.mjs'));
	// The private content-pattern data file and its fixture test stay out
	// of the export; the checker falls back to generic checks there.
	assert.ok(excludes.includes('scripts/public-tree/private-patterns.json'));
	assert.ok(excludes.includes('tests/public-tree-private.test.mjs'));
	// Private identity guard tests are excluded from the export, not
	// allow-listed.
	assert.ok(!allows.fullyExempt.includes('tests/client-identities.test.mjs'));
	assert.ok(!allows.all.includes('tests/firefox-addon-release.test.mjs'));
	assert.ok(excludes.includes('desktop/upstream-provenance.json'));
	assert.ok(excludes.includes('tests/client-identities.test.mjs'));
	assert.ok(excludes.includes('tests/firefox-addon-release.test.mjs'));
});

test('content scan fails on Windows, macOS and tilde-user home paths but not a bare tilde', () => {
	const failures = scanText('example.txt', [
		'one C:\\Users\\someone\\secret',
		'two /Users/someone/secret',
		"three '~someone/secret'",
		'four ~/docs is a bare home reference and names no one',
		'five D:\\Data\\someone is not a user profile path',
	].join('\n'), {});
	assert.deepEqual(
		failures.map((failure) => [failure.kind, failure.lines]),
		[
			['Windows home path', [1]],
			['macOS home path', [2]],
			['tilde home path', [3]],
		],
	);
});

test('content scan fails on a personal email address and passes reserved domains and image names', () => {
	// Built from parts so this shipped fixture does not itself carry the
	// address it tests for.
	const personal = ['someone@', 'gmail', '.com'].join('');
	const failures = scanText('fixture.txt', [
		`contact ${personal} for details`,
		'documentation: person@example.test and team@mail.example.org',
		'icons: 128x128@2x.png and logo@2x.png',
	].join('\n'), {});
	const emailFailures = failures.filter((failure) => failure.kind === 'email address');
	assert.equal(emailFailures.length, 1);
	assert.deepEqual(emailFailures[0].lines, [1]);
	assert.equal(emailFailures[0].path, 'fixture.txt');
});

test('email scan exempts gettext header placeholders only in .pot and .po files', () => {
	const header = [
		'"Last-Translator: FULL NAME <EMAIL@ADDRESS>\\n"',
		'"Language-Team: LANGUAGE <LL@li.org>\\n"',
	].join('\n');
	const personal = ['someone@', 'gmail', '.com'].join('');
	const emailFailures = (failures) => failures.filter((failure) => failure.kind === 'email address');
	assert.deepEqual(emailFailures(scanText('languages/example.pot', header, {})), []);
	assert.deepEqual(emailFailures(scanText('languages/example.po', header, {})), []);
	assert.equal(emailFailures(scanText('languages/example.pot', `"Last-Translator: ${ personal }\\n"`, {})).length, 1);
	assert.equal(emailFailures(scanText('example.txt', '"Language-Team: LANGUAGE <LL@li.org>\\n"', {})).length, 1);
});

test('public tree POT filter drops entries whose references all match excluded paths', () => {
	const catalog = [
		'# header comment',
		'msgid ""',
		'msgstr ""',
		'"Language-Team: LANGUAGE <LL@li.org>\\n"',
		'',
		'#: src/public.php:1',
		'msgid "Public"',
		'msgstr ""',
		'',
		'#: src/private/file.php:2',
		'msgid "Private"',
		'msgstr ""',
		'',
		'#: src/private/file.php:7',
		'msgid ""',
		'"Wrapped private\\n"',
		'"continuation"',
		'msgstr ""',
		'',
		'#: src/private/file.php:3',
		'#: src/public.php:4',
		'msgid "Mixed lines"',
		'msgstr ""',
		'',
		'#: src/public.php:5 src/private/file.php:6',
		'msgid "Mixed reference"',
		'msgstr ""',
		'',
		'msgid "No reference"',
		'msgstr ""',
		'',
	].join('\n');
	const filtered = filterPotForPublicTree(catalog, ['src/private/']);
	assert.match(filtered, /^# header comment\nmsgid ""\n/);
	assert.match(filtered, /msgid "Public"/);
	assert.doesNotMatch(filtered, /msgid "Private"/);
	assert.doesNotMatch(filtered, /Wrapped private/);
	assert.match(filtered, /msgid "Mixed lines"/);
	assert.match(filtered, /msgid "Mixed reference"/);
	assert.match(filtered, /msgid "No reference"/);
	assert.ok(filtered.endsWith('\n'));
	assert.equal(filterPotForPublicTree(filtered, ['src/private/']), filtered);
});

test('email scan exempts lockfiles and third-party licence notices', () => {
	const personal = ['someone@', 'gmail', '.com'].join('');
	assert.deepEqual(scanText('composer.lock', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	assert.deepEqual(scanText('desktop/package-lock.json', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	assert.deepEqual(scanText('licenses/example.LICENSE.txt', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	assert.deepEqual(scanText('THIRD_PARTY_NOTICES.md', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	// The hyphenated plugin notices and the generator that embeds
	// upstream licence texts verbatim are exempt for the same reason.
	assert.deepEqual(scanText('THIRD-PARTY-NOTICES.md', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	assert.deepEqual(scanText('scripts/generate-third-party-notices.mjs', personal, {}).filter((failure) => failure.kind === 'email address'), []);
	// The desktop notices reproduce full licence texts (Q-02) and are a
	// known large asset, like the lockfile and the standards baseline.
	assert.ok(KNOWN_LARGE_FILES.has('desktop/THIRD_PARTY_NOTICES.md'));
});

test('strip removes marked blocks and rejects unbalanced markers', () => {
	const text = ['keep-one', '// public-tree-strip-start', 'secret', '// public-tree-strip-end', 'keep-two'].join('\n');
	assert.equal(stripPublicTreeBlocks(text), 'keep-one\nkeep-two');
	assert.throws(() => stripPublicTreeBlocks('// public-tree-strip-start\nnever closed'));
	assert.throws(() => stripPublicTreeBlocks('// public-tree-strip-end'));
});

test('signed-release placeholder detection covers every identity field', () => {
	assert.deepEqual(placeholderIdentityFields(PLACEHOLDER_DESKTOP_IDENTITY), ['appId', 'npmPackageName', 'keyringService', 'dbusSourceInterface']);
	for (const field of ['appId', 'npmPackageName', 'keyringService', 'dbusSourceInterface']) {
		const partial = { appId: 'net.example.pandatask.capture', productName: 'Example Capture', npmPackageName: 'pandatask-capture', keyringService: 'net.example.pandatask.capture', dbusSourceInterface: 'net.example.CaptureSource' };
		partial[field] = PLACEHOLDER_DESKTOP_IDENTITY[field];
		assert.deepEqual(placeholderIdentityFields(partial), [field], `${field} alone must still refuse a signed release`);
	}
	assert.deepEqual(placeholderIdentityFields({ ...PLACEHOLDER_DESKTOP_IDENTITY, appId: 'net.example.pandatask.capture', npmPackageName: 'pandatask-capture', keyringService: 'net.example.pandatask.capture', dbusSourceInterface: 'net.example.CaptureSource' }), []);
});

async function writeFileDeep(root, relative, content) {
	const absolute = `${root}/${relative}`;
	await mkdir(absolute.slice(0, absolute.lastIndexOf('/')), { recursive: true });
	await writeFile(absolute, content);
}

test('export rewrite replaces both client identities with placeholders and syncs derived copies', async () => {
	const dir = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-identities-'));
	try {
		await writeFileDeep(dir, 'browser-extension/identity.json', JSON.stringify({
			id: sampleExtensionId,
			updateUrl: `${sampleBaseUrl}/updates.json`,
			xpiBaseUrl: sampleBaseUrl,
		}, null, 2));
		await writeFileDeep(dir, 'browser-extension/manifest.json', JSON.stringify({
			browser_specific_settings: { gecko: { id: sampleExtensionId, update_url: `${sampleBaseUrl}/updates.json` } },
		}, null, 2));
		await writeFileDeep(dir, 'desktop/identity.json', JSON.stringify({
			appId: sampleAppId,
			productName: 'Pandatask Capture',
			npmPackageName: sampleNpmName,
			keyringService: sampleAppId,
			dbusSourceInterface: sampleInterface,
		}, null, 2));
		await writeFileDeep(dir, 'desktop/package.json', JSON.stringify({ name: sampleNpmName, version: '0.0.0' }, null, 2));
		await writeFileDeep(dir, 'desktop/package-lock.json', JSON.stringify({ name: sampleNpmName, version: '0.0.0', packages: { '': { name: sampleNpmName, version: '0.0.0' } } }, null, 2));
		await writeFileDeep(dir, 'desktop/src-tauri/tauri.conf.json', JSON.stringify({ productName: 'Pandatask Capture', identifier: sampleAppId, app: { windows: [{ title: 'Pandatask Capture' }] } }, null, 2));
		await writeFileDeep(dir, 'desktop/scripts/install-linux.sh', `readonly APP_ID='${sampleAppId}'\nreadonly APP_NAME='Pandatask Capture'\nreadonly DESKTOP_NAME='${sampleAppId}.desktop'\n`);
		await writeFileDeep(dir, 'desktop/scripts/uninstall-linux.sh', `readonly APP_ID='${sampleAppId}'\nreadonly DESKTOP_NAME='${sampleAppId}.desktop'\n`);
		await writeFileDeep(dir, 'desktop/scripts/recover-linux.sh', `profile_root=\${XDG_CONFIG_HOME:-\${HOME:?}/.config}/${sampleAppId}\n`);
		await writeFileDeep(dir, 'desktop/scripts/check-isolation.mjs', `const PRIVATE_IDENTITY = { appId: "${sampleAppId}" };\n// public-tree-strip-start\nconst PRIVATE_GUARD = "${sampleAppId}";\n// public-tree-strip-end\nconsole.log("placeholder branch stays");\n`);
		await writeFileDeep(dir, 'desktop/src-tauri/src/kwin_source.js', "callDBus(a, b, '__PANDATASK_SOURCE_INTERFACE__', 'Record', c);\n");
		await writeFileDeep(dir, `desktop/linux/${sampleAppId}.kwinrule`, `[Pandatask Capture]\nDescription=Pandatask Capture floating widget\nwmclass=^(${sampleAppId.replaceAll('.', '[.]')}|[Pp]andatask-capture)$\n`);
		await writeFileDeep(dir, 'desktop/upstream-provenance.json', '{"repository":"private"}\n');

		assert.ok((await publicIdentityFailures(dir)).length > 0, 'the non-placeholder identities must fail the public placeholder check');

		await rewriteIdentitiesForPublicTree(dir);

		assert.deepEqual(JSON.parse(await readFile(`${dir}/browser-extension/identity.json`, 'utf8')), PLACEHOLDER_EXTENSION_IDENTITY);
		const manifest = JSON.parse(await readFile(`${dir}/browser-extension/manifest.json`, 'utf8'));
		assert.equal(manifest.browser_specific_settings.gecko.id, 'pandatask-quick-capture@example.invalid');
		assert.equal(manifest.browser_specific_settings.gecko.update_url, undefined);
		assert.deepEqual(JSON.parse(await readFile(`${dir}/desktop/identity.json`, 'utf8')), PLACEHOLDER_DESKTOP_IDENTITY);
		assert.deepEqual(await publicIdentityFailures(dir), []);
		assert.equal(JSON.parse(await readFile(`${dir}/desktop/package.json`, 'utf8')).name, PLACEHOLDER_DESKTOP_IDENTITY.npmPackageName);
		assert.equal(JSON.parse(await readFile(`${dir}/desktop/src-tauri/tauri.conf.json`, 'utf8')).identifier, PLACEHOLDER_DESKTOP_IDENTITY.appId);
		assert.match(await readFile(`${dir}/desktop/scripts/install-linux.sh`, 'utf8'), /APP_ID='invalid\.example\.pandatask\.capture'/);
		assert.match(await readFile(`${dir}/desktop/linux/invalid.example.pandatask.capture.kwinrule`, 'utf8'), /wmclass=\^\(invalid\[.\]example\[.\]pandatask\[.\]capture\|/);
		await assert.rejects(readFile(`${dir}/desktop/linux/${sampleAppId}.kwinrule`, 'utf8'));
		const strippedIsolation = await readFile(`${dir}/desktop/scripts/check-isolation.mjs`, 'utf8');
		assert.ok(strippedIsolation.includes('placeholder branch stays'), 'unmarked isolation code stays after the strip');
		assert.ok(!strippedIsolation.includes('PRIVATE_GUARD'), 'marked private guard block is stripped from the export');
		assert.ok(!strippedIsolation.includes('public-tree-strip'), 'strip markers are removed with the block');
		await assert.rejects(readFile(`${dir}/desktop/upstream-provenance.json`, 'utf8'), 'provenance record must be dropped');
	} finally {
		await rm(dir, { recursive: true, force: true });
	}
});

async function makeWorkflowFixture({ templatesPresent, templateFiles = {}, refWorkflowPaths = [], refContents = {}, existingDest = {} }) {
	const root = await mkdtemp(path.join(os.tmpdir(), 'pandatask-public-workflows-'));
	const destDir = path.join(root, 'dest');
	const templateDir = path.join(root, 'templates');
	await mkdir(destDir, { recursive: true });
	if (templatesPresent) {
		await mkdir(templateDir, { recursive: true });
		for (const [name, content] of Object.entries(templateFiles)) {
			await writeFile(path.join(templateDir, name), content);
		}
	}
	for (const [relative, content] of Object.entries(existingDest)) {
		await writeFileDeep(destDir, relative, content);
	}
	return {
		root,
		destDir,
		templateDir,
		refWorkflowPaths: new Set(refWorkflowPaths),
		refContents,
		readRefFile: async (filePath) => {
			if (!(filePath in refContents)) {
				throw new Error(`missing ref file ${filePath}`);
			}
			return refContents[filePath];
		},
	};
}

test('private tree workflow templates and staged desktop workflow are placed', async () => {
	const fixture = await makeWorkflowFixture({
		templatesPresent: true,
		templateFiles: { 'release.yml': 'template-release\n', 'standalone.yml': 'template-standalone\n' },
		refWorkflowPaths: ['desktop/.github-workflows/release.yml'],
		refContents: { 'desktop/.github-workflows/release.yml': 'staged-desktop\n' },
	});
	try {
		const messages = await placeExportWorkflows({ destDir: fixture.destDir, refWorkflowPaths: fixture.refWorkflowPaths, templateDir: fixture.templateDir, readRefFile: fixture.readRefFile });
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/release.yml'), 'utf8'), 'template-release\n');
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/standalone.yml'), 'utf8'), 'template-standalone\n');
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/desktop-capture-release.yml'), 'utf8'), 'staged-desktop\n');
		assert.equal(messages.length, 3);
	}
	finally {
		await rm(fixture.root, { recursive: true, force: true });
	}
});

test('private tree missing or unreadable workflow templates still fail the export', async () => {
	const missing = await makeWorkflowFixture({
		templatesPresent: true,
		templateFiles: { 'standalone.yml': 'template-standalone\n' },
		refWorkflowPaths: ['desktop/.github-workflows/release.yml'],
		refContents: { 'desktop/.github-workflows/release.yml': 'staged-desktop\n' },
	});
	try {
		await assert.rejects(
			placeExportWorkflows({ destDir: missing.destDir, refWorkflowPaths: missing.refWorkflowPaths, templateDir: missing.templateDir, readRefFile: missing.readRefFile }),
			/Workflow template release\.yml beside this script is missing or unreadable/
		);
	}
	finally {
		await rm(missing.root, { recursive: true, force: true });
	}

	const unreadable = await makeWorkflowFixture({
		templatesPresent: true,
		templateFiles: { 'standalone.yml': 'template-standalone\n' },
		refWorkflowPaths: ['desktop/.github-workflows/release.yml'],
		refContents: { 'desktop/.github-workflows/release.yml': 'staged-desktop\n' },
	});
	try {
		await mkdir(path.join(unreadable.templateDir, 'release.yml'), { recursive: true });
		await assert.rejects(
			placeExportWorkflows({ destDir: unreadable.destDir, refWorkflowPaths: unreadable.refWorkflowPaths, templateDir: unreadable.templateDir, readRefFile: unreadable.readRefFile }),
			/Workflow template release\.yml beside this script is missing or unreadable/
		);
	}
	finally {
		await rm(unreadable.root, { recursive: true, force: true });
	}
});

test('public tree keeps workflows already at .github/workflows in the ref with one notice line', async () => {
	const fixture = await makeWorkflowFixture({
		templatesPresent: false,
		refWorkflowPaths: [
			'.github/workflows/release.yml',
			'.github/workflows/standalone.yml',
			'.github/workflows/desktop-capture-release.yml',
		],
		existingDest: {
			'.github/workflows/release.yml': 'existing-release\n',
			'.github/workflows/standalone.yml': 'existing-standalone\n',
			'.github/workflows/desktop-capture-release.yml': 'existing-desktop\n',
		},
	});
	try {
		const messages = await placeExportWorkflows({ destDir: fixture.destDir, refWorkflowPaths: fixture.refWorkflowPaths, templateDir: fixture.templateDir, readRefFile: fixture.readRefFile });
		assert.equal(messages.length, 1);
		assert.match(messages[0], /Workflow templates are absent beside this script; keeping release\.yml, standalone\.yml, desktop-capture-release\.yml already at \.github\/workflows\/ in HEAD\./);
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/release.yml'), 'utf8'), 'existing-release\n');
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/standalone.yml'), 'utf8'), 'existing-standalone\n');
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/desktop-capture-release.yml'), 'utf8'), 'existing-desktop\n');
	}
	finally {
		await rm(fixture.root, { recursive: true, force: true });
	}
});

test('public tree fails when a required workflow is missing from the ref', async () => {
	const missingRelease = await makeWorkflowFixture({
		templatesPresent: false,
		refWorkflowPaths: [
			'.github/workflows/standalone.yml',
			'.github/workflows/desktop-capture-release.yml',
		],
	});
	try {
		await assert.rejects(
			placeExportWorkflows({ destDir: missingRelease.destDir, refWorkflowPaths: missingRelease.refWorkflowPaths, templateDir: missingRelease.templateDir, readRefFile: missingRelease.readRefFile }),
			/\.github\/workflows\/release\.yml is not present in HEAD/
		);
	}
	finally {
		await rm(missingRelease.root, { recursive: true, force: true });
	}

	const missingDesktop = await makeWorkflowFixture({
		templatesPresent: false,
		refWorkflowPaths: [
			'.github/workflows/release.yml',
			'.github/workflows/standalone.yml',
		],
	});
	try {
		await assert.rejects(
			placeExportWorkflows({ destDir: missingDesktop.destDir, refWorkflowPaths: missingDesktop.refWorkflowPaths, templateDir: missingDesktop.templateDir, readRefFile: missingDesktop.readRefFile }),
			/Desktop release workflow template .* is missing or unreadable at HEAD and \.github\/workflows\/desktop-capture-release\.yml is not present in HEAD/
		);
	}
	finally {
		await rm(missingDesktop.root, { recursive: true, force: true });
	}
});

test('desktop workflow already installed in the ref needs no staged copy', async () => {
	const fixture = await makeWorkflowFixture({
		templatesPresent: true,
		templateFiles: { 'release.yml': 'template-release\n', 'standalone.yml': 'template-standalone\n' },
		refWorkflowPaths: ['.github/workflows/desktop-capture-release.yml'],
		existingDest: { '.github/workflows/desktop-capture-release.yml': 'installed-desktop\n' },
	});
	try {
		const messages = await placeExportWorkflows({ destDir: fixture.destDir, refWorkflowPaths: fixture.refWorkflowPaths, templateDir: fixture.templateDir, readRefFile: fixture.readRefFile });
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/desktop-capture-release.yml'), 'utf8'), 'installed-desktop\n');
		assert.ok(messages.some((message) => message.includes('Keeping .github/workflows/desktop-capture-release.yml already in HEAD.')));
		assert.equal(await readFile(path.join(fixture.destDir, '.github/workflows/release.yml'), 'utf8'), 'template-release\n');
	}
	finally {
		await rm(fixture.root, { recursive: true, force: true });
	}
});
