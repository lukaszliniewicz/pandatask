import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

const sourceFiles = (directory) => fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
	const full = path.join(directory, entry.name);
	if (entry.isDirectory()) return sourceFiles(full);
	return /\.[jt]sx?$/.test(entry.name) ? [full] : [];
});

const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');
const srcFiles = sourceFiles(path.join(root, 'src'));
const srcText = srcFiles.map((file) => fs.readFileSync(file, 'utf8')).join('\n');

test('no native confirm, alert or prompt calls return to the front end', () => {
	for (const pattern of [/window\.confirm\s*\(/, /window\.alert\s*\(/, /window\.prompt\s*\(/, /(?<![\w.])alert\s*\(/, /(?<![\w.])confirm\s*\(/]) {
		assert.equal(pattern.test(srcText), false, `${pattern} found in src/`);
	}
});

test('removed menu surfaces stay removed', () => {
	const removed = [
		'pandat69-header-popover',
		'pandat69-quick-add-menu',
		'pandat69-quick-add-icon',
		'pandat69-kebab-dropdown',
		'pandat69-status-option',
		'pandat69-status-dropdown',
		'pandat69-filter-dropdown',
		'pandat69-filter-item',
		'pandat69-work-menu',
	];
	for (const name of removed) {
		assert.equal(srcText.includes(name), false, `${name} is back in src/`);
	}
	for (const gone of ['src/components/Popover.jsx', 'src/hooks/useMenu.js', 'src/components/work/WorkLogMenu.jsx']) {
		assert.equal(fs.existsSync(path.join(root, gone)), false, `${gone} should stay deleted`);
	}
});

test('ui surfaces are exported from the ui index', () => {
	const index = read('src/components/ui/index.js');
	for (const name of ['Menu', 'MenuItem', 'MenuDivider', 'Popover', 'ConfirmDialog', 'ConfirmProvider', 'useConfirm', 'ToastProvider', 'useToast']) {
		assert.match(index, new RegExp(name));
	}
});

test('popover surface sets no font shorthand and no literal layer', () => {
	const surfaces = read('assets/scss/components/_ui-surfaces.scss');
	assert.equal(/^\s*font\s*:/m.test(surfaces), false, 'ui surfaces must not set a font shorthand');
	assert.equal(surfaces.includes('system-ui'), false, 'ui surfaces must not force a font stack');
	assert.equal(/z-index\s*:\s*\d/.test(surfaces), false, 'ui surfaces must use layer tokens');
	assert.equal(surfaces.includes('2147483640'), false);
	const workflow = read('assets/scss/components/_workflow.scss');
	assert.equal(/\.pandat69-popover\s*\{/.test(workflow), false, 'the old popover rule stays deleted');
});
