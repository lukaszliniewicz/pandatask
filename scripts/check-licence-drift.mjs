#!/usr/bin/env node
// Licence drift check (Q-02, X02-08): fails when a bundled package or
// its licence changes without the notices following. It verifies that
//   - THIRD-PARTY-NOTICES.md matches a fresh render from the lockfiles
//     and the installed copies under node_modules/ and vendor/;
//   - desktop/THIRD_PARTY_NOTICES.md lists the desktop lockfile
//     packages it should (every production npm package, with a licence
//     text section, and Rust rows that exist in Cargo.lock), including
//     the MPL-2.0 text for option-ext;
//   - versioned @license banners in build/*.LICENSE.txt name the
//     versions the lockfile resolves (the stale DOMPurify 3.4.17 build
//     behind a 3.5.1 lockfile is the case this catches); and
//   - every JavaScript file in build/ either has its extracted
//     *.LICENSE.txt beside it or carries a banner pointing at
//     THIRD-PARTY-NOTICES.md.
// The build checks read whatever build/ currently holds: run before a
// build they audit the committed output, run after one they audit the
// fresh output.
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import {
	loadLicenceTexts,
	productionComposerPackages,
	productionNpmPackages,
	renderNotices,
} from './generate-third-party-notices.mjs';

const BANNER_PATTERN = /@license\s+([A-Za-z@][A-Za-z0-9@/_.\-]*)\s+v?(\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.\-]+)?)/g;

export function parseVersionedLicenceBanners(text) {
	const banners = [];
	for (const match of text.matchAll(BANNER_PATTERN)) {
		banners.push({ name: match[1], version: match[2] });
	}
	return banners;
}

// productionVersions maps a lowercased package name to the set of
// versions the lockfile resolves in production. Banners naming a
// package the lockfile does not bundle (Pandatask's own licence line,
// React's versionless banner) are ignored.
export function checkBuildLicenceBanners(buildDir, productionVersions) {
	const problems = [];
	if (!existsSync(buildDir)) {
		return [`build directory is missing: ${ buildDir }`];
	}
	for (const file of readdirSync(buildDir).filter((name) => name.endsWith('.LICENSE.txt')).sort()) {
		const text = readFileSync(path.join(buildDir, file), 'utf8');
		for (const banner of parseVersionedLicenceBanners(text)) {
			const locked = productionVersions.get(banner.name.toLowerCase());
			if (locked && !locked.has(banner.version)) {
				problems.push(
					`${ file }: @license banner names ${ banner.name } ${ banner.version }, ` +
					`but the lockfile resolves ${ [...locked].join(', ') }`
				);
			}
		}
	}
	return problems;
}

export function checkChunkLicenceCoverage(buildDir) {
	const problems = [];
	if (!existsSync(buildDir)) {
		return [`build directory is missing: ${ buildDir }`];
	}
	const files = new Set(readdirSync(buildDir));
	for (const file of [...files].filter((name) => name.endsWith('.js')).sort()) {
		if (files.has(`${ file }.LICENSE.txt`)) {
			continue;
		}
		const head = readFileSync(path.join(buildDir, file), 'utf8').slice(0, 4096);
		if (!head.includes('THIRD-PARTY-NOTICES.md')) {
			problems.push(`${ file }: no ${ file }.LICENSE.txt and no banner pointing at THIRD-PARTY-NOTICES.md`);
		}
	}
	return problems;
}

export function checkRootNotices(rootDir) {
	const readJson = (name) => JSON.parse(readFileSync(path.join(rootDir, name), 'utf8'));
	try {
		const composerLock = readJson('composer.lock');
		const packageLock = readJson('package-lock.json');
		const packageJson = readJson('package.json');
		const rendered = renderNotices(
			composerLock,
			packageLock,
			packageJson,
			loadLicenceTexts(
				rootDir,
				productionNpmPackages(packageLock, packageJson),
				productionComposerPackages(composerLock)
			)
		);
		const committed = readFileSync(path.join(rootDir, 'THIRD-PARTY-NOTICES.md'), 'utf8');
		if (committed !== rendered) {
			return ['THIRD-PARTY-NOTICES.md is stale against the lockfiles. Run `npm run notices:generate`.'];
		}
		return [];
	} catch (error) {
		return [`THIRD-PARTY-NOTICES.md cannot be verified: ${ error.message }`];
	}
}

function parseCargoLockPackages(text) {
	const packages = new Set();
	for (const block of text.split('[[package]]').slice(1)) {
		const name = block.match(/^name = "([^"]+)"/m)?.[1];
		const version = block.match(/^version = "([^"]+)"/m)?.[1];
		if (name && version) {
			packages.add(`${ name }@${ version }`);
		}
	}
	return packages;
}

function tableRowsBetween(text, startMarker, endMarker) {
	const section = text.slice(text.indexOf(startMarker), endMarker ? text.indexOf(endMarker) : undefined);
	const rows = [];
	for (const line of section.split('\n')) {
		const match = line.match(/^\| ([^|]+) \| ([^|]+) \| ([^|]+) \|$/);
		if (match && match[1] !== 'Package' && !match[1].startsWith('---')) {
			rows.push({ name: match[1], version: match[2], licence: match[3] });
		}
	}
	return rows;
}

export function appendixSection(text, heading) {
	const start = text.indexOf(heading);
	if (start === -1) {
		return null;
	}
	const rest = text.slice(start + heading.length);
	const next = rest.search(/\n#{3,4} /);
	return next === -1 ? rest : rest.slice(0, next);
}

export function checkDesktopNotices(rootDir) {
	const problems = [];
	const desktopDir = path.join(rootDir, 'desktop');
	const noticesPath = path.join(desktopDir, 'THIRD_PARTY_NOTICES.md');
	if (!existsSync(noticesPath)) {
		return ['desktop/THIRD_PARTY_NOTICES.md is missing'];
	}
	const notices = readFileSync(noticesPath, 'utf8');
	if (notices.includes('Not recorded')) {
		problems.push('desktop/THIRD_PARTY_NOTICES.md records a missing licence with a Not recorded fallback');
	}
	// npm production packages, from the desktop lockfile alone.
	try {
		const desktopLock = JSON.parse(readFileSync(path.join(desktopDir, 'package-lock.json'), 'utf8'));
		const desktopPackageJson = JSON.parse(readFileSync(path.join(desktopDir, 'package.json'), 'utf8'));
		for (const pkg of productionNpmPackages(desktopLock, desktopPackageJson)) {
			const heading = `### ${ pkg.name }@${ pkg.version } (`;
			if (!notices.includes(`| ${ pkg.name } | ${ pkg.version } |`)) {
				problems.push(`desktop notices miss npm package ${ pkg.name }@${ pkg.version }`);
			}
			if (!notices.includes(heading)) {
				problems.push(`desktop notices have no licence text section for ${ pkg.name }@${ pkg.version }`);
			}
		}
	} catch (error) {
		problems.push(`desktop npm notices cannot be verified: ${ error.message }`);
	}
	// Rust rows must exist in Cargo.lock, each with a licence text
	// section; rows joined by AND need every component text present,
	// which the section carries in full.
	const cargoPackages = parseCargoLockPackages(readFileSync(path.join(desktopDir, 'src-tauri', 'Cargo.lock'), 'utf8'));
	for (const row of tableRowsBetween(notices, '## Rust dependencies', '## npm production dependencies')) {
		const key = `${ row.name }@${ row.version }`;
		if (!cargoPackages.has(key)) {
			problems.push(`desktop notices list Rust package ${ key } which is not in Cargo.lock`);
		}
		const section = appendixSection(notices, `### ${ row.name }@${ row.version } (`);
		if (section === null) {
			problems.push(`desktop notices have no licence text section for Rust package ${ key }`);
		} else if (section.trim().length < 40) {
			problems.push(`desktop notices licence text section for ${ key } is empty`);
		}
		if (row.name === 'option-ext') {
			if (row.licence !== 'MPL-2.0') {
				problems.push(`option-ext row must record MPL-2.0, found ${ row.licence }`);
			}
			if (section !== null && !section.includes('Mozilla Public License Version 2.0')) {
				problems.push('option-ext licence text section must contain the MPL-2.0 text');
			}
		}
	}
	return problems;
}

export function productionVersionsFromLock(packageLock, packageJson) {
	const versions = new Map();
	for (const pkg of productionNpmPackages(packageLock, packageJson)) {
		const key = pkg.name.toLowerCase();
		if (!versions.has(key)) {
			versions.set(key, new Set());
		}
		versions.get(key).add(pkg.version);
	}
	return versions;
}

function main() {
	const rootDir = fileURLToPath(new URL('../', import.meta.url));
	const buildDir = path.join(rootDir, 'build');
	const packageLock = JSON.parse(readFileSync(path.join(rootDir, 'package-lock.json'), 'utf8'));
	const packageJson = JSON.parse(readFileSync(path.join(rootDir, 'package.json'), 'utf8'));
	const checks = [
		['plugin notices match the lockfiles', () => checkRootNotices(rootDir)],
		['desktop notices match the desktop lockfiles', () => checkDesktopNotices(rootDir)],
		['build licence banners match the locked versions', () => checkBuildLicenceBanners(buildDir, productionVersionsFromLock(packageLock, packageJson))],
		['every JS chunk carries a licence file or banner', () => checkChunkLicenceCoverage(buildDir)],
	];
	let failed = false;
	for (const [label, run] of checks) {
		let problems;
		try {
			problems = run();
		} catch (error) {
			problems = [error.message];
		}
		if (problems.length) {
			failed = true;
			console.error(`FAIL ${ label }:`);
			for (const problem of problems) {
				console.error(`  - ${ problem }`);
			}
		} else {
			console.log(`PASS ${ label }`);
		}
	}
	if (failed) {
		process.exitCode = 1;
	}
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	main();
}
