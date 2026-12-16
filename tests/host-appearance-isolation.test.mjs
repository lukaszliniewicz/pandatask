import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

// Host appearance names belong only to the adapter. Built from parts so this
// shipped guard does not spell them out in the public tree it protects.
const HOST_PREFIX = ['--', 'iarf', '-'].join('');
const HOST_PROPERTY_PREFIX = ['--', 'iarf', '-appearance-'].join('');
const HOST_ATTRIBUTE_PREFIX = ['data-', 'iarf', '-'].join('');
const HOST_RUNTIME = ['IARF', 'AppearanceV1'].join('');
const HOST_CLASSES = [['iarf', 'app'].join('-'), ['iarf', 'plugin'].join('-')];
const HOST_STORAGE = [['iarf', '.appearance'].join(''), ['iarf', '_cookie_consent'].join('')];
const HOST_EVENT_PREFIX = ['iarf', ':'].join('');
const VENDOR_DIR = ['appearance', '-v1'].join('');

const ADAPTER_PATHS = [
	new RegExp(`includes/${VENDOR_DIR}/`),
	/includes\/appearance-adapter\//,
	/src\/appearance-adapter\//,
	/src\/Bootstrap\/AppearanceRegistrar\.php$/,
	/assets\/css\/appearance-tokens\.css$/,
	/assets\/css\/appearance-adapter\.css$/,
	/scripts\/appearance-[^/]+$/,
	/scripts\/public-tree\/private-patterns\.json$/,
	/tests\/public-tree\//,
	/tests\/public-tree\.test\.mjs$/,
	/tests\/public-tree-private\.test\.mjs$/,
];

function isAdapterPath(relative) {
	return ADAPTER_PATHS.some((pattern) => pattern.test(relative));
}

function filesUnder(directory) {
	const full = path.join(root, directory);
	if (!fs.existsSync(full)) return [];
	return fs.readdirSync(full, { withFileTypes: true })
		.filter((entry) => entry.name !== 'node_modules')
		.flatMap((entry) => {
			const relative = path.posix.join(directory, entry.name);
			if (entry.isDirectory()) return filesUnder(relative);
			return entry.isFile() && /\.(?:php|scss|css|js|jsx|mjs|ts|tsx|json|md)$/.test(entry.name) ? [relative] : [];
		});
}

const ROOT_FILES = ['pandatask.php', 'uninstall.php', 'package.json', 'composer.json'];

test('host appearance names live only in the adapter, never in core source', () => {
	const files = ['assets', 'src', 'templates', 'includes', 'scripts', ...ROOT_FILES]
		.flatMap((entry) => (fs.existsSync(path.join(root, entry)) && fs.statSync(path.join(root, entry)).isFile() ? [entry] : filesUnder(entry)))
		.filter((relative) => !isAdapterPath(relative));
	const violations = [];
	for (const relative of files) {
		const lines = fs.readFileSync(path.join(root, relative), 'utf8').split('\n');
		for (const [index, line] of lines.entries()) {
			const reasons = [];
			if (line.includes(HOST_PROPERTY_PREFIX)) reasons.push('host appearance custom property');
			else if (line.includes(HOST_PREFIX)) reasons.push('host custom property');
			if (line.includes(HOST_ATTRIBUTE_PREFIX)) reasons.push('host data attribute');
			if (line.includes(HOST_RUNTIME)) reasons.push('host runtime global');
			if (HOST_CLASSES.some((name) => line.includes(name))) reasons.push('host mount class');
			if (HOST_STORAGE.some((name) => line.includes(name))) reasons.push('host storage key');
			if (line.includes(HOST_EVENT_PREFIX)) reasons.push('host event name');
			if (reasons.length) violations.push(`${relative}:${index + 1}: ${reasons.join(', ')}`);
		}
	}
	assert.deepEqual(violations, []);
});

test('host appearance agent files are absent from the public tree checks', () => {
	// The adapter directory is present in the IARF build and excluded from
	// the public export; either layout keeps core source free of host names.
	const core = fs.readFileSync(path.join(root, 'src/appearance/preference.js'), 'utf8');
	assert.match(core, /pandatask\.appearance/);
	assert.doesNotMatch(core, new RegExp(HOST_PROPERTY_PREFIX.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
});
