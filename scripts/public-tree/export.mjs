#!/usr/bin/env node
// Builds the public source tree from a committed ref (never from the
// working tree) into a directory given on the command line.
//
//   node scripts/public-tree/export.mjs <dest-dir> [ref]
//
// The ref defaults to HEAD. Content comes from git ls-tree / git show at
// that ref; only this tooling (exclude.txt, allowlist.txt, the optional
// private-patterns.json and the optional workflow templates beside this
// script) is read from disk, so the tooling can bootstrap itself in the
// commit that introduces it.
//
// Paths in exclude.txt are left out. Workflow templates beside this script
// (workflows/release.yml, workflows/standalone.yml) are placed at
// .github/workflows/ in the exported tree, and the desktop staged release
// workflow (desktop/.github-workflows/release.yml in the ref) is installed
// there as desktop-capture-release.yml; the staged copy itself is excluded.
// In the private tree a missing or unreadable template fails the export.
// In the public tree the templates are absent and the workflows already
// sit at .github/workflows/ in the ref; the export keeps them and says so.
// The desktop client and the browser extension are part of the public tree
// (decision D10); this script enumerates the tree itself, and .gitattributes
// no longer export-ignores desktop/ for git archive (X03-02).
//
// The exported package.json is rewritten first: script arguments naming
// excluded tests/ or scripts/ paths are dropped, and a script left with
// nothing to run (or one that only calls a removed script through
// `npm run`) is removed. Without this the public tree's npm test would
// name files the export deliberately leaves out.
//
// The exported tree carries neutral placeholder identities, never the
// IARF build identities (O-05): the browser extension gets an
// @example.invalid ID with no update URL, and the desktop client gets
// PLACEHOLDER_DESKTOP_IDENTITY with every derived copy (Tauri config,
// npm manifests, shell scripts, KWin rule) rewritten to match. Signed
// release packaging refuses to run while a placeholder is in place; a
// local development build with placeholders installs as a separate app.
//
// After writing the tree the script checks the export and fails (exit 1)
// on: an excluded path present; a home path (/home/, Windows, macOS or
// tilde-user forms); a personal email address; an absolute symlink or
// one resolving outside the tree; a package.json script naming a source
// path missing from the exported tree; or a file over 1 MiB that is not
// a known asset. When private-patterns.json is present beside this script
// (the private tree), it also fails on private client identities, hosts,
// SSH aliases, private repository names, maintainer and real group names,
// and host appearance names or files. Without that file (the exported
// tree) the script says so on one line and runs only the generic checks.
// It then reports iarf / IARF occurrence counts per path without failing
// (report only).
//
//   node scripts/public-tree/export.mjs --check <dir>
//
// re-runs the checks against an already exported tree.
import { execFile } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { chmod, lstat, mkdir, readdir, readFile, readlink, rm, stat, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import {
	checkDesktopIdentity,
	PLACEHOLDER_DESKTOP_IDENTITY,
	syncDesktopIdentity,
} from '../../desktop/scripts/sync-identity.mjs';

const execFileAsync = promisify(execFile);
const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(scriptDir, '..', '..');
const PRIVATE_PATTERNS_PATH = path.join(scriptDir, 'private-patterns.json');

// Private check patterns live beside this script in a data file that the
// public export leaves out. When it is present (the private tree) every
// check runs; when it is absent (the exported tree) the script prints one
// line and runs only the generic checks.
function loadPrivatePatterns() {
	let text;
	try {
		text = readFileSync(PRIVATE_PATTERNS_PATH, 'utf8');
	} catch (error) {
		if (error.code === 'ENOENT') {
			return null;
		}
		throw new Error(`Private content-pattern file is unreadable (${ PRIVATE_PATTERNS_PATH }): ${ error.message }`);
	}
	try {
		return JSON.parse(text);
	} catch (error) {
		throw new Error(`Private content-pattern file is not valid JSON (${ PRIVATE_PATTERNS_PATH }): ${ error.message }`);
	}
}

function compilePrivateChecks(entries, field) {
	if (!Array.isArray(entries)) {
		throw new Error(`Private content-pattern file field "${ field }" must be an array.`);
	}
	return entries.map((check) => {
		if (!check || typeof check.kind !== 'string' || typeof check.source !== 'string') {
			throw new Error(`Every entry in private content-pattern file field "${ field }" needs a kind and source.`);
		}
		return { ...check, regex: new RegExp(check.source, check.flags ?? '') };
	});
}

const PRIVATE_PATTERNS = loadPrivatePatterns();
const PRIVATE_PATTERNS_AVAILABLE = PRIVATE_PATTERNS !== null;
const PRIVATE_PATTERNS_NOTICE = PRIVATE_PATTERNS_AVAILABLE
	? null
	: 'Private content-pattern file scripts/public-tree/private-patterns.json is not present; running generic public-tree checks only.';
const PRIVATE_FAILING_CHECKS = compilePrivateChecks(PRIVATE_PATTERNS?.checks ?? [], 'checks');
const PRIVATE_APPEARANCE_CHECKS = compilePrivateChecks(PRIVATE_PATTERNS?.appearanceChecks ?? [], 'appearanceChecks');
const HOST_APPEARANCE_PATH = PRIVATE_PATTERNS?.appearancePath ?? null;

// Files over 1 MiB that are known assets: the npm lockfile, the
// WordPress coding-standards baseline (relative file paths and hashes
// only; it names no private paths, which the checks below also verify),
// and the desktop third-party notices, which reproduce full upstream
// licence texts (Q-02) and so pass 1 MiB.
export const KNOWN_LARGE_FILES = new Set([
	'package-lock.json',
	'desktop/THIRD_PARTY_NOTICES.md',
	'quality-baselines/wpcs.json',
]);

// Neutral extension identity for the public tree (O-05). The empty
// updateUrl and xpiBaseUrl mean the manifest carries no update_url, so a
// placeholder build never phones an update host; signed-release
// preparation refuses this shape outright.
export const PLACEHOLDER_EXTENSION_IDENTITY = Object.freeze({
	id: 'pandatask-quick-capture@example.invalid',
	updateUrl: '',
	xpiBaseUrl: '',
});

export { PLACEHOLDER_DESKTOP_IDENTITY };

async function readJsonFile(absolutePath) {
	return JSON.parse(await readFile(absolutePath, 'utf8'));
}

async function writeJsonFile(absolutePath, value) {
	await writeFile(absolutePath, `${JSON.stringify(value, null, 2)}\n`);
}

// Replaces both client identity files in an exported tree with their
// placeholders and rewrites every derived desktop copy to match. Also
// drops the upstream provenance record if a tree still carries it: it
// names the private repository the code was adopted from.
export async function rewriteIdentitiesForPublicTree(destDir) {
	const extensionDir = path.join(destDir, 'browser-extension');
	await writeJsonFile(path.join(extensionDir, 'identity.json'), PLACEHOLDER_EXTENSION_IDENTITY);
	const manifestPath = path.join(extensionDir, 'manifest.json');
	const manifest = await readJsonFile(manifestPath);
	const gecko = manifest.browser_specific_settings?.gecko;
	if (gecko && typeof gecko === 'object') {
		gecko.id = PLACEHOLDER_EXTENSION_IDENTITY.id;
		delete gecko.update_url;
	}
	await writeJsonFile(manifestPath, manifest);

	await rm(path.join(destDir, 'desktop', 'upstream-provenance.json'), { force: true });
	await writeJsonFile(path.join(destDir, 'desktop', 'identity.json'), PLACEHOLDER_DESKTOP_IDENTITY);
	await syncDesktopIdentity(path.join(destDir, 'desktop'), PLACEHOLDER_DESKTOP_IDENTITY);

	// The desktop isolation check carries the exact IARF values in a
	// marked block that only the private build runs. Strip it so the
	// public source never names the IARF client identity; the scan below
	// fails the export if any other copy survives anywhere.
	const isolationPath = path.join(destDir, 'desktop', 'scripts', 'check-isolation.mjs');
	try {
		const isolationText = await readFile(isolationPath, 'utf8');
		await writeFile(isolationPath, stripPublicTreeBlocks(isolationText));
	} catch (error) {
		if (error.code !== 'ENOENT') {
			throw error;
		}
	}
}

// Removes every block between a public-tree-strip-start marker line and
// its public-tree-strip-end marker line (both lines included). Exported
// for the checker tests; nested or unterminated blocks fail loudly.
export function stripPublicTreeBlocks(text) {
	const kept = [];
	let stripping = false;
	for (const line of text.split('\n')) {
		if (line.includes('public-tree-strip-start')) {
			if (stripping) {
				throw new Error('Nested public-tree-strip-start marker.');
			}
			stripping = true;
			continue;
		}
		if (line.includes('public-tree-strip-end')) {
			if (!stripping) {
				throw new Error('public-tree-strip-end marker without a start.');
			}
			stripping = false;
			continue;
		}
		if (!stripping) {
			kept.push(line);
		}
	}
	if (stripping) {
		throw new Error('Unterminated public-tree-strip block.');
	}
	return kept.join('\n');
}

// Failing findings for any identity file in a tree that is not carrying
// the public placeholders. Used after an export and by --check, so a
// hand-assembled tree with the IARF identities fails the same way.
export async function publicIdentityFailures(rootDir) {
	const failures = [];
	const describe = (kind, detail) => failures.push({ path: kind, kind: detail, lines: [] });

	let extensionIdentity = null;
	try {
		extensionIdentity = await readJsonFile(path.join(rootDir, 'browser-extension', 'identity.json'));
	} catch {
		describe('browser-extension/identity.json', 'placeholder identity missing or unreadable');
	}
	if (extensionIdentity) {
		if (extensionIdentity.id !== PLACEHOLDER_EXTENSION_IDENTITY.id
			|| extensionIdentity.updateUrl !== ''
			|| extensionIdentity.xpiBaseUrl !== '') {
			describe('browser-extension/identity.json', 'does not carry the placeholder extension identity');
		}
	}
	try {
		const manifest = await readJsonFile(path.join(rootDir, 'browser-extension', 'manifest.json'));
		const gecko = manifest.browser_specific_settings?.gecko;
		if (!gecko || gecko.id !== PLACEHOLDER_EXTENSION_IDENTITY.id || gecko.update_url !== undefined) {
			describe('browser-extension/manifest.json', 'does not carry the placeholder extension identity');
		}
	} catch {
		describe('browser-extension/manifest.json', 'placeholder identity check failed (unreadable)');
	}

	const desktopDir = path.join(rootDir, 'desktop');
	let desktopIdentity = null;
	try {
		desktopIdentity = await readJsonFile(path.join(desktopDir, 'identity.json'));
	} catch {
		describe('desktop/identity.json', 'placeholder identity missing or unreadable');
	}
	if (desktopIdentity) {
		const same = (['appId', 'productName', 'npmPackageName', 'keyringService', 'dbusSourceInterface'])
			.every((field) => desktopIdentity[field] === PLACEHOLDER_DESKTOP_IDENTITY[field]);
		if (!same) {
			describe('desktop/identity.json', 'does not carry the placeholder desktop identity');
		} else {
			for (const mismatch of await checkDesktopIdentity(desktopDir, PLACEHOLDER_DESKTOP_IDENTITY)) {
				describe('desktop/identity.json', `derived copy disagrees with the placeholder identity: ${mismatch}`);
			}
		}
	}
	return failures;
}

// Generic checks run in every tree. The private-tree checks (maintainer and
// group names, client identities, hosts, SSH aliases, private repository
// names, host appearance names or files) come from private-patterns.json
// beside this script; the public export leaves that file out (O-05).
const GENERIC_FAILING_CHECKS = [
	{ kind: '/home/ path', regex: /\/home\/[A-Za-z0-9._-]+/ },
	{ kind: 'Windows home path', regex: /\b[A-Za-z]:\\Users\\[A-Za-z0-9._-]+/ },
	{ kind: 'macOS home path', regex: /\/Users\/[A-Za-z0-9._-]+/ },
	// A named user's tilde path (~someone/...). A bare ~/ names no one.
	{ kind: 'tilde home path', regex: /(?:^|[\s'":=])~[A-Za-z][A-Za-z0-9._-]*\// },
];

const FAILING_CHECKS = [...GENERIC_FAILING_CHECKS, ...PRIVATE_FAILING_CHECKS];

function appearanceFailures(relPath, text) {
	const failures = [];
	const lines = text.split('\n');
	for (const check of PRIVATE_APPEARANCE_CHECKS) {
		const hits = [];
		lines.forEach((line, index) => {
			if (check.regex.test(line)) hits.push(index + 1);
		});
		if (hits.length) failures.push({ path: relPath, kind: check.kind, lines: hits });
	}
	return failures;
}

export function parsePatterns(text) {
	return text
		.split('\n')
		.map((line) => line.split('#')[0].trim().replace(/^!/, ''))
		.filter(Boolean);
}

// Allow-list lines starting with ! exempt a path from every failing
// content check (only for the checker files themselves, which must name
// the forbidden patterns to work). Other allow-listed paths are exempt
// only from checks marked allowListedPaths.
export function parseAllowlist(text) {
	const all = [];
	const fullyExempt = [];
	for (const raw of text.split('\n')) {
		const line = raw.split('#')[0].trim();
		if (!line) {
			continue;
		}
		if (line.startsWith('!')) {
			fullyExempt.push(line.slice(1));
			all.push(line.slice(1));
		} else {
			all.push(line);
		}
	}
	return { all, fullyExempt };
}

function segmentToRegExpSource(segment) {
	let source = '';
	for (const char of segment) {
		if (char === '*') {
			source += '[^/]*';
		} else if (char === '?') {
			source += '[^/]';
		} else {
			source += char.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		}
	}
	return source;
}

export function matchesPattern(pattern, relPath) {
	const dirOnly = pattern.endsWith('/');
	const body = dirOnly ? pattern.slice(0, -1) : pattern;
	if (!body.includes('/')) {
		const regex = new RegExp(`^${ segmentToRegExpSource(body) }$`);
		const segments = relPath.split('/');
		// A directory pattern matches any directory segment; any other
		// pattern matches the basename.
		const candidates = dirOnly ? segments.slice(0, -1) : [segments[segments.length - 1]];
		return candidates.some((segment) => regex.test(segment));
	}
	const source = body
		.split('/')
		.map((segment) => (segment === '**' ? '.*' : segmentToRegExpSource(segment)))
		.join('/');
	const regex = new RegExp(`^${ source }${ dirOnly ? '(?:/.*)?$' : '$' }`);
	return regex.test(relPath);
}

export function matchesAny(patterns, relPath) {
	return patterns.some((pattern) => matchesPattern(pattern, relPath));
}

// Personal email addresses must not appear in the public tree (the
// maintainer's rule, 16 December). The check matches email-like tokens and fails on any
// whose domain is not reserved for documentation or tests. It is not a
// FAILING_CHECKS regex because the verdict depends on the domain, so
// scanText applies it separately below. The reserved domains are the
// only addresses this checker names.
const EMAIL_TOKEN_SOURCE = '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}';
const RESERVED_EMAIL_DOMAINS = ['example.com', 'example.org', 'example.net'];
const RESERVED_EMAIL_SUFFIXES = ['.test', '.invalid', '.example', '.localhost', '.local'];
const FILE_EXTENSION_TLDS = new Set([
	'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico', 'css', 'js', 'mjs', 'ts',
	'json', 'md', 'txt', 'html', 'htm', 'pdf', 'zip', 'gz', 'woff', 'woff2', 'ttf', 'eot',
]);

export function isReservedEmailDomain(domain) {
	const lowered = domain.toLowerCase();
	return RESERVED_EMAIL_DOMAINS.some((reserved) => lowered === reserved || lowered.endsWith(`.${reserved}`))
		|| RESERVED_EMAIL_SUFFIXES.some((suffix) => lowered.endsWith(suffix));
}

export function isEmailExemptPath(relPath) {
	const segments = relPath.split('/');
	const base = segments[segments.length - 1];
	if (base === 'composer.lock' || base === 'package-lock.json') {
		return true;
	}
	// The notices files reproduce upstream licence texts verbatim (Q-02),
	// including their authors' published licence contact addresses; the
	// generator embeds some of those same texts. These are already
	// public licence texts, not private addresses.
	if (/\.LICENSE\.txt$/i.test(base) || /^THIRD[-_]PARTY/i.test(base)) {
		return true;
	}
	if (relPath === 'scripts/generate-third-party-notices.mjs') {
		return true;
	}
	return segments.some((segment) => segment.toLowerCase() === 'licenses');
}

function emailHitLines(lines, relPath = '') {
	const tokenPattern = new RegExp(EMAIL_TOKEN_SOURCE, 'g');
	const hits = [];
	lines.forEach((line, index) => {
		tokenPattern.lastIndex = 0;
		for (const match of line.matchAll(tokenPattern)) {
			const token = match[0];
			// Image density names (128x128@2x.png and friends) are file
			// names, not addresses.
			if (/@\d+x/i.test(token)) {
				continue;
			}
			// Gettext header placeholders in catalogues are not contact addresses.
			if (/\.(?:pot|po)$/i.test(relPath)
				&& ((token === 'LL@li.org' && /Language-Team:\s*LANGUAGE\s*<LL@li\.org>/.test(line))
					|| (token === 'EMAIL@ADDRESS' && /Last-Translator:\s*FULL NAME\s*<EMAIL@ADDRESS>/.test(line)))) {
				continue;
			}
			const domain = token.slice(token.indexOf('@') + 1).toLowerCase();
			const tld = domain.slice(domain.lastIndexOf('.') + 1);
			if (FILE_EXTENSION_TLDS.has(tld)) {
				continue;
			}
			if (!isReservedEmailDomain(domain)) {
				hits.push(index + 1);
				break;
			}
		}
	});
	return hits;
}

// Drops POT entries whose source references all match an exclude pattern,
// keeping reference-less entries (the header) and a trailing newline.
export function filterPotForPublicTree(text, excludePatterns) {
	const entries = [];
	let lines = [];
	const flush = () => {
		if (lines.length) entries.push(lines.join('\n'));
		lines = [];
	};
	for (const line of text.split('\n')) {
		if (line === '') flush();
		else lines.push(line);
	}
	flush();
	const kept = [];
	for (const entry of entries) {
		const references = [];
		for (const line of entry.split('\n')) {
			if (!line.startsWith('#:')) continue;
			for (const token of line.slice(2).trim().split(/\s+/).filter(Boolean)) {
				references.push(token.replace(/:\d+$/, ''));
			}
		}
		// The header entry has no references, so it is always kept.
		if (references.length > 0 && references.every((reference) => matchesAny(excludePatterns, reference))) {
			continue;
		}
		kept.push(entry);
	}
	return kept.length ? `${kept.join('\n\n')}\n` : '';
}

export function scanText(relPath, text, { allowListed = false, fullyExempt = false } = {}) {
	if (fullyExempt) {
		return [];
	}
	const failures = [];
	const lines = text.split('\n');
	for (const check of FAILING_CHECKS) {
		if (check.allowListedPaths && allowListed) {
			continue;
		}
		const hits = [];
		lines.forEach((line, index) => {
			if (check.regex.test(line)) {
				hits.push(index + 1);
			}
		});
		if (hits.length) {
			failures.push({ path: relPath, kind: check.kind, lines: hits });
		}
	}
	if (!isEmailExemptPath(relPath)) {
		const hits = emailHitLines(lines, relPath);
		if (hits.length) {
			failures.push({ path: relPath, kind: 'email address', lines: hits });
		}
	}
	failures.push(...appearanceFailures(relPath, text));
	return failures;
}

// Extensions whose bytes are never scanned as text. Replaces the old
// "a NUL in the first 8 KiB means binary" rule, which let UTF-16 text and
// any text file with an early NUL evade every content check (X04-02).
// Every other file is decoded (UTF-16 BOM files included) and scanned.
export const BINARY_EXTENSIONS = new Set([
	'bin', 'eot', 'gif', 'gz', 'ico', 'icns', 'jpeg', 'jpg', 'mp3', 'mp4', 'otf',
	'pdf', 'png', 'tgz', 'ttf', 'wav', 'webp', 'woff', 'woff2', 'zip',
]);

function decodeText(buffer) {
	if (buffer.length >= 2 && buffer[0] === 0xff && buffer[1] === 0xfe) {
		return new TextDecoder('utf-16le').decode(buffer);
	}
	if (buffer.length >= 2 && buffer[0] === 0xfe && buffer[1] === 0xff) {
		return new TextDecoder('utf-16be').decode(buffer);
	}
	return buffer.toString('utf8');
}

export async function scanTree(rootDir, relFiles, { excludePatterns = [], allowPatterns = [], fullyExemptPatterns = [] } = {}) {
	const failures = [];
	const counts = [];
	for (const relPath of [...relFiles].sort()) {
		const absolute = path.join(rootDir, relPath);
		if (matchesAny(excludePatterns, relPath)) {
			failures.push({ path: relPath, kind: 'excluded path present', lines: [] });
			continue;
		}
		if (HOST_APPEARANCE_PATH !== null && relPath.split('/').some((segment) => segment.includes(HOST_APPEARANCE_PATH))) {
			failures.push({ path: relPath, kind: 'host appearance file present', lines: [] });
		}
		const info = await lstat(absolute);
		const allowListed = matchesAny(allowPatterns, relPath);
		const fullyExempt = matchesAny(fullyExemptPatterns, relPath);
		if (info.isSymbolicLink()) {
			// Refuse absolute targets and targets that resolve outside the
			// tree; scan the target string itself, which is what would be
			// published, and never follow the link to read another file.
			const target = await readlink(absolute);
			if (path.isAbsolute(target)) {
				failures.push({ path: relPath, kind: `absolute symlink (${ target })`, lines: [] });
			} else {
				const resolved = path.resolve(rootDir, path.dirname(relPath), target);
				const relative = path.relative(path.resolve(rootDir), resolved);
				if (relative.startsWith('..') || path.isAbsolute(relative)) {
					failures.push({ path: relPath, kind: `symlink escapes tree (${ target })`, lines: [] });
				}
			}
			failures.push(...scanText(relPath, target, { allowListed, fullyExempt }));
			continue;
		}
		const { size } = info;
		if (size > 1024 * 1024 && !KNOWN_LARGE_FILES.has(relPath)) {
			failures.push({ path: relPath, kind: `file over 1 MiB (${ Math.round(size / 1024) } KiB)`, lines: [] });
		}
		const extension = path.extname(relPath).slice(1).toLowerCase();
		if (BINARY_EXTENSIONS.has(extension)) {
			continue;
		}
		const text = decodeText(await readFile(absolute));
		failures.push(...scanText(relPath, text, { allowListed, fullyExempt }));
		const occurrences = (text.match(/iarf/gi) || []).length;
		if (occurrences) {
			counts.push({ path: relPath, count: occurrences, allowListed });
		}
	}
	counts.sort((a, b) => b.count - a.count || a.path.localeCompare(b.path));
	if (relFiles.includes('package.json')) {
		try {
			const pkg = JSON.parse(await readFile(path.join(rootDir, 'package.json'), 'utf8'));
			failures.push(...findMissingScriptPaths(pkg, relFiles));
		} catch {
			failures.push({ path: 'package.json', kind: 'package.json is not valid JSON', lines: [] });
		}
	}
	return { failures, counts };
}

// Source-tree prefixes whose paths in package.json scripts must exist in the
// export. Generated outputs (pandatask.zip, release/, build/) deliberately
// do not use these prefixes, so they are never mistaken for missing inputs.
const SOURCE_PREFIXES = ['assets/', 'browser-extension/', 'desktop/', 'includes/', 'scripts/', 'shared/', 'src/', 'templates/', 'tests/'];

function cleanScriptToken(token) {
	return token.replace(/^['"`]+/, '').replace(/['"`]+$/, '').replace(/^\.\//, '');
}

function splitScriptSegments(text) {
	const parts = String(text).split(/(\|\||&&|;)/);
	const segments = [];
	for (let i = 0; i < parts.length; i += 2) {
		segments.push({ text: parts[i].trim(), separator: parts[i + 1] || '' });
	}
	return segments;
}

function segmentTokens(segmentText) {
	return segmentText.split(/\s+/).filter(Boolean);
}

function isSourcePathToken(token) {
	const clean = cleanScriptToken(token);
	return SOURCE_PREFIXES.some((prefix) => clean.startsWith(prefix));
}

function npmRunTarget(tokens) {
	for (let i = 0; i < tokens.length; i++) {
		if (tokens[i] !== 'npm') {
			continue;
		}
		if (tokens[i + 1] === 'test') {
			return 'test';
		}
		let j = i + 1;
		while (tokens[j] && tokens[j] === '-s') {
			j++;
		}
		if (tokens[j] === 'run' && tokens[j + 1]) {
			return tokens[j + 1];
		}
	}
	return null;
}

export function findMissingScriptPaths(pkg, relFiles) {
	const failures = [];
	const scripts = pkg && typeof pkg === 'object' ? (pkg.scripts ?? {}) : {};
	const fileSet = new Set(relFiles);
	const exists = (clean) => {
		if (clean.includes('*')) {
			return relFiles.some((file) => matchesPattern(clean, file));
		}
		const dirPrefix = clean.endsWith('/') ? clean : `${ clean }/`;
		return fileSet.has(clean) || relFiles.some((file) => file.startsWith(dirPrefix));
	};
	for (const [name, text] of Object.entries(scripts)) {
		if (typeof text !== 'string') {
			continue;
		}
		for (const segment of splitScriptSegments(text)) {
			const tokens = segmentTokens(segment.text);
			const target = npmRunTarget(tokens);
			if (target && !(target in scripts)) {
				failures.push({ path: 'package.json', kind: `package.json script "${ name }" runs missing npm script "${ target }"`, lines: [] });
			}
			for (const token of tokens) {
				if (!isSourcePathToken(token)) {
					continue;
				}
				const clean = cleanScriptToken(token);
				if (!exists(clean)) {
					failures.push({ path: 'package.json', kind: `package.json script "${ name }" names missing path ${ clean }`, lines: [] });
				}
			}
		}
	}
	return failures;
}

const SCRIPT_RUNNERS = new Set(['bash', 'node', 'php', 'sh']);

function segmentIsOnlyRunner(tokens) {
	const rest = tokens.filter((token) => !/^[A-Za-z_][A-Za-z0-9_]*=/.test(token));
	return rest.length > 0 && rest.every((token) => SCRIPT_RUNNERS.has(cleanScriptToken(token)) || token.startsWith('-'));
}

export function rewritePackageScripts(pkg, excludePatterns) {
	const rewritten = JSON.parse(JSON.stringify(pkg ?? {}));
	if (!rewritten.scripts || typeof rewritten.scripts !== 'object') {
		return rewritten;
	}
	const isExcludedSourceToken = (token) => isSourcePathToken(token) && matchesAny(excludePatterns, cleanScriptToken(token));
	for (const [name, text] of Object.entries(rewritten.scripts)) {
		if (typeof text !== 'string') {
			continue;
		}
		const kept = [];
		for (const segment of splitScriptSegments(text)) {
			const tokens = segmentTokens(segment.text).filter((token) => !isExcludedSourceToken(token));
			if (!tokens.length || segmentIsOnlyRunner(tokens)) {
				continue;
			}
			kept.push({ text: tokens.join(' '), separator: segment.separator || '&&' });
		}
		if (!kept.length) {
			delete rewritten.scripts[name];
			continue;
		}
		rewritten.scripts[name] = kept.map((segment, index) => (index < kept.length - 1 ? `${ segment.text } ${ segment.separator === ';' ? ';' : segment.separator }` : segment.text)).join(' ');
	}
	// Drop segments that only call a script removed above, until stable.
	let changed = true;
	while (changed) {
		changed = false;
		for (const [name, text] of Object.entries(rewritten.scripts)) {
			const kept = [];
			for (const segment of splitScriptSegments(text)) {
				const target = npmRunTarget(segmentTokens(segment.text));
				if (target && !(target in rewritten.scripts)) {
					changed = true;
					continue;
				}
				kept.push({ text: segment.text, separator: segment.separator || '&&' });
			}
			if (!kept.length) {
				delete rewritten.scripts[name];
				changed = true;
				continue;
			}
			rewritten.scripts[name] = kept.map((segment, index) => (index < kept.length - 1 ? `${ segment.text } ${ segment.separator === ';' ? ';' : segment.separator }` : segment.text)).join(' ');
		}
	}
	return rewritten;
}

export function formatReport({ failures, counts }) {
	const lines = [];
	if (failures.length) {
		lines.push(`Export checks FAILED (${ failures.length } finding(s)):`);
		for (const failure of failures) {
			const where = failure.lines.length ? ` (lines ${ failure.lines.join(', ') })` : '';
			lines.push(`  ${ failure.path }: ${ failure.kind }${ where }`);
		}
	} else {
		const checked = [
			'no excluded paths',
			'home paths (POSIX, Windows, macOS, tilde-user)',
			...(PRIVATE_PATTERNS_AVAILABLE ? [
				'maintainer or real group names in fixtures',
				'IARF client identities',
				'iarf.net hosts',
				'SSH aliases or private repository names',
				'host appearance names or files',
			] : []),
			'email addresses',
			'absolute or escaping symlinks',
		];
		lines.push(`Export checks passed: ${ checked.join(', ') }; no package.json script naming a missing path; no oversized files.`);
	}
	lines.push('');
	lines.push('iarf / IARF occurrence report (report only):');
	if (!counts.length) {
		lines.push('  none');
	}
	for (const entry of counts) {
		lines.push(`  ${ entry.path }: ${ entry.count }${ entry.allowListed ? ' (allow-listed)' : '' }`);
	}
	const total = counts.reduce((sum, entry) => sum + entry.count, 0);
	lines.push(`Total: ${ total } occurrence(s) in ${ counts.length } file(s), ${ counts.filter((entry) => entry.allowListed).length } allow-listed.`);
	return lines.join('\n');
}

async function git(args, options = {}) {
	const { stdout } = await execFileAsync('git', ['-C', repoRoot, ...args], { maxBuffer: 128 * 1024 * 1024, ...options });
	return stdout;
}

async function listRefFiles(commit) {
	const raw = await git(['ls-tree', '-r', '-z', commit]);
	return raw
		.split('\0')
		.filter(Boolean)
		.map((entry) => {
			const tab = entry.indexOf('\t');
			const [mode, type] = entry.slice(0, tab).split(' ');
			return { mode, type, path: entry.slice(tab + 1) };
		})
		.filter((entry) => entry.type === 'blob');
}

async function writeRefFile(commit, entry, destDir) {
	const target = path.join(destDir, entry.path);
	await mkdir(path.dirname(target), { recursive: true });
	const content = await execFileAsync('git', ['-C', repoRoot, 'show', `${ commit }:${ entry.path }`], { maxBuffer: 128 * 1024 * 1024, encoding: 'buffer' });
	if (entry.mode === '120000') {
		await symlink(content.stdout.toString('utf8'), target);
		return;
	}
	await writeFile(target, content.stdout);
	await chmod(target, entry.mode === '100755' ? 0o755 : 0o644);
}

async function walkFiles(dir, prefix = '') {
	const entries = await readdir(dir, { withFileTypes: true });
	const files = [];
	for (const entry of entries.sort((a, b) => a.name.localeCompare(b.name))) {
		if (entry.name === '.git') {
			continue;
		}
		const rel = prefix ? `${ prefix }/${ entry.name }` : entry.name;
		if (entry.isDirectory()) {
			files.push(...await walkFiles(path.join(dir, entry.name), rel));
		} else if (entry.isFile() || entry.isSymbolicLink()) {
			files.push(rel);
		}
	}
	return files;
}

async function loadPatterns() {
	const [excludeText, allowText] = await Promise.all([
		readFile(path.join(scriptDir, 'exclude.txt'), 'utf8'),
		readFile(path.join(scriptDir, 'allowlist.txt'), 'utf8').catch(() => ''),
	]);
	const allowlist = parseAllowlist(allowText);
	return { excludePatterns: parsePatterns(excludeText), allowPatterns: allowlist.all, fullyExemptPatterns: allowlist.fullyExempt };
}

const WORKFLOW_TEMPLATE_NAMES = ['release.yml', 'standalone.yml'];
const STAGED_DESKTOP_WORKFLOW = 'desktop/.github-workflows/release.yml';
const INSTALLED_DESKTOP_WORKFLOW = '.github/workflows/desktop-capture-release.yml';

async function directoryExists(target) {
	try {
		return (await stat(target)).isDirectory();
	} catch (error) {
		if (error.code === 'ENOENT') {
			return false;
		}
		throw error;
	}
}

// Places the workflow files an exported tree needs. In the private tree the
// templates beside this script are authoritative and a missing or unreadable
// template fails the export (X04-14); the staged desktop workflow in the ref
// is installed under the name GitHub runs (D09-03). In the public tree those
// template sources are absent because the workflows already live at
// .github/workflows/ in the ref, so the export keeps them and reports that
// on one line. Neither mode exports a tree without a workflow.
export async function placeExportWorkflows({ destDir, refWorkflowPaths, templateDir, readRefFile, refLabel = 'HEAD' }) {
	const messages = [];
	const templatesPresent = await directoryExists(templateDir);
	const installedDesktopPresent = refWorkflowPaths.has(INSTALLED_DESKTOP_WORKFLOW);
	let refFallback = false;
	let desktopPlacedFromStaged = false;

	if (templatesPresent) {
		for (const workflowName of WORKFLOW_TEMPLATE_NAMES) {
			const templatePath = path.join(templateDir, workflowName);
			let template;
			try {
				template = await readFile(templatePath);
			} catch (error) {
				throw new Error(`Workflow template ${ workflowName } beside this script is missing or unreadable (${ templatePath }): ${ error.message }`);
			}
			const workflowTarget = path.join(destDir, '.github', 'workflows', workflowName);
			await mkdir(path.dirname(workflowTarget), { recursive: true });
			await writeFile(workflowTarget, template);
			messages.push(`Placed ${ workflowName } at .github/workflows/${ workflowName }.`);
		}
	} else {
		refFallback = true;
		for (const workflowName of WORKFLOW_TEMPLATE_NAMES) {
			if (!refWorkflowPaths.has(`.github/workflows/${ workflowName }`)) {
				throw new Error(`Workflow templates are absent beside this script and .github/workflows/${ workflowName } is not present in ${ refLabel }.`);
			}
		}
	}

	if (refWorkflowPaths.has(STAGED_DESKTOP_WORKFLOW)) {
		let desktopTemplate;
		try {
			desktopTemplate = await readRefFile(STAGED_DESKTOP_WORKFLOW);
		} catch (error) {
			throw new Error(`Desktop release workflow template ${ STAGED_DESKTOP_WORKFLOW } is missing or unreadable at ${ refLabel }: ${ String(error.message).split('\n')[0] }`);
		}
		const desktopWorkflowTarget = path.join(destDir, '.github', 'workflows', 'desktop-capture-release.yml');
		await mkdir(path.dirname(desktopWorkflowTarget), { recursive: true });
		await writeFile(desktopWorkflowTarget, desktopTemplate);
		desktopPlacedFromStaged = true;
		messages.push(`Placed ${ STAGED_DESKTOP_WORKFLOW } at .github/workflows/desktop-capture-release.yml.`);
	} else if (!installedDesktopPresent) {
		throw new Error(`Desktop release workflow template ${ STAGED_DESKTOP_WORKFLOW } is missing or unreadable at ${ refLabel } and ${ INSTALLED_DESKTOP_WORKFLOW } is not present in ${ refLabel }.`);
	}

	if (refFallback) {
		const kept = [
			...WORKFLOW_TEMPLATE_NAMES,
			...(desktopPlacedFromStaged ? [] : ['desktop-capture-release.yml']),
		];
		messages.unshift(`Workflow templates are absent beside this script; keeping ${ kept.join(', ') } already at .github/workflows/ in ${ refLabel }.`);
	} else if (!desktopPlacedFromStaged) {
		messages.push(`Keeping ${ INSTALLED_DESKTOP_WORKFLOW } already in ${ refLabel }.`);
	}
	return messages;
}

async function main() {
	const args = process.argv.slice(2);
	const { excludePatterns, allowPatterns, fullyExemptPatterns } = await loadPatterns();
	if (PRIVATE_PATTERNS_NOTICE) {
		console.log(PRIVATE_PATTERNS_NOTICE);
	}

	if (args[0] === '--check') {
		const dir = args[1] ? path.resolve(args[1]) : '';
		if (!dir) {
			console.error('Usage: export.mjs --check <dir>');
			process.exitCode = 2;
			return;
		}
		const files = await walkFiles(dir);
		const report = await scanTree(dir, files, { excludePatterns, allowPatterns, fullyExemptPatterns });
		report.failures.push(...await publicIdentityFailures(dir));
		console.log(formatReport(report));
		process.exitCode = report.failures.length ? 1 : 0;
		return;
	}

	const [destArg, ref = 'HEAD'] = args;
	if (!destArg) {
		console.error('Usage: export.mjs <dest-dir> [ref]');
		process.exitCode = 2;
		return;
	}
	const destDir = path.resolve(destArg);
	if (destDir === repoRoot || destDir.startsWith(repoRoot + path.sep)) {
		console.error(`Refusing to export inside the working tree: ${ destDir }`);
		process.exitCode = 2;
		return;
	}
	const existing = await readdir(destDir).catch(() => null);
	if (existing && existing.length) {
		console.error(`Destination is not empty: ${ destDir }`);
		process.exitCode = 2;
		return;
	}
	const commit = (await git(['rev-parse', '--verify', `${ ref }^{commit}`])).trim();
	const entries = await listRefFiles(commit);
	const kept = entries.filter((entry) => !matchesAny(excludePatterns, entry.path));

	await mkdir(destDir, { recursive: true });
	for (let index = 0; index < kept.length; index += 16) {
		await Promise.all(kept.slice(index, index + 16).map((entry) => writeRefFile(commit, entry, destDir)));
	}

	await rewriteIdentitiesForPublicTree(destDir);
	console.log('Replaced both client identity files with the public placeholders and synced the derived desktop copies.');

	const languagesDir = path.join(destDir, 'languages');
	try {
		for (const name of await readdir(languagesDir)) {
			if (!name.endsWith('.pot')) continue;
			const potPath = path.join(languagesDir, name);
			const pot = await readFile(potPath, 'utf8');
			await writeFile(potPath, filterPotForPublicTree(pot, excludePatterns));
		}
	} catch (error) {
		if (error.code !== 'ENOENT') throw error;
	}

	const workflowMessages = await placeExportWorkflows({
		destDir,
		refWorkflowPaths: new Set(entries.map((entry) => entry.path)),
		templateDir: path.join(scriptDir, 'workflows'),
		refLabel: ref,
		readRefFile: async (workflowPath) => {
			const shown = await execFileAsync('git', ['-C', repoRoot, 'show', `${ commit }:${ workflowPath }`], { maxBuffer: 128 * 1024 * 1024, encoding: 'buffer' });
			return shown.stdout;
		},
	});
	for (const message of workflowMessages) {
		console.log(message);
	}

	if (kept.some((entry) => entry.path === 'package.json')) {
		const pkgPath = path.join(destDir, 'package.json');
		const pkg = JSON.parse(await readFile(pkgPath, 'utf8'));
		const rewritten = rewritePackageScripts(pkg, excludePatterns);
		await writeFile(pkgPath, `${ JSON.stringify(rewritten, null, 2) }\n`);
		console.log('Rewrote exported package.json scripts that named excluded paths.');
	}

	// Walk the finished tree rather than reusing the ref list: the
	// identity rewrite renamed the KWin rule file to its placeholder name.
	const finalScanned = await walkFiles(destDir);
	const report = await scanTree(destDir, finalScanned, { excludePatterns, allowPatterns, fullyExemptPatterns });
	report.failures.push(...await publicIdentityFailures(destDir));
	console.log(`Exported ${ kept.length } file(s) from ${ ref } (${ commit.slice(0, 12) }) to ${ destDir }; excluded ${ entries.length - kept.length } file(s).`);
	console.log(formatReport(report));
	process.exitCode = report.failures.length ? 1 : 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	await main().catch((error) => {
		console.error(`public-tree export: ${ error.message }`);
		process.exitCode = 1;
	});
}
