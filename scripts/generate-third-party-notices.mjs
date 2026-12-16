#!/usr/bin/env node
// Generates THIRD-PARTY-NOTICES.md from the production entries of
// composer.lock and the production dependencies of package-lock.json
// that are reachable from the root "dependencies" (those are the packages
// bundled into build/), with the licence text of each package read from
// the installed copy under node_modules/ or vendor/. Development entries
// never reach the plugin package. A production package with no recorded
// licence, or no licence text in its installed copy, fails generation
// instead of being hidden behind a fallback sentence (Q-02).
import { readFile, writeFile } from 'node:fs/promises';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = new URL('../', import.meta.url);
const target = new URL('THIRD-PARTY-NOTICES.md', root);

// Reviewed licence expressions for production packages whose lockfile
// entry records no licence. Keyed by name and version so that an update
// fails until the mapping is reviewed again.
const REVIEWED_LICENCE_EXPRESSIONS = new Map([
	// khroma 2.1.0 (a Mermaid dependency) has no licence field in
	// package-lock.json or its package.json, but ships an MIT licence
	// text in its `license` file (copyright Fabio Spampinato and
	// Andrew Maney), reproduced in the appendix below.
	['khroma@2.1.0', 'MIT'],
]);

// The MIT text published in the README licence section of agent-base
// 6.0.2 and https-proxy-agent 5.0.1 (both by Nathan Rajlich). Neither
// package ships a licence file, so no text can be read from disk.
const AGENT_BASE_MIT_TEXT = [
	'(The MIT License)',
	'',
	'Copyright (c) 2013 Nathan Rajlich <nathan@tootallnate.net>',
	'',
	'Permission is hereby granted, free of charge, to any person obtaining',
	'a copy of this software and associated documentation files (the',
	"'Software'), to deal in the Software without restriction, including",
	'without limitation the rights to use, copy, modify, merge, publish,',
	'distribute, sublicense, and/or sell copies of the Software, and to',
	'permit persons to whom the Software is furnished to do so, subject to',
	'the following conditions:',
	'',
	'The above copyright notice and this permission notice shall be',
	'included in all copies or substantial portions of the Software.',
	'',
	"THE SOFTWARE IS PROVIDED 'AS IS', WITHOUT WARRANTY OF ANY KIND,",
	'EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF',
	'MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND',
	'NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE',
	'LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION',
	'OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION',
	'WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.',
	'',
].join('\n');

// Reviewed licence texts for packages that ship no licence file. Keyed
// by name and version, as above.
const REVIEWED_LICENCE_TEXTS = new Map([
	['agent-base@6.0.2', [{ file: 'README.md, licence section', text: AGENT_BASE_MIT_TEXT }]],
	['https-proxy-agent@5.0.1', [{ file: 'README.md, licence section', text: AGENT_BASE_MIT_TEXT }]],
]);

function missingLicenceError(kind, missing) {
	const list = missing.map((pkg) => `${ pkg.name }@${ pkg.version }`).join(', ');
	return new Error(
		`${ kind } package(s) with no recorded licence: ${ list }. ` +
		'Record the licence after reviewing the package, or add a reviewed mapping in scripts/generate-third-party-notices.mjs.'
	);
}

function escapeCell(value) {
	return String(value ?? '').replace(/\|/g, '\\|');
}

function resolvePackage(name, importerPath, packages) {
	// npm nests a package under its importer when versions conflict. Walk
	// from the importer outwards, as Node resolution does.
	let prefix = importerPath;
	for (;;) {
		const candidate = prefix ? `${ prefix }/node_modules/${ name }` : `node_modules/${ name }`;
		if (packages[candidate]) {
			return candidate;
		}
		if (!prefix) {
			return null;
		}
		const marker = prefix.lastIndexOf('/node_modules/');
		prefix = marker > 0 ? prefix.slice(0, marker) : '';
	}
}

export function productionNpmPackages(packageLock, packageJson) {
	const packages = packageLock.packages || {};
	const found = new Map();
	const missing = [];
	const queue = Object.keys(packageJson.dependencies || {}).map((name) => [name, '']);
	const queued = new Set();
	while (queue.length) {
		const [name, importerPath] = queue.shift();
		const resolved = resolvePackage(name, importerPath, packages);
		if (!resolved || queued.has(resolved)) {
			continue;
		}
		queued.add(resolved);
		const entry = packages[resolved];
		const version = entry.version || '';
		const license = entry.license || REVIEWED_LICENCE_EXPRESSIONS.get(`${ name }@${ version }`);
		if (!license) {
			missing.push({ name, version });
		}
		found.set(`${ name }@${ version }`, {
			name,
			version,
			license: license || '',
			installPath: resolved,
		});
		// Peer dependencies are provided by WordPress or the host page and
		// are not bundled, so they are not followed here.
		for (const dep of Object.keys(entry.dependencies || {})) {
			queue.push([dep, resolved]);
		}
		for (const dep of Object.keys(entry.optionalDependencies || {})) {
			queue.push([dep, resolved]);
		}
	}
	if (missing.length) {
		throw missingLicenceError('JavaScript', missing);
	}
	return [...found.values()].sort((a, b) => a.name.localeCompare(b.name) || a.version.localeCompare(b.version));
}

export function productionComposerPackages(composerLock) {
	const missing = [];
	const packages = (composerLock.packages || []).map((entry) => {
		const license = (entry.license || []).join(', ');
		if (!license) {
			missing.push({ name: entry.name, version: entry.version || '' });
		}
		return {
			name: entry.name,
			version: entry.version || '',
			license,
			installPath: `vendor/${ entry.name }`,
		};
	});
	if (missing.length) {
		throw missingLicenceError('PHP', missing);
	}
	return packages.sort((a, b) => a.name.localeCompare(b.name) || a.version.localeCompare(b.version));
}

const LICENCE_FILE_PATTERN = /^(licen[cs]e|copying|notice)(?:[-._][a-z0-9]+)*$/i;
const LICENCE_FILE_EXCLUDED_EXTENSIONS = /\.(?:js|mjs|cjs|ts|json)$/i;

export function licenceFileNames(entries) {
	return entries
		.filter((entry) => LICENCE_FILE_PATTERN.test(entry) && !LICENCE_FILE_EXCLUDED_EXTENSIONS.test(entry))
		.sort((a, b) => a.localeCompare(b));
}

function normaliseLicenceText(text) {
	return text.replace(/\r\n?/g, '\n').trim() + '\n';
}

// Reads each package's licence text(s) from its installed copy below
// rootDir. Returns a Map keyed by "name@version" whose values are lists
// of { file, text } blocks. Throws, listing every offender, when an
// installed copy is absent (run `npm ci` and `composer install` first)
// or carries no licence text and no reviewed text covers it.
export function loadLicenceTexts(rootDir, npmPackages, composerPackages) {
	const texts = new Map();
	const missing = [];
	for (const pkg of [...composerPackages, ...npmPackages]) {
		const key = `${ pkg.name }@${ pkg.version }`;
		const directory = path.join(rootDir, pkg.installPath);
		let blocks = [];
		if (existsSync(directory)) {
			blocks = licenceFileNames(readdirSync(directory))
				.map((file) => ({ file, text: normaliseLicenceText(readFileSync(path.join(directory, file), 'utf8')) }))
				.filter((block) => block.text.trim().length > 0);
		}
		if (!blocks.length) {
			blocks = REVIEWED_LICENCE_TEXTS.get(key) || [];
		}
		if (!blocks.length) {
			missing.push(pkg);
			continue;
		}
		texts.set(key, blocks);
	}
	if (missing.length) {
		const list = missing.map((pkg) => `${ pkg.name }@${ pkg.version }`).join(', ');
		throw new Error(
			`No licence text found for production package(s): ${ list }. ` +
			'Run `npm ci` and `composer install` so the installed copies are present, ' +
			'or add a reviewed licence text in scripts/generate-third-party-notices.mjs.'
		);
	}
	return texts;
}

function fenceFor(text) {
	let longest = 0;
	for (const match of text.matchAll(/`+/g)) {
		longest = Math.max(longest, match[0].length);
	}
	return '`'.repeat(Math.max(3, longest + 1));
}

function licenceTextSection(title, packages, licenceTexts) {
	const lines = [`## ${ title }`, ''];
	for (const pkg of packages) {
		const blocks = licenceTexts?.get(`${ pkg.name }@${ pkg.version }`) || [];
		lines.push(`### ${ pkg.name }@${ pkg.version } (${ escapeCell(pkg.license) })`, '');
		for (const block of blocks) {
			const fence = fenceFor(block.text);
			lines.push(`\`${ escapeCell(block.file) }\`:`, '', fence + 'text', block.text.trimEnd(), fence, '');
		}
	}
	return lines;
}

export function renderNotices(composerLock, packageLock, packageJson, licenceTexts) {
	const composerPackages = productionComposerPackages(composerLock);
	const npmPackages = productionNpmPackages(packageLock, packageJson);
	const lines = [
		'# Third-party notices',
		'',
		'Pandatask is distributed under the terms in `LICENSE` (GPL-3.0-or-later).',
		'The components below keep their own licences; this file records them for',
		'the copies shipped in the plugin package.',
		'',
		'This file is generated from `composer.lock` and `package-lock.json` by',
		'`npm run notices:generate` (after `npm ci` and `composer install`, so the',
		'licence texts can be read from the installed copies). Do not edit it by',
		'hand. Run `npm run check:notices` to verify that it is up to date.',
		'',
		'## PHP packages',
		'',
		'Production entries from `composer.lock` (development packages from',
		'`packages-dev` are not shipped).',
		'',
		'| Package | Version | Licence |',
		'|---|---|---|',
	];
	for (const pkg of composerPackages) {
		lines.push(`| ${ escapeCell(pkg.name) } | ${ escapeCell(pkg.version) } | ${ escapeCell(pkg.license) } |`);
	}
	lines.push(
		'',
		'## JavaScript packages',
		'',
		'Production dependencies from `package-lock.json`, resolved from the root',
		'`dependencies` in `package.json`. These are the packages bundled into',
		'the files under `build/`; every JavaScript file there carries a banner',
		'pointing to this file, and bundles whose code carried licence comments',
		'also carry a `*.LICENSE.txt` file beside them with those comments.',
		'',
		'| Package | Version | Licence |',
		'|---|---|---|'
	);
	for (const pkg of npmPackages) {
		lines.push(`| ${ escapeCell(pkg.name) } | ${ escapeCell(pkg.version) } | ${ escapeCell(pkg.license) } |`);
	}
	if (licenceTexts) {
		lines.push(
			'',
			'## Licence texts',
			'',
			'The licence text of each package above, as shipped with the installed',
			'copy (under `vendor/` for PHP packages and `node_modules/` for',
			'JavaScript packages). Where a package ships several licence files,',
			'each one is reproduced in full.'
		);
		lines.push(...licenceTextSection('PHP packages', composerPackages, licenceTexts));
		lines.push(...licenceTextSection('JavaScript packages', npmPackages, licenceTexts));
	}
	lines.push('');
	return lines.join('\n');
}

async function main() {
	const [composerLock, packageLock, packageJson] = await Promise.all([
		readFile(new URL('composer.lock', root), 'utf8').then(JSON.parse),
		readFile(new URL('package-lock.json', root), 'utf8').then(JSON.parse),
		readFile(new URL('package.json', root), 'utf8').then(JSON.parse),
	]);
	const rootDir = fileURLToPath(root);
	let rendered;
	try {
		rendered = renderNotices(
			composerLock,
			packageLock,
			packageJson,
			loadLicenceTexts(
				rootDir,
				productionNpmPackages(packageLock, packageJson),
				productionComposerPackages(composerLock)
			)
		);
	} catch (error) {
		console.error(error.message);
		process.exitCode = 1;
		return;
	}
	if (process.argv.includes('--check')) {
		const current = await readFile(target, 'utf8').catch(() => '');
		if (current !== rendered) {
			console.error('THIRD-PARTY-NOTICES.md is stale. Run `npm run notices:generate`.');
			process.exitCode = 1;
		} else {
			console.log('THIRD-PARTY-NOTICES.md is up to date.');
		}
		return;
	}
	await writeFile(target, rendered);
	console.log(`Wrote ${ path.relative(process.cwd(), fileURLToPath(target)) }.`);
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	await main();
}
