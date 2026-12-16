import assert from 'node:assert/strict';
import { test } from 'node:test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { compile } from 'sass';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const css = compile(path.join(root, 'assets/scss/main.scss'), { style: 'expanded' }).css;

// Small rule parser for the compiled stylesheet: records each leaf rule with
// its selector text and the at-rules (for example @media) enclosing it.
function parseRules(text) {
	const source = text.replace(/\/\*[\s\S]*?\*\//g, '');
	const rules = [];
	const stack = [];
	let segment = '';
	const append = (chunk) => {
		if (stack.length) stack[stack.length - 1].body += chunk;
	};
	for (const ch of source) {
		if (ch === '{') {
			stack.push({ prelude: segment.trim(), body: '', media: stack.map((frame) => frame.prelude) });
			segment = '';
		} else if (ch === ';') {
			append(segment + ch);
			segment = '';
		} else if (ch === '}') {
			append(segment);
			segment = '';
			const frame = stack.pop();
			if (frame && !frame.prelude.startsWith('@')) {
				rules.push({ selector: frame.prelude, media: frame.media, body: frame.body });
			}
		} else {
			segment += ch;
		}
	}
	return rules;
}

const normalizeSelector = (selector) =>
	selector
		.replace(/=("[^"]+"|'[^']+')/g, (match) => match.replace(/['"]/g, ''))
		.replace(/\s+/g, ' ')
		.trim();

const normalizeValue = (value) => value.replace(/\s+/g, ' ').trim();

const rules = parseRules(css).map((rule) => ({
	...rule,
	selector: normalizeSelector(rule.selector),
	media: rule.media.map((entry) => normalizeValue(entry)),
	body: normalizeValue(rule.body),
}));

const selectorParts = (rule) => rule.selector.split(',').map((part) => part.trim());

function rulesFor(selector) {
	return rules.filter((rule) => selectorParts(rule).includes(selector));
}

function declarationIn(ruleList, property) {
	for (const rule of ruleList) {
		const match = rule.body.match(new RegExp(`${property.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}:\\s*([^;]+)`));
		if (match) return normalizeValue(match[1]);
	}
	return undefined;
}

// The Scales table in docs/UI_SYSTEM.md, expanded into token names.
function scaleTokensFromDoc() {
	const doc = fs.readFileSync(path.join(root, 'docs/UI_SYSTEM.md'), 'utf8');
	const section = doc.slice(doc.indexOf('### Scales'), doc.indexOf('Cards and rows'));
	const tokens = [];
	for (const line of section.split('\n')) {
		if (!line.startsWith('|') || line.includes('---') || line.includes('Scale |')) continue;
		const cells = line.split('|').map((cell) => cell.trim());
		const tokenCell = cells[2];
		const valueCell = cells[3];
		const rawTokens = [...tokenCell.matchAll(/`([^`]+)`/g)].map((match) => match[1]);
		let lastFull;
		for (const raw of rawTokens) {
			if (raw.includes('*')) {
				// Layer row: names come from the values cell (`base` 0, `sticky` 10, ...).
				for (const name of valueCell.matchAll(/`([a-z]+)`/g)) {
					tokens.push(`--pandatask-layer-${name[1]}`);
				}
			} else if (raw.startsWith('--')) {
				if (tokenCell.includes(' to ') && /-\d+$/.test(raw) && rawTokens.length > 1) {
					// Spacing range `--pandatask-space-1` to `-6`: expand 1 to 6.
					const start = Number(raw.match(/-(\d+)$/)[1]);
					const endToken = rawTokens.find((token) => /^-\d+$/.test(token));
					const end = Number(endToken.slice(1));
					const prefix = raw.replace(/-\d+$/, '-');
					for (let n = start; n <= end; n++) tokens.push(`${prefix}${n}`);
					lastFull = raw;
				} else {
					tokens.push(raw);
					lastFull = raw;
				}
			} else if (raw.startsWith('-')) {
				if (lastFull && /-\d+$/.test(lastFull) && /\d/.test(raw.slice(1))) {
					// Already handled by the range expansion above.
					continue;
				}
				tokens.push(`${lastFull.replace(/-[^-]+$/, '')}${raw}`);
			}
		}
	}
	return tokens;
}

const EXPECTED_SCALE_VALUES = {
	'--pandatask-space-1': '4px',
	'--pandatask-space-2': '8px',
	'--pandatask-space-3': '12px',
	'--pandatask-space-4': '16px',
	'--pandatask-space-5': '24px',
	'--pandatask-space-6': '32px',
	'--pandatask-radius-control': '4px',
	'--pandatask-radius-surface': '8px',
	'--pandatask-radius-pill': '999px',
	'--pandatask-text-xs': '0.75rem',
	'--pandatask-text-sm': '0.875rem',
	'--pandatask-text-md': '1rem',
	'--pandatask-text-lg': '1.25rem',
	'--pandatask-text-xl': '1.5rem',
	'--pandatask-weight-regular': '400',
	'--pandatask-weight-strong': '600',
	'--pandatask-weight-heading': '700',
	'--pandatask-leading-body': '1.5',
	'--pandatask-leading-tight': '1.25',
	'--pandatask-control-sm': '32px',
	'--pandatask-control-md': '40px',
	'--pandatask-control-touch': '44px',
	'--pandatask-layer-base': '0',
	'--pandatask-layer-sticky': '10',
	'--pandatask-layer-dropdown': '100',
	'--pandatask-layer-popover': '200',
	'--pandatask-layer-overlay': '300',
	'--pandatask-layer-dialog': '400',
	'--pandatask-layer-toast': '500',
};

const BASE_SELECTOR = '[data-pandatask-mode]';
const DARK_TOKEN = '[data-pandatask-mode=dark]';
const LIGHT_TOKEN = '[data-pandatask-mode=light]';
const MEDIA_DARK_TOKEN = /prefers-color-scheme:\s*dark/;

const LIGHT_SHADOWS = {
	'--pandatask-shadow-raised': '0 1px 2px rgb(15 23 42 / 0.08), 0 1px 3px rgb(15 23 42 / 0.06)',
	'--pandatask-shadow-overlay': '0 4px 12px rgb(15 23 42 / 0.12), 0 1px 3px rgb(15 23 42 / 0.08)',
	'--pandatask-shadow-dialog': '0 12px 32px rgb(15 23 42 / 0.18)',
	'--pandatask-scrim': 'rgb(15 23 42 / 0.45)',
};
const DARK_SHADOWS = {
	'--pandatask-shadow-raised': '0 1px 2px rgb(0 0 0 / 0.45)',
	'--pandatask-shadow-overlay': '0 6px 16px rgb(0 0 0 / 0.5), 0 0 0 1px rgb(255 255 255 / 0.06)',
	'--pandatask-shadow-dialog': '0 12px 40px rgb(0 0 0 / 0.6), 0 0 0 1px rgb(255 255 255 / 0.08)',
	'--pandatask-scrim': 'rgb(0 0 0 / 0.6)',
};

test('every token in the UI_SYSTEM Scales table is declared with its value', () => {
	const fromDoc = scaleTokensFromDoc();
	assert.deepEqual(
		[...fromDoc].sort(),
		[...Object.keys(EXPECTED_SCALE_VALUES), '--pandatask-shadow-raised', '--pandatask-shadow-overlay', '--pandatask-shadow-dialog'].sort(),
	);

	for (const [token, value] of Object.entries(EXPECTED_SCALE_VALUES)) {
		const declared =
			declarationIn(rulesFor(BASE_SELECTOR), token) ??
			declarationIn(rulesFor(LIGHT_TOKEN), token) ??
			declarationIn(rules.filter((rule) => selectorParts(rule).includes(':root')), token);
		assert.equal(declared, value, `${token} should be ${value}, got ${declared}`);
	}
	for (const token of Object.keys(LIGHT_SHADOWS)) {
		assert.ok(
			rulesFor(BASE_SELECTOR).some((rule) => rule.body.includes(`${token}:`)),
			`${token} should be declared on the pandatask appearance selector`,
		);
	}
});

test('light shadows and scrim use the values fixed in the brief', () => {
	for (const [token, value] of Object.entries(LIGHT_SHADOWS)) {
		assert.equal(declarationIn(rulesFor(BASE_SELECTOR), token), value, `${token} light value`);
	}
});

test('all three dark selectors redefine the shadows and the scrim', () => {
	const explicitDark = rules.filter((rule) => rule.selector.includes(DARK_TOKEN) && !rule.selector.includes(':not(') && rule.media.length === 0);
	assert.ok(explicitDark.length > 0, 'explicit dark selector rule should exist');
	for (const [token, value] of Object.entries(DARK_SHADOWS)) {
		assert.equal(declarationIn(explicitDark, token), value, `${token} explicit dark value`);
	}

	const mediaDark = rules.filter(
		(rule) => rule.selector.includes(BASE_SELECTOR) && rule.media.some((entry) => MEDIA_DARK_TOKEN.test(entry)),
	);
	assert.ok(mediaDark.length > 0, 'prefers-color-scheme dark selector rule should exist');
	for (const [token, value] of Object.entries(DARK_SHADOWS)) {
		assert.equal(declarationIn(mediaDark, token), value, `${token} media dark value`);
	}
});

function assertRuleUsesToken({ selectorPart, token, rawChannels }) {
	const matching = rules.filter((rule) => rule.selector.includes(selectorPart));
	assert.ok(matching.length > 0, `compiled rule containing ${selectorPart} should exist`);
	assert.ok(
		matching.some((rule) => rule.body.includes(`var(${token})`)),
		`${selectorPart} should use var(${token})`,
	);
	if (rawChannels) {
		const pattern = new RegExp(rawChannels.join('[\\s,/]+'));
		for (const rule of matching) {
			assert.doesNotMatch(rule.body, pattern, `${selectorPart} should no longer contain the raw colour ${rawChannels.join(',')}`);
		}
	}
}

test('replaced raw colours no longer appear in the compiled component rules', () => {
	assertRuleUsesToken({ selectorPart: 'dialog.pandat69-react-modal::backdrop', token: '--pandatask-scrim', rawChannels: ['0', '0', '0', '0.75'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-modal-overlay', token: '--pandatask-scrim', rawChannels: ['0', '0', '0', '0.75'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-kanban-placeholder', token: '--pandatask-kanban-placeholder', rawChannels: ['9', '30', '66'] });
	assertRuleUsesToken({
		selectorPart: '.pandat69-kanban-card.pandat69-kanban-drop-target',
		token: '--pandatask-kanban-drop-outline',
		rawChannels: ['56', '77', '104'],
	});
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-today-line', token: '--pandatask-gantt-today-line', rawChannels: ['214', '54', '56'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-bar.kind-parent-summary', token: '--pandatask-gantt-rollup-fill', rawChannels: ['56', '77', '104'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-own-range', token: '--pandatask-gantt-own-range-fill', rawChannels: ['56', '77', '104'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-bar.has-warning', token: '--pandatask-gantt-warning-fill', rawChannels: ['233', '180', '76'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-legend i.is-rollup', token: '--pandatask-gantt-rollup-fill', rawChannels: ['56', '77', '104'] });
	assertRuleUsesToken({ selectorPart: '.pandat69-gantt-legend i.has-warning', token: '--pandatask-gantt-warning-fill', rawChannels: ['233', '180', '76'] });
});

test('the work log header is a plain heading row, not a hero card', () => {
	const matching = rules.filter((rule) => rule.selector.includes('.pandat69-work-log-header'));
	assert.ok(matching.length > 0, 'compiled rule containing .pandat69-work-log-header should exist');
	for (const rule of matching) {
		assert.doesNotMatch(rule.body, /gradient|work-log-glow/, '.pandat69-work-log-header should carry no gradient or glow');
	}
});

test('the Kanban drag outline is a class, not an inline raw colour', () => {
	const source = fs.readFileSync(path.join(root, 'src/components/KanbanCard.jsx'), 'utf8');
	assert.doesNotMatch(source, /#384D68/i);
	assert.doesNotMatch(source, /56,\s*77,\s*104/);
	assert.match(source, /pandat69-kanban-drop-target/);
});

test('SCSS scale variables that can alias a token do, and the arithmetic one stays', () => {
	const variables = fs.readFileSync(path.join(root, 'assets/scss/base/_variables.scss'), 'utf8');
	assert.match(variables, /\$border-radius:\s*var\(--pandatask-radius-control\)/);
	assert.match(variables, /\$font-size-base:\s*var\(--pandatask-text-sm\)/);
	// $spacing-unit is used in arithmetic ($spacing-unit * 2.5 in _modal.scss) and
	// 10px is not a step on the spacing scale, so it cannot become a var() alias.
	assert.match(variables, /\$spacing-unit:\s*10px/);
});
