import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

// Pandatask does not load Composer's autoloader when the plugin boots. The
// MCP endpoint loads it lazily before it touches a package, and so must any
// other file that uses one: 1.9.7's comment renderer did not, and every
// comment request failed with "class not found" on a real install (fixed in
// 1.9.8). Tests that preload vendor/autoload.php cannot see that, so this
// check reads the source instead.

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const lazyLoader = /vendor\/autoload\.php/;

function runtimeNamespaces() {
	const lock = JSON.parse(fs.readFileSync(path.join(repoRoot, 'composer.lock'), 'utf8'));
	const prefixes = new Set();
	for (const pkg of lock.packages || []) {
		for (const prefix of Object.keys(pkg.autoload?.['psr-4'] || {})) {
			prefixes.add(prefix.replace(/\\+$/, ''));
		}
	}
	return [...prefixes];
}

function phpFiles(relDir) {
	const out = [];
	const walk = (rel) => {
		const abs = path.join(repoRoot, rel);
		if (!fs.existsSync(abs)) {
			return;
		}
		for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
			const child = path.posix.join(rel, entry.name);
			if (entry.isDirectory()) {
				walk(child);
			} else if (entry.name.endsWith('.php')) {
				out.push(child);
			}
		}
	};
	walk(relDir);
	return out;
}

function escape(text) {
	return text.replace(/[\\^$.*+?()[\]{}|]/g, '\\$&');
}

const isMcp = (rel) => rel.startsWith('src/Mcp/');
const sourceFiles = [...phpFiles('src'), ...phpFiles('includes'), 'pandatask.php', 'uninstall.php'].filter((rel) =>
	fs.existsSync(path.join(repoRoot, rel))
);

test('the runtime package namespaces come from composer.lock', () => {
	const namespaces = runtimeNamespaces();
	assert.ok(namespaces.includes('League\\CommonMark'), 'league/commonmark is a runtime dependency');
	assert.ok(namespaces.includes('Mcp'), 'mcp/sdk is a runtime dependency');
});

test('code outside the MCP endpoint loads the autoloader itself before it uses a Composer package', () => {
	// A package namespace not inside another name: `Mcp\\` matches, `Pandatask\\Mcp\\` does not.
	const pattern = new RegExp(`(?<![\\w\\\\])\\\\?(?:${runtimeNamespaces().map(escape).join('|')})\\\\`);
	const offenders = sourceFiles
		.filter((rel) => !isMcp(rel))
		.filter((rel) => {
			const text = fs.readFileSync(path.join(repoRoot, rel), 'utf8');
			return pattern.test(text) && !lazyLoader.test(text);
		});
	assert.deepEqual(offenders, [], 'require vendor/autoload.php lazily in these files, as src/Mcp/HttpEndpoint.php does');
});

test('only the MCP endpoint is entered from outside src/Mcp, and it loads the autoloader', () => {
	const entered = new Set();
	for (const rel of sourceFiles.filter((file) => !isMcp(file))) {
		const text = fs.readFileSync(path.join(repoRoot, rel), 'utf8');
		for (const match of text.matchAll(/Pandatask\\Mcp\\(\w+)/g)) {
			entered.add(match[1]);
		}
	}
	assert.deepEqual([...entered], ['HttpEndpoint'], 'a new entry into src/Mcp must load the autoloader first, or be covered here');
	assert.match(fs.readFileSync(path.join(repoRoot, 'src/Mcp/HttpEndpoint.php'), 'utf8'), lazyLoader);
});
