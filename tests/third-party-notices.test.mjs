import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readFile, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import {
	loadLicenceTexts,
	productionComposerPackages,
	productionNpmPackages,
	renderNotices,
} from '../scripts/generate-third-party-notices.mjs';

const readJson = async (name) => JSON.parse(await readFile(new URL(`../${ name }`, import.meta.url), 'utf8'));
const repoRoot = fileURLToPath(new URL('../', import.meta.url));

async function loadRepositoryNotices() {
	const [composerLock, packageLock, packageJson] = await Promise.all([
		readJson('composer.lock'),
		readJson('package-lock.json'),
		readJson('package.json'),
	]);
	const licenceTexts = loadLicenceTexts(
		repoRoot,
		productionNpmPackages(packageLock, packageJson),
		productionComposerPackages(composerLock)
	);
	return { composerLock, packageLock, packageJson, licenceTexts };
}

test('THIRD-PARTY-NOTICES.md matches the lockfiles (run npm run notices:generate when this fails)', async () => {
	const { composerLock, packageLock, packageJson, licenceTexts } = await loadRepositoryNotices();
	const notices = await readFile(new URL('../THIRD-PARTY-NOTICES.md', import.meta.url), 'utf8');
	assert.equal(notices, renderNotices(composerLock, packageLock, packageJson, licenceTexts));
	assert.match(notices, /\| mcp\/sdk \| v0\.9\.0 \| Apache-2\.0 \|/);
	assert.match(notices, /\| league\/commonmark \|/);
	assert.match(notices, /\| dompurify \| 3\.5\.1 \| \(MPL-2\.0 OR Apache-2\.0\) \|/);
	// khroma's lockfile entry records no licence; the reviewed mapping
	// records the MIT licence of its shipped licence file (Q-02).
	assert.match(notices, /\| khroma \| 2\.1\.0 \| MIT \|/);
	assert.ok(!notices.includes('See the package licence file.'), 'no package may hide behind the fallback sentence');
	// Licence texts are reproduced, with their copyright lines.
	assert.match(notices, /### khroma@2\.1\.0 \(MIT\)[\s\S]*?Copyright \(c\) 2019-present Fabio Spampinato, Andrew Maney/);
	assert.match(notices, /### dompurify@3\.5\.1[\s\S]*?Mozilla Public License Version 2\.0/);
	assert.match(notices, /### mcp\/sdk@v0\.9\.0 \(Apache-2\.0\)[\s\S]*?Apache License/);
	assert.match(notices, /### agent-base@6\.0\.2 \(MIT\)[\s\S]*?Copyright \(c\) 2013 Nathan Rajlich/);
});

test('notices list production packages only', async () => {
	const [composerLock, packageLock, packageJson] = await Promise.all([
		readJson('composer.lock'),
		readJson('package-lock.json'),
		readJson('package.json'),
	]);
	const composerNames = productionComposerPackages(composerLock).map((pkg) => pkg.name);
	assert.ok(composerNames.includes('mcp/sdk'));
	assert.ok(!composerNames.includes('phpstan/phpstan'));
	assert.ok(!composerNames.includes('squizlabs/php_codesniffer'));
	const npmNames = productionNpmPackages(packageLock, packageJson).map((pkg) => pkg.name);
	assert.ok(npmNames.includes('mermaid'));
	assert.ok(npmNames.includes('dompurify'));
	// React is a peer provided by WordPress at runtime, and webpack and
	// typescript are build tools: none of them is bundled into build/.
	for (const absent of ['react', 'react-dom', 'webpack', 'typescript', 'eslint']) {
		assert.ok(!npmNames.includes(absent), `${ absent } must not be listed`);
	}
});

test('a production package with no recorded licence fails instead of using a fallback', () => {
	const packageLock = {
		packages: {
			'': { dependencies: { mystery: '1.0.0' } },
			'node_modules/mystery': { version: '1.0.0' },
		},
	};
	assert.throws(
		() => productionNpmPackages(packageLock, { dependencies: { mystery: '1.0.0' } }),
		/no recorded licence: mystery@1\.0\.0/
	);
	assert.throws(
		() => productionComposerPackages({ packages: [{ name: 'acme/mystery', version: '1.0.0' }] }),
		/no recorded licence: acme\/mystery@1\.0\.0/
	);
});

test('a production package without licence text in its installed copy fails', async () => {
	const directory = await mkdtemp(path.join(tmpdir(), 'pandatask-notices-'));
	await mkdir(path.join(directory, 'node_modules', 'mystery'), { recursive: true });
	await assert.rejects(
		async () => loadLicenceTexts(directory, [{ name: 'mystery', version: '1.0.0', license: 'MIT', installPath: 'node_modules/mystery' }], []),
		/No licence text found .* mystery@1\.0\.0/
	);
	await writeFile(path.join(directory, 'node_modules', 'mystery', 'LICENSE'), 'MIT text\n');
	const texts = loadLicenceTexts(directory, [{ name: 'mystery', version: '1.0.0', license: 'MIT', installPath: 'node_modules/mystery' }], []);
	assert.equal(texts.get('mystery@1.0.0')[0].text, 'MIT text\n');
});

test('every production package has a licence text section in the notices', async () => {
	const { composerLock, packageLock, packageJson, licenceTexts } = await loadRepositoryNotices();
	for (const pkg of productionComposerPackages(composerLock)) {
		assert.ok(licenceTexts.get(`${ pkg.name }@${ pkg.version }`)?.length, `${ pkg.name } has no licence text`);
	}
	for (const pkg of productionNpmPackages(packageLock, packageJson)) {
		assert.ok(licenceTexts.get(`${ pkg.name }@${ pkg.version }`)?.length, `${ pkg.name } has no licence text`);
	}
});
