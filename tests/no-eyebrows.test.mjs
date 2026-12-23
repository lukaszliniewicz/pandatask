import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

function readFiles(directory, extension) {
	const absolute = path.join(root, directory);
	if (!fs.existsSync(absolute)) return [];
	return fs.readdirSync(absolute, { withFileTypes: true }).flatMap((entry) => {
		const relative = path.join(directory, entry.name);
		if (entry.isDirectory()) return readFiles(relative, extension);
		return entry.name.endsWith(extension) ? [relative] : [];
	});
}

const read = (relativePath) => fs.readFileSync(path.join(root, relativePath), 'utf8');

test('no stylesheet uses uppercase text', () => {
	for (const file of readFiles('assets/scss', '.scss')) {
		assert.doesNotMatch(
			read(file),
			/text-transform:\s*uppercase/,
			`${file} should not use text-transform: uppercase`
		);
	}
});

test('the removed eyebrow classes are gone from styles and components', () => {
	for (const file of [...readFiles('assets/scss', '.scss'), ...readFiles('src', '.jsx')]) {
		const contents = read(file);
		assert.doesNotMatch(contents, /pandat69-eyebrow/, `${file} should not use pandat69-eyebrow`);
		assert.doesNotMatch(contents, /pandat69-work-eyebrow/, `${file} should not use pandat69-work-eyebrow`);
	}
});

test('the dead description h4 rule is gone', () => {
	assert.doesNotMatch(
		read('assets/scss/components/_task-details.scss'),
		/\.pandat69-detail-description-box\s*\{\s*[^}]*h4\s*\{/s
	);
});

test('the project workspace eyebrow is a breadcrumb', () => {
	const workspace = read('src/components/projects/ProjectWorkspace.jsx');
	const breadcrumb = workspace.match(/<nav[^>]*aria-label=\{__\(\s*'Breadcrumb',\s*'pandatask'\s*\)\}[\s\S]*?<\/nav>/)?.[0] || '';
	assert.ok(breadcrumb, 'ProjectWorkspace should render a Breadcrumb nav');
	assert.match(breadcrumb, /<ol>/);
	assert.match(breadcrumb, /onClick=\{onBack\}/);
	assert.match(breadcrumb, />\s*\{__\(\s*'Projects',\s*'pandatask'\s*\)\}\s*</);
	assert.match(breadcrumb, /aria-hidden="true"[^>]*>›/);
	// The heading names the current project; the trail lists the way back.
	assert.match(breadcrumb, /hierarchy\?\.ancestors\.map/);
	assert.doesNotMatch(breadcrumb, /\{project\.name\}/);
	assert.doesNotMatch(workspace, /<p className="pandat69-eyebrow">Project workspace<\/p>/);
});

test('the note metadata line sits under the title', () => {
	const dialog = read('src/components/notes/NoteDialog.jsx');
	const titleAt = dialog.indexOf('<NoteHeading note={note} as="h2"/>');
	const versionAt = dialog.indexOf("'%1$s · version %2$s'");
	assert.ok(dialog.slice(versionAt).includes('note.version'), 'NoteDialog metadata should render note.version');
	assert.ok(titleAt >= 0, 'NoteDialog should render the note title');
	assert.ok(versionAt > titleAt, 'NoteDialog metadata should follow the title');
});

test('no short label sits directly above a heading', () => {
	const offenders = [];
	for (const file of readFiles('src', '.jsx')) {
		for (const match of read(file).matchAll(/<(span|p|small)(?:\s+className="[^"]*")?>[^<{]{1,40}<\/\1>\s*<h[1-4]\b/g)) {
			offenders.push(`${file}: ${match[0].split('<h')[0].trim()}`);
		}
	}
	assert.deepEqual(offenders, [], 'Put the meaning in the heading or a line under it, not in a label above it.');
});
