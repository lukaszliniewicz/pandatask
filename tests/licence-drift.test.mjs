import assert from 'node:assert/strict';
import { access, mkdtemp, mkdir, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
	checkBuildLicenceBanners,
	checkChunkLicenceCoverage,
	checkDesktopNotices,
	checkRootNotices,
	parseVersionedLicenceBanners,
	productionVersionsFromLock,
} from '../scripts/check-licence-drift.mjs';

const repoRoot = fileURLToPath(new URL('../', import.meta.url));
const readJson = async (name) => JSON.parse(await readFile(new URL(`../${ name }`, import.meta.url), 'utf8'));

async function tempBuild(files) {
	const directory = await mkdtemp(path.join(tmpdir(), 'pandatask-build-'));
	for (const [name, contents] of Object.entries(files)) {
		await writeFile(path.join(directory, name), contents);
	}
	return directory;
}

test('versioned licence banners parse name and version only', () => {
	assert.deepEqual(
		parseVersionedLicenceBanners('/*! @license DOMPurify 3.5.1 | (c) Cure53 */\n * @license lucide-react v1.47.0 - ISC\n * @license GPL-3.0-or-later\n * @license React\n'),
		[
			{ name: 'DOMPurify', version: '3.5.1' },
			{ name: 'lucide-react', version: '1.47.0' },
		]
	);
});

test('a stale DOMPurify banner against the lockfile fails (X02-01 shape)', async () => {
	const directory = await tempBuild({
		'9418.js.LICENSE.txt': '/*! @license DOMPurify 3.4.17 | (c) Cure53 and other contributors */\n',
	});
	const versions = new Map([['dompurify', new Set(['3.5.1'])]]);
	const problems = checkBuildLicenceBanners(directory, versions);
	assert.equal(problems.length, 1);
	assert.match(problems[0], /DOMPurify 3\.4\.17/);
	assert.match(problems[0], /resolves 3\.5\.1/);
});

test('every chunk needs a licence file or a banner pointing at the notices', async () => {
	const directory = await tempBuild({
		'covered-by-file.js': 'code();',
		'covered-by-file.js.LICENSE.txt': '/*! @license Example 1.0.0 */',
		'covered-by-banner.js': '/*! Pandatask licences: see THIRD-PARTY-NOTICES.md */\ncode();',
		'uncovered.js': 'code();',
	});
	const problems = checkChunkLicenceCoverage(directory);
	assert.deepEqual(problems, ['uncovered.js: no uncovered.js.LICENSE.txt and no banner pointing at THIRD-PARTY-NOTICES.md']);
});

test('the committed notices and build banners match the lockfiles', async () => {
	const [packageLock, packageJson] = await Promise.all([readJson('package-lock.json'), readJson('package.json')]);
	assert.deepEqual(checkRootNotices(repoRoot), []);
	// The exported public tree carries no build/ until CI builds it
	// (exclude.txt), so the banner half only runs when build/ exists;
	// the Quality workflow's post-build check:licence-drift step
	// audits the fresh output either way (Q-01 merge integration).
	const buildDir = path.join(repoRoot, 'build');
	const buildExists = await access(buildDir).then(() => true, () => false);
	if (buildExists) {
		assert.deepEqual(
			checkBuildLicenceBanners(buildDir, productionVersionsFromLock(packageLock, packageJson)),
			[]
		);
	}
});

test('the desktop notices cover the desktop lockfile packages with licence texts', () => {
	assert.deepEqual(checkDesktopNotices(repoRoot), []);
});

test('a stale root notices file is reported', async () => {
	const directory = await mkdtemp(path.join(tmpdir(), 'pandatask-root-'));
	await mkdir(path.join(directory, 'node_modules', 'example'), { recursive: true });
	await mkdir(path.join(directory, 'vendor', 'acme', 'example'), { recursive: true });
	await writeFile(path.join(directory, 'node_modules', 'example', 'LICENSE'), 'Example MIT text\n');
	await writeFile(path.join(directory, 'vendor', 'acme', 'example', 'LICENSE'), 'Example MIT text\n');
	await writeFile(path.join(directory, 'composer.lock'), JSON.stringify({
		packages: [{ name: 'acme/example', version: '1.0.0', license: ['MIT'] }],
	}));
	await writeFile(path.join(directory, 'package-lock.json'), JSON.stringify({
		packages: {
			'': { dependencies: { example: '1.0.0' } },
			'node_modules/example': { version: '1.0.0', license: 'MIT' },
		},
	}));
	await writeFile(path.join(directory, 'package.json'), JSON.stringify({ dependencies: { example: '1.0.0' } }));
	await writeFile(path.join(directory, 'THIRD-PARTY-NOTICES.md'), 'stale\n');
	assert.deepEqual(checkRootNotices(directory), [
		'THIRD-PARTY-NOTICES.md is stale against the lockfiles. Run `npm run notices:generate`.',
	]);
});

test('webpack adds the notices banner to every JS chunk', async () => {
	const config = await readFile(new URL('../webpack.config.js', import.meta.url), 'utf8');
	assert.match(config, /BannerPlugin/);
	assert.match(config, /THIRD-PARTY-NOTICES\.md/);
	assert.match(config, /entryOnly:\s*false/);
	// The banner runs after Terser (stage 700) so it is not extracted
	// into a LICENSE.txt, and matches lazy chunk names with ?ver=.
	assert.match(config, /stage:\s*750/);
	assert.match(config, /\\\.js\(\\\?\.\*\)\?\$/);
});
