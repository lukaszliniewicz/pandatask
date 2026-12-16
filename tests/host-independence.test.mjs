import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const scssRoot = path.join(repoRoot, 'assets/scss');
const hostFile = path.join(scssRoot, 'layouts', '_host-integrations.scss');
const HOST_PREFIX = ['--', 'iarf', '-'].join('');
const HOST_ELEMENT = ['#', 'iarf', '-'].join('');

function scssFiles(directory) {
	return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
		const full = path.join(directory, entry.name);
		if (entry.isDirectory()) return scssFiles(full);
		return entry.name.endsWith('.scss') ? [full] : [];
	}).sort();
}

function read(relative) {
	return fs.readFileSync(path.join(repoRoot, relative), 'utf8');
}

test('core stylesheets name no host theme or host element', () => {
	const violations = [];
	for (const file of scssFiles(scssRoot)) {
		if (file === hostFile) continue;
		const relative = path.relative(repoRoot, file);
		const lines = fs.readFileSync(file, 'utf8').split('\n');
		lines.forEach((line, index) => {
			const where = `${relative}:${index + 1}`;
			if (line.includes('#content')) violations.push(`${where}: #content selector`);
			if (line.includes(HOST_ELEMENT)) violations.push(`${where}: host element selector`);
			if (line.includes(HOST_PREFIX)) violations.push(`${where}: host custom property outside the adapter`);
			for (const selector of ['.ui-datepicker', '.nice-select']) {
				const at = line.indexOf(selector);
				if (at >= 0 && !line.slice(0, at).includes('.pandat69-')) {
					violations.push(`${where}: unscoped ${selector} selector`);
				}
			}
		});
	}
	assert.deepEqual(violations, []);
});

test('Pandatask owns its font and radius defaults in the design tokens', () => {
	const tokens = read('assets/scss/base/_tokens.scss');

	assert.match(tokens, /--pandatask-font-family:\s*-apple-system,/);
	assert.match(tokens, /--pandatask-radius:\s*var\(--pandatask-radius-control, 4px\)/);
});

test('core stylesheets keep host font and network rules out of the public stylesheet', () => {
	const host = read('assets/scss/layouts/_host-integrations.scss');
	const main = read('assets/scss/main.scss');
	const header = read('assets/scss/layouts/_header.scss');

	assert.match(main, /@use "layouts\/host-integrations";/);
	assert.match(host, /pandat69-fullscreen-bar/);
	assert.ok(!host.includes(HOST_PREFIX), 'The core host partial reads no host custom property.');
	assert.ok(!host.includes(HOST_ELEMENT), 'The core host partial names no host element.');
	assert.ok(!header.includes(HOST_ELEMENT), 'The board header names no host element.');
	assert.match(header, /body\.pandat69-fullscreen-body/);
});

test('the base button reset keeps its div strength without the host wrapper', () => {
	const base = read('assets/scss/base/_base.scss');
	const gantt = read('assets/scss/components/_gantt.scss');
	const controls = read('assets/scss/components/_ui-controls.scss');

	assert.match(base, /^div\.pandat69-container \{/m);
	assert.match(gantt, /\.pandat69-container \.pandat69-gantt-expand \{/);
	assert.match(controls, /:is\(\.pandat69-container[^)]*\) :is\(\.pandat69-ui-button/);
});
