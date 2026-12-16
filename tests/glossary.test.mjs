import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

// Files owned by the other L-01 workers (move and dependency surfaces).
// This test does not scan them; the parent removes each entry once that
// file's strings have been done.
const DEFERRED_FILES = [];

// D3 glossary (docs/IMPROVEMENT_PLAN_2026-12-12.md): the term to stop
// using in member-facing text, what to use instead, and why.
const BANNED = [
	{ id: 'dependency', pattern: /\bdepend\w*\b/i, replacement: 'waiting on: "Waiting on <task>", "tasks this task waits on"', reason: 'D3: dependency/depends on for a task waiting on another task' },
	{ id: 'predecessor', pattern: /\bpredecessors?\b/i, replacement: 'the task it waits on', reason: 'D3: predecessor in member-facing text' },
	{ id: 'prerequisite', pattern: /\bprerequisites?\b/i, replacement: 'the task it waits on', reason: 'synonym for the predecessor concept above' },
	{ id: 'starts-after', pattern: /\bstarts after\b/i, replacement: 'Waiting on', reason: 'D3: Starts after' },
	{ id: 'blocked-by', pattern: /\bblocked by\b/i, replacement: 'Waiting on', reason: 'D3: Blocked (chip) for a task waiting on another task' },
	{ id: 'blocked-chip', pattern: /\bblocked\b/i, replacement: 'Waiting on (status "Blocked" itself is kept)', reason: 'D3: Blocked means the status, not waiting on another task' },
	{ id: 'unassigned', pattern: /\bunassigned\b/i, replacement: 'No project (Unassigned stays for people only)', reason: 'D3: Unassigned for a task without a project' },
	{ id: 'private-working-note', pattern: /\bprivate[\s-]+working[\s-]?notes?\b/i, replacement: 'Working note, with "Visible to assignees" beside it', reason: 'D3: Private working note / private note' },
	{ id: 'private-note', pattern: /\bprivate[\s-]+notes?\b/i, replacement: 'Working note (task note) or Only me (note only its author sees)', reason: 'D3: private note' },
	{ id: 'private-original', pattern: /\bprivate original\b/i, replacement: 'original note', reason: 'D3: the note only its author sees is "Only me", not Private' },
	{ id: 'private-label', pattern: /^private$/i, replacement: 'Only me', reason: 'D3: Private alone as the label for a note only its author sees' },
	{ id: 'only-you-label', pattern: /^only you$/i, replacement: 'Only me', reason: 'D3: Only me for a note only its author sees' },
	{ id: 'logged-work', pattern: /\blogged work\b/i, replacement: 'Work report', reason: 'D3: Logged work for the report on time' },
	{ id: 'report-label', pattern: /^report$/i, replacement: 'Task report or Work report, as the report intends', reason: 'D3: bare Report for either report' },
	{ id: 'full-screen', pattern: /\bfull[\s-]?screen\b/i, replacement: 'Focus mode', reason: 'D3: one name for the bigger board view' },
	{ id: 'full-viewport', pattern: /\bfull viewport\b/i, replacement: 'Focus mode', reason: 'D3: one name for the bigger board view' },
	{ id: 'full-view', pattern: /\bfull view\b/i, replacement: 'Focus mode', reason: 'D3: one name for the bigger board view' },
	{ id: 'untriaged', pattern: /\buntriaged\b/i, replacement: 'New', reason: 'D3: Untriaged for a new Inbox item' },
	{ id: 'pandatask-quick-add', pattern: /\bpandatask quick add\b/i, replacement: 'Quick add', reason: 'D3: capture source label' },
	{ id: 'mcp-source', pattern: /\b(?:source|via|from)\s+mcp\b/i, replacement: 'AI assistant', reason: 'D3: mcp as a capture source label (the protocol name MCP in tool descriptions is not this concept)' },
	{ id: 'task-board', pattern: /\btask board\b/i, replacement: 'My tasks (personal board) or <group name> · Tasks (group board)', reason: 'D3: Task Board as a board heading' },
	{ id: 'my-tasks-case', pattern: /\bMy Tasks\b/, replacement: 'My tasks', reason: 'D3 heading is sentence case: My tasks (not My Tasks)' },
	{ id: 'my-private-tasks', pattern: /\bmy private tasks\b/i, replacement: 'My tasks', reason: 'D3 personal board heading' },
	{ id: 'work-classification', pattern: /\bwork classification\b/i, replacement: 'Work type (personal) or Work area (organisation), as the setting intends', reason: 'D3: work classification' },
	{ id: 'purpose-classification', pattern: /\bpurpose classifications?\b/i, replacement: 'Work area (organisation)', reason: 'D3: purpose classification' },
];

// Legitimate remainders, each tied to one rule, one file and one
// identifying match, with the reason it is not a D3 hit.
const ALLOWLIST = [
	{ rule: 'unassigned', file: 'src/components/task-detail/TaskDetailMetadata.jsx', match: /^Unassigned$/, reason: 'empty state of the Assigned to field, which is about people; D3 keeps Unassigned for people' },
	{ rule: 'blocked-chip', file: 'src/hooks/useTaskStatuses.js', match: /^Blocked$/, reason: 'status label for status key blocked; D3 keeps Blocked for the status' },
	{ rule: 'blocked-chip', file: 'src/Application/Task/TaskStatusService.php', match: /^Blocked$/, reason: 'built-in status label for status key blocked; D3 keeps Blocked for the status' },
	{ rule: 'private-working-note', file: 'src/Infrastructure/Privacy/TaskPrivacyRegistrar.php', match: /^My private working notes$/, reason: 'existing privacy export label retained by the L-05 wording freeze' },
	{ rule: 'private-label', file: 'src/components/ProjectSidebar.jsx', match: /^Private$/, reason: 'section heading for projects on the member private board; D3 Private is the note-audience label and gives no replacement for this heading' },
	{ rule: 'dependency', file: 'src/Application/Project/ProjectReferenceService.php', match: /relation_type must be/, reason: 'names the stored relation_type value dependency that API clients must send' },
	{ rule: 'dependency', file: 'src/Application/Project/ProjectReferenceService.php', match: /Reference key must be/, reason: 'dependency-N is an API key format returned by the server' },
	{ rule: 'predecessor', file: 'src/Application/Project/ProjectReferenceService.php', match: /predecessor_task_id and successor_task_id/, reason: 'argument keys, which do not change' },
	{ rule: 'untriaged', file: 'src/Application/Task/InboxService.php', match: /Inbox state must be untriaged/, reason: 'stored inbox_state value that API clients must send' },
	{ rule: 'unassigned', file: 'src/Mcp/catalog.json', match: /unassigned tasks/, reason: 'daily briefing attention list of tasks with no assignee (people); D3 keeps Unassigned for people' },
	{ rule: 'dependency', file: 'src/Mcp/catalog.json', match: /dependency-N|predecessor_task_id/, reason: 'API key formats and argument keys in a tool description, which do not change' },
];

const JS_EXTENSIONS = ['.jsx', '.js', '.mjs'];
const deferred = new Set(DEFERRED_FILES);

function readFiles(directory, extensions) {
	const absolute = path.join(root, directory);
	if (!fs.existsSync(absolute)) return [];
	return fs.readdirSync(absolute, { withFileTypes: true }).flatMap((entry) => {
		const relative = path.join(directory, entry.name);
		if (entry.isDirectory()) return readFiles(relative, extensions);
		return extensions.some((extension) => entry.name.endsWith(extension)) ? [relative] : [];
	}).sort();
}

const read = (relative) => fs.readFileSync(path.join(root, relative), 'utf8');

// Lowercase single-token strings (no spaces) are code, not copy:
// status and scope keys ('blocked', 'private', 'untriaged'), relation
// types, field names, endpoints and icon names. CamelCase identifiers
// ('dependencyBlockedOnly') and strings containing '/' (paths and
// endpoints) are code too, as are class strings. Member labels carry
// spaces or a capitalised word.
function isCodeToken(text) {
	const trimmed = text.trim();
	if (!trimmed) return true;
	if (trimmed.includes('pandat69-')) return true;
	if (trimmed.startsWith('.') || trimmed.startsWith('/')) return true;
	if (trimmed.includes('/')) return true;
	if (!/\s/.test(trimmed) && /^[a-z0-9_\-:.]+$/.test(trimmed)) return true;
	if (/^[a-z]+(?:[A-Z][a-z]+)+$/.test(trimmed)) return true;
	return false;
}

function jsCandidates(file) {
	const candidates = [];
	read(file).split('\n').forEach((line, index) => {
		const lineNo = index + 1;
		for (const match of line.matchAll(/>([^<>{}]+)</g)) {
			const text = match[1].trim();
			if (text) candidates.push({ file, line: lineNo, text });
		}
		for (const match of line.matchAll(/'((?:\\.|[^'\\])*)'|"((?:\\.|[^"\\])*)"|`((?:\\.|[^`\\])*)`/g)) {
			const raw = match[1] ?? match[2] ?? match[3] ?? '';
			// Drop ${...} interpolations: identifiers inside them are code.
			const text = raw.replace(/\$\{[^}]*\}/g, '').trim();
			if (text && !isCodeToken(text)) candidates.push({ file, line: lineNo, text });
		}
		// Wrapped calls inside a template interpolation are not seen by the
		// line scan above, so collect their source strings directly.
		for (const match of line.matchAll(/\b(?:__|_x|_n|_nx)\s*\(\s*(['"])((?:\\.|(?!\1).)*)\1(?:\s*,\s*(['"])((?:\\.|(?!\3).)*)\3)?/g)) {
			for (const raw of [ match[2], match[4] ]) {
				if ( ! raw ) continue;
				const text = raw.trim();
				if (text && !isCodeToken(text)) candidates.push({ file, line: lineNo, text });
			}
		}
	});
	return candidates;
}

function phpCandidates(file) {
	const candidates = [];
	const contents = read(file);
	const pattern = /(?:esc_html__|esc_attr__|esc_html_e|esc_attr_e|__)\s*\(\s*(['"])((?:\\.|(?!\1).)*)\1/g;
	for (const match of contents.matchAll(pattern)) {
		const line = contents.slice(0, match.index).split('\n').length;
		candidates.push({ file, line, text: match[2] });
	}
	return candidates;
}

function catalogCandidates(file) {
	const candidates = [];
	read(file).split('\n').forEach((line, index) => {
		for (const match of line.matchAll(/"(?:description|title)"\s*:\s*"((?:\\.|[^"\\])*)"/g)) {
			let text = match[1];
			try { text = JSON.parse(`"${text}"`); } catch { /* keep raw */ }
			candidates.push({ file, line: index + 1, text });
		}
	});
	return candidates;
}

function collectCandidates() {
	const candidates = [];
	for (const file of readFiles('src', JS_EXTENSIONS)) {
		if (!deferred.has(file)) candidates.push(...jsCandidates(file));
	}
	for (const file of [...readFiles('src', ['.php']), ...readFiles('includes', ['.php']), ...readFiles('templates', ['.php'])]) {
		if (!deferred.has(file)) candidates.push(...phpCandidates(file));
	}
	const catalog = 'src/Mcp/catalog.json';
	if (!deferred.has(catalog)) candidates.push(...catalogCandidates(catalog));
	return candidates;
}

test('member-facing strings use the D3 glossary terms', () => {
	const violations = [];
	for (const candidate of collectCandidates()) {
		for (const banned of BANNED) {
			if (!banned.pattern.test(candidate.text)) continue;
			const allowed = ALLOWLIST.some((entry) =>
				entry.rule === banned.id &&
				(entry.file === candidate.file || entry.file === '*') &&
				entry.match.test(candidate.text));
			if (!allowed) {
				violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" uses "${banned.id}" (${banned.reason}); use ${banned.replacement}`);
			}
		}
	}
	assert.deepEqual(violations, [], 'D3 glossary violations in member-facing strings');
});
