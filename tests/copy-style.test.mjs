import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from '@babel/parser';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');

// L-02 copy freeze (docs/IMPROVEMENT_PLAN_2026-12-12.md): member-facing
// strings use sentence case and British English. This test checks the
// string literals that members read: JSX text, button/menu-item children,
// the label-like props below, PHP __() strings, the MCP catalog text and
// the MCP guidance text in Guidance.php. It fails on Title Case phrases
// (two or more words, each capitalised, outside the proper-name list),
// American spellings, "..." for the ellipsis, em dashes, exclamation
// marks, and trailing full stops or colons on labels and buttons.

const LABEL_PROPS = new Set([
	'label', 'title', 'aria-label', 'ariaLabel', 'placeholder', 'inputLabel',
	'emptyText', 'confirmLabel', 'cancelLabel',
]);
// Member-facing props whose values are sentences, so a trailing full
// stop is correct there and is not checked.
const SENTENCE_PROPS = new Set([ 'description', 'hint', 'message', 'alt' ]);
// Label-like props where a trailing full stop is a violation. Placeholder
// examples may be whole sentences, so they are exempt here (but not from
// the case and spelling checks).
const TRAILING_PROPS = new Set([
	'label', 'title', 'aria-label', 'ariaLabel', 'inputLabel',
	'emptyText', 'confirmLabel', 'cancelLabel',
]);
const MEMBER_PROPS = new Set([ ...LABEL_PROPS, ...SENTENCE_PROPS ]);

// Proper names and label names that keep their capitals mid-phrase.
// Product and proper names (brief list), weekday and month names, the
// default status names (Pending, Done, Blocked are names, not prose),
// file-format and unit names, and keyboard key names.
const PROPER_WORDS = new Set([
	'Pandatask', 'IARF', 'Network', 'Gantt', 'Kanban', 'Google', 'Calendar',
	'WordPress', 'Mermaid', 'Markdown', 'BuddyPress', 'JavaScript', 'Unicode',
	'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday',
	'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August',
	'September', 'October', 'November', 'December',
	'English', 'ChatGPT', 'Claude', 'Gemini', 'Linux',
	'Pending', 'Done', 'Blocked',
	'WebP', 'MiB', 'KiB', 'JSON', 'Bash',
	'Enter', 'Esc', 'Space', 'Escape',
]);

// Legitimate remainders, each tied to one file (or '*') and one match,
// with the reason it is not a copy-style hit. Keep this list short.
const ALLOWLIST = [
	{ file: '*', match: /\bMedia Library\b/, reason: 'WordPress Media Library is a proper feature name' },
	{ file: '*', match: /Administration, Communications, Events, Governance, Research, and Technology/, reason: 'names of the standard categories that will be created, like status names' },
	{ file: 'src/components/task-form/TaskGeneralFields.jsx', match: /use More → Import Markdown/, reason: 'names the More menu and its Import Markdown item as labelled on screen' },
	{ file: 'src/Application/Board/BoardService.php', match: /Tasks$/, reason: 'board display-name fallback; board display names are owned by L-04' },
	{ file: 'src/Http/Rest/V1/WorkRouteHandler.php', match: /Not tracked/, reason: 'exact label of the completion option it names' },
	{ file: 'src/components/TaskCompletionDialog.jsx', match: /Not tracked/, reason: 'exact label of the completion option it names' },
	{ file: 'src/components/work/TaskTimeCard.jsx', match: /Not tracked/, reason: 'exact label of the completion option it names' },
	{ file: 'src/components/KanbanView.jsx', match: /Use Archive on the task instead/, reason: 'names the Archive action on the task as labelled on screen' },
	{ file: 'src/components/notes/NoteDesktopSource.jsx', match: /Text pasted into Capture/, reason: 'Capture names the capture feature in the existing wording retained by the L-05 wording freeze' },
	{ file: 'src/Integration/BuddyPress/GroupTasksExtension.php', match: /Tasks"? tab/, reason: 'BuddyPress Tasks tab name, capitalised as labelled on screen' },
	{ file: 'src/Integration/BuddyPress/GroupBugTrackerExtension.php', match: /"Bug tracker" tab/, reason: 'quoted BuddyPress tab label, capitalised as labelled on screen' },
	{ file: 'src/Mcp/catalog.json', match: /Application Password/, reason: 'WordPress Application Password is a proper feature name' },
	{ file: 'src/Mcp/catalog.json', match: /@\[Display Name\]\(UserID\)/, reason: 'mention syntax placeholder, shown as written' },
	{ file: 'src/Http/Rest/V1/ReportRouteHandler.php', match: /^Start and End date required for custom period$/, reason: 'existing API error text retained by the L-05 wording freeze' },
	{ file: 'src/Infrastructure/Privacy/CapturePrivacyRegistrar.php', match: /deleted Notes from being recreated/, reason: 'existing privacy erasure message retained by the L-05 wording freeze; Notes names the product entity' },
	{ file: 'src/components/notes/NoteHistory.jsx', match: /^Version %1\$s · %2\$s · Agent · %3\$s$/, reason: 'Agent is the existing revision origin label retained by the L-05 wording freeze' },
	{ file: 'src/components/notes/NoteHistory.jsx', match: /^Version %1\$s · %2\$s · Import · %3\$s$/, reason: 'Import is the existing revision origin label retained by the L-05 wording freeze' },
	{ file: 'src/Admin/AdminPage.php', match: /Claude Code\b/, reason: 'Claude Code is a product name' },
];

// American spellings to stop using, each with its British replacement.
const AMERICAN = [
	{ pattern: /\borganiz\w*/i, replacement: 'organise' },
	{ pattern: /\bfinaliz\w*/i, replacement: 'finalise' },
	{ pattern: /\bsummariz\w*/i, replacement: 'summarise' },
	{ pattern: /\banalyz\w*/i, replacement: 'analyse' },
	{ pattern: /\boptimiz\w*/i, replacement: 'optimise' },
	{ pattern: /\bcustomiz\w*/i, replacement: 'customise' },
	{ pattern: /\bminimiz\w*/i, replacement: 'minimise' },
	{ pattern: /\bmaximiz\w*/i, replacement: 'maximise' },
	{ pattern: /\brecogniz\w*/i, replacement: 'recognise' },
	{ pattern: /\butiliz\w*/i, replacement: 'use' },
	{ pattern: /\bemphasiz\w*/i, replacement: 'emphasise' },
	{ pattern: /\bstandardiz\w*/i, replacement: 'standardise' },
	{ pattern: /\bprioritiz\w*/i, replacement: 'prioritise' },
	{ pattern: /\bsynchroniz\w*/i, replacement: 'synchronise' },
	{ pattern: /\bgeneraliz\w*/i, replacement: 'generalise' },
	{ pattern: /\bcentraliz\w*/i, replacement: 'centralise' },
	{ pattern: /\bapologiz\w*/i, replacement: 'apologise' },
	{ pattern: /\bcharacteriz\w*/i, replacement: 'characterise' },
	{ pattern: /\bcolor(?:s|ed|ing)?\b/i, replacement: 'colour' },
	{ pattern: /\bcanceled\b|\bcanceling\b/i, replacement: 'cancelled / cancelling' },
	{ pattern: /\bcenters?\b|\bcentered\b|\bcentering\b/i, replacement: 'centre' },
	{ pattern: /\bbehaviors?\b/i, replacement: 'behaviour' },
	{ pattern: /\bfavorites?\b/i, replacement: 'favourite' },
	{ pattern: /\bcatalogs?\b|\bcataloged\b|\bcataloging\b/i, replacement: 'catalogue' },
	{ pattern: /\bgray\b/i, replacement: 'grey' },
];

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

function decodeEntities(text) {
	return text
		.replace(/&amp;/g, '&')
		.replace(/&lt;/g, '<')
		.replace(/&gt;/g, '>')
		.replace(/&quot;/g, '"')
		.replace(/&#39;|&apos;/g, "'");
}

function lineAt(code, start) {
	return code.slice(0, start).split('\n').length;
}

function templateText(node) {
	return node.quasis.map((quasi) => quasi.value.cooked ?? quasi.value.raw).join(' ');
}

// Collect { file, line, text, kind } where kind is 'label' for label-like
// props and button children (no trailing full stop) or 'sentence'.
function jsCandidates(file) {
	const code = read(file);
	const ast = parse(code, {
		sourceType: 'module',
		plugins: [ 'jsx', 'typescript' ],
	});
	const candidates = [];
	// fromProp marks a value given to a label-like prop, as opposed to text
	// inside a button, where "Due: {date}" is a prefix, not a label.
	const push = (node, raw, kind, complete = true, fromProp = false) => {
		const text = decodeEntities(raw).replace(/\s+/g, ' ').trim();
		if (text) candidates.push({ file, line: lineAt(code, node.start), text, kind, complete, fromProp });
	};
	const isCompleteTemplate = (node) =>
		node.expressions.length === 0 || (node.quasis.at(-1)?.value.cooked ?? '').trim().length > 0;
	const isButton = (name) => name === 'Button' || name === 'button' || name === 'MenuItem';

	function collectStrings(node, kind, inButton, fromProp = false) {
		if (!node || typeof node !== 'object') return;
		if (Array.isArray(node)) {
			node.forEach((child) => collectStrings(child, kind, inButton, fromProp));
			return;
		}
		if (node.type === 'JSXText') {
			if (inButton) push(node, node.value, 'label');
			return;
		}
		if (node.type === 'StringLiteral') {
			push(node, node.value, kind, true, fromProp);
			return;
		}
		if (node.type === 'TemplateLiteral') {
			push(node, templateText(node), kind, isCompleteTemplate(node), fromProp);
			return;
		}
		if (node.type === 'JSXElement') {
			const name = node.openingElement?.name?.name;
			const childInButton = inButton || isButton(name);
			(node.children || []).forEach((child) => collectStrings(child, kind, childInButton));
			return;
		}
		if (node.type === 'JSXExpressionContainer') {
			collectStrings(node.expression, kind, inButton, fromProp);
			return;
		}
		// Conditional/logical expressions inside buttons or member props:
		// walk their branches so every offered label is checked.
		for (const value of Object.values(node)) {
			if (value && typeof value === 'object') collectStrings(value, kind, inButton, fromProp);
		}
	}

	function visit(node) {
		if (!node || typeof node !== 'object') return;
		if (Array.isArray(node)) {
			node.forEach(visit);
			return;
		}
		if (node.type === 'JSXAttribute') {
			const attr = node.name?.name;
			if (attr && MEMBER_PROPS.has(attr) && node.value) {
				const kind = TRAILING_PROPS.has(attr) ? 'label' : 'sentence';
				if (node.value.type === 'StringLiteral') push(node.value, node.value.value, kind, true, true);
				else if (node.value.type === 'TemplateLiteral') push(node.value, templateText(node.value), kind, isCompleteTemplate(node.value), true);
				else if (node.value.type === 'JSXExpressionContainer') collectStrings(node.value.expression, kind, false, true);
				return;
			}
		}
		if (node.type === 'ObjectProperty') {
			const key = node.key?.name || node.key?.value;
			if (key && MEMBER_PROPS.has(key)) {
				// Data labels (board tabs, sort options, model warnings):
				// case and spelling are checked, but a trailing full stop
				// is not, as some model labels are whole sentences.
				collectStrings(node.value, 'sentence', false);
				return;
			}
		}
		if (node.type === 'JSXElement') {
			const name = node.openingElement?.name?.name;
			if (isButton(name)) {
				(node.children || []).forEach((child) => collectStrings(child, 'label', true));
			}
			(node.openingElement?.attributes || []).forEach(visit);
			(node.children || []).forEach((child) => {
				if (child.type !== 'JSXText') visit(child);
				else if (!isButton(name)) push(child, child.value, 'sentence');
			});
			return;
		}
		if (node.type === 'JSXText') {
			push(node, node.value, 'sentence');
			return;
		}
		if (node.type === 'CallExpression') {
			const callee = node.callee?.type === 'Identifier' ? node.callee.name : '';
			if ([ '__', '_x', '_n', '_nx' ].includes(callee)) {
				const args = node.arguments || [];
				const first = [ '__', '_x' ].includes(callee)
					? [ args[0] ]
					: [ args[0], args[ callee === '_n' ? 1 : 2 ] ];
				for (const arg of first) {
					if (!arg) continue;
					if (arg.type === 'StringLiteral') push(arg, arg.value, 'sentence', true);
					else if (arg.type === 'TemplateLiteral') push(arg, templateText(arg), 'sentence', isCompleteTemplate(arg));
				}
				return;
			}
		}
		for (const value of Object.values(node)) {
			if (value && typeof value === 'object') visit(value);
		}
	}
	visit(ast.program);
	return candidates;
}

function phpCandidates(file) {
	const candidates = [];
	const contents = read(file);
	const pattern = /(?:esc_html__|esc_attr__|esc_html_e|esc_attr_e|esc_attr_x|esc_html_x|_x|__)\s*\(\s*(['"])((?:\\.|(?!\1).)*)\1/g;
	for (const match of contents.matchAll(pattern)) {
		candidates.push({
			file,
			line: contents.slice(0, match.index).split('\n').length,
			text: match[2].replace(/\\'/g, "'").replace(/\\"/g, '"'),
			kind: 'sentence',
		});
	}
	return candidates;
}

// The MCP guidance resource text in Guidance.php is plain member-facing
// prose without __() calls, so it is scanned as string literals.
function guidanceCandidates(file) {
	const candidates = [];
	const contents = read(file);
	const pattern = /'((?:\\.|[^'\\])*)'/g;
	for (const match of contents.matchAll(pattern)) {
		const text = match[1];
		if (!/[A-Za-z]{2,}\s+[A-Za-z]/.test(text)) continue;
		candidates.push({
			file,
			line: contents.slice(0, match.index).split('\n').length,
			text,
			kind: 'sentence',
		});
	}
	return candidates;
}

function catalogCandidates(file) {
	const candidates = [];
	const raw = read(file);
	const lineOfText = (text) => {
		const index = raw.indexOf(text.slice(0, 50));
		return index >= 0 ? raw.slice(0, index).split('\n').length : 1;
	};
	const walk = (value, key) => {
		if (typeof value === 'string') {
			if (key === 'description' || key === 'title' || key === 'instructions') {
				candidates.push({ file, line: lineOfText(value), text: value, kind: key === 'title' ? 'label' : 'sentence', complete: true });
			}
		} else if (Array.isArray(value)) value.forEach((item) => walk(item, key));
		else if (value && typeof value === 'object') Object.entries(value).forEach(([k, v]) => walk(v, k));
	};
	walk(JSON.parse(raw), '');
	return candidates;
}

function isSkippedWord(word) {
	if (word.length === 1) return true; // ranges such as A-Z, and the pronoun I
	if (/^[A-Z]{2,}$/.test(word)) return true; // acronyms: URL, PDF, AI
	if (/^[A-Z]{2,}s$/.test(word)) return true; // acronym plurals: IDs, URLs
	if (PROPER_WORDS.has(word)) return true;
	return false;
}

function titleCaseWords(text) {
	// Each markup segment is a separate text run, so its first word is a
	// sentence start, as it was when JSX scanned inner nodes separately.
	const segments = text.split(/<[^>]*>/g);
	const violations = [];
	for (const segment of segments) {
		const clean = segment
			.replace(/%\d+\$[sdf]/g, ' ')
			.replace(/%(?:\d+\$)?[sdf]/g, ' ')
			.replace(/\{[^}]*\}/g, ' ');
		const tokens = clean.split(/\s+/).filter(Boolean);
		const proseTokens = tokens.filter((token) => !/[\d_=|/\\]/.test(token) && !token.includes('`') && !token.includes('{'));
		if (proseTokens.length < 2) continue;
		let atSentenceStart = true;
		for (const token of tokens) {
			// Code tokens (identifiers, formats such as YYYY-MM-DD, paths and
			// flags in backticks) are not prose, but a full stop on one still
			// ends a sentence for the next prose word.
			const isCodeToken = /[\d_=|/\\]/.test(token) || token.includes('`') || token.includes('{');
			if (!isCodeToken) {
				// Only the first word of each whitespace token is judged, so
				// the second half of a hyphenated word (Idempotency-Key,
				// read-only) is not flagged on its own capital.
				const word = (token.match(/[A-Za-z]+(?:['’][A-Za-z]+)?/) || [])[0];
				if (word) {
					if (atSentenceStart) {
						atSentenceStart = false;
					} else if (/^[A-Z][a-z]/.test(word) && !isSkippedWord(word)) {
						violations.push(word);
					}
				}
			}
			if (/[.!?:]$/.test(token)) atSentenceStart = true;
		}
	}
	return violations;
}

function collectCandidates() {
	const candidates = [];
	for (const file of readFiles('src', [ '.jsx', '.js', '.ts', '.tsx', '.mjs' ])) {
		candidates.push(...jsCandidates(file));
	}
	for (const file of [ ...readFiles('src', [ '.php' ]), ...readFiles('includes', [ '.php' ]), ...readFiles('templates', [ '.php' ]) ]) {
		candidates.push(...phpCandidates(file));
	}
	candidates.push(...guidanceCandidates('src/Mcp/Guidance.php'));
	candidates.push(...catalogCandidates('src/Mcp/catalog.json'));
	// The same JSX text can be reached as a button child and as a nested
	// element's text; keep one candidate per line and text, preferring
	// the stricter 'label' kind.
	const byKey = new Map();
	for (const candidate of candidates) {
		const key = `${candidate.file}|${candidate.line}|${candidate.text}`;
		const existing = byKey.get(key);
		if (!existing || (existing.kind !== 'label' && candidate.kind === 'label')) byKey.set(key, candidate);
	}
	return [ ...byKey.values() ];
}

test('member-facing strings use sentence case and British English', () => {
	const violations = [];
	for (const candidate of collectCandidates()) {
		const allowed = ALLOWLIST.some((entry) =>
			(entry.file === candidate.file || entry.file === '*') && entry.match.test(candidate.text));
		if (allowed) continue;
		for (const word of titleCaseWords(candidate.text)) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" is not sentence case ("${word}" is capitalised mid-phrase)`);
		}
		for (const american of AMERICAN) {
			if (american.pattern.test(candidate.text)) {
				violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" uses American spelling; use ${american.replacement}`);
			}
		}
		if (candidate.text.includes('...')) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" uses "..."; use "…"` );
		}
		if (candidate.text.includes('—')) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" uses an em dash`);
		}
		if (candidate.text.includes('!')) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" uses an exclamation mark`);
		}
		// No trailing full stops on labels and buttons. Question marks are
		// fine ("Delete this comment?"), template fragments that continue
		// with an expression are incomplete, and longer label-prop values
		// are sentences in all but name ("Drag to move. …").
		const wordCount = (candidate.text.match(/[A-Za-z]+/g) || []).length;
		if (candidate.kind === 'label' && candidate.complete !== false && wordCount >= 1 && wordCount <= 6 && /\.$/.test(candidate.text.trim())) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" ends with a full stop; labels and buttons do not`);
		}
		// Nor trailing colons on label props: a field label sits above its
		// control and needs none ("Move to board", not "Move to board:").
		if (candidate.kind === 'label' && candidate.fromProp && candidate.complete !== false && wordCount >= 1 && wordCount <= 6 && /:$/.test(candidate.text.trim())) {
			violations.push(`${candidate.file}:${candidate.line}: "${candidate.text}" ends with a colon; labels and buttons do not`);
		}
	}
	assert.deepEqual(violations, [], 'copy-style violations in member-facing strings');
});
