import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { parse } from '@babel/parser';
import { parsePo } from '../scripts/i18n-json.mjs';

const require = createRequire(import.meta.url);
const webpack = require('webpack');
const sass = require('sass');
const { chromium } = require('playwright');
const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));

// Pseudo-locale (L-05): every source string in the POT is wrapped in
// brackets with accented letters in the test only, then loaded with
// wp.i18n.setLocaleData. Any visible English text that is not fixture
// data stays plain ASCII and fails the scan.

const ACCENTS = {
	a: 'á', b: 'ƀ', c: 'ç', d: 'ð', e: 'é', f: 'ƒ', g: 'ĝ', h: 'ĥ',
	i: 'í', j: 'ĵ', k: 'ķ', l: 'ļ', m: 'ḿ', n: 'ñ', o: 'ó', p: 'ṕ',
	q: 'ɋ', r: 'ŕ', s: 'š', t: 'ţ', u: 'ú', v: 'ṽ', w: 'ŵ', x: 'ẋ',
	y: 'ý', z: 'ž',
};

export function pseudoText(source) {
	let result = '';
	for (let index = 0; index < source.length; index += 1) {
		const char = source[index];
		if (char === '%') {
			const placeholder = /^%(\d+\$)?[sdf]/.exec(source.slice(index));
			if (placeholder) {
				result += placeholder[0];
				index += placeholder[0].length - 1;
				continue;
			}
		}
		if (char === '<') {
			const tag = /^<[^>]*>/.exec(source.slice(index));
			if (tag) {
				result += tag[0];
				index += tag[0].length - 1;
				continue;
			}
		}
		if (char === '&') {
			const entity = /^&[a-zA-Z0-9#]+;/.exec(source.slice(index));
			if (entity) {
				result += entity[0];
				index += entity[0].length - 1;
				continue;
			}
		}
		if (/[A-Z]/.test(char)) {
			result += (ACCENTS[char.toLowerCase()] || char).toUpperCase();
		} else if (ACCENTS[char]) {
			result += ACCENTS[char];
		} else {
			result += char;
		}
	}
	return `[${result}]`;
}

export function buildPseudoMessages(potText) {
	const messages = {};
	for (const entry of parsePo(potText)) {
		if (entry.msgid === '') continue;
		const key = entry.msgctxt
			? `${entry.msgctxt}\u0004${entry.msgid}`
			: entry.msgid;
		if (entry.msgid_plural !== null) {
			messages[key] = [
				pseudoText(entry.msgid),
				pseudoText(entry.msgid_plural),
			];
		} else {
			messages[key] = [pseudoText(entry.msgid)];
		}
	}
	return messages;
}

// Every string in a fixture is fixture data or fixture chrome: allow it
// so a scan flags product English, not the harness around it.
function fixtureDataCandidates(source) {
	const candidates = new Set();
	const addText = (value) => {
		const trimmed = value.replace(/\s+/g, ' ').trim();
		if (trimmed.length >= 2 && /[A-Za-z]/.test(trimmed)) candidates.add(trimmed);
		if (!trimmed.includes('<')) return;
		const stripped = trimmed
			.replace(/<[^>]+>/g, '\n')
			.replace(/&amp;/g, '&')
			.replace(/&lt;/g, '<')
			.replace(/&gt;/g, '>')
			.replace(/&quot;/g, '"')
			.replace(/&#39;|&apos;/g, "'");
		for (const piece of stripped.split('\n')) {
			const text = piece.replace(/\s+/g, ' ').trim();
			if (text.length >= 2 && /[A-Za-z]/.test(text)) candidates.add(text);
		}
	};
	const ast = parse(source, {
		sourceType: 'module',
		plugins: [ 'jsx', 'typescript' ],
	});
	(function walk(node) {
		if (!node || typeof node !== 'object') return;
		if (Array.isArray(node)) {
			node.forEach(walk);
			return;
		}
		if (node.type === 'StringLiteral') addText(node.value);
		if (node.type === 'TemplateElement') addText(node.value.cooked ?? node.value.raw);
		if (node.type === 'JSXText') addText(node.value);
		for (const value of Object.values(node)) {
			if (value && typeof value === 'object') walk(value);
		}
	})(ast.program);
	return [ ...candidates ].sort((left, right) => right.length - left.length);
}

const compileFixture = async (fixture, messages) => {
	const output = await fs.mkdtemp(path.join(os.tmpdir(), `pandatask-pseudo-${fixture}-`));
	const prelude = path.join(output, 'pseudo-prelude.js');
	const localeData = {
		'': {
			domain: 'messages',
			lang: 'en_PSEUDO',
			'plural-forms': 'nplurals=2; plural=(n != 1);',
		},
		...messages,
	};
	await fs.writeFile(
		prelude,
		`import { setLocaleData } from '@wordpress/i18n';\nsetLocaleData(${ JSON.stringify(localeData) }, 'pandatask');\n`
	);
	const compiler = webpack({
		mode: 'development',
		devtool: false,
		entry: [ prelude, path.join(root, `tests/fixtures/${fixture}.jsx`) ],
		output: { path: output, filename: 'fixture.js' },
		resolve: {
			extensions: [ '.js', '.jsx', '.ts', '.tsx', '.mjs' ],
			modules: [ path.join(root, 'node_modules'), 'node_modules' ],
		},
		module: {
			rules: [
				{
					test: /\.[jt]sx?$/,
					exclude: /node_modules/,
					use: {
						loader: require.resolve('babel-loader'),
						options: {
							babelrc: false,
							configFile: false,
							presets: [
								require.resolve('@babel/preset-react'),
								require.resolve('@babel/preset-typescript'),
							],
						},
					},
				},
				{ test: /\.scss$/, type: 'asset/source' },
				{ test: /\.css$/, type: 'asset/source' },
				{
					test: /node_modules[\\/]mermaid[\\/]dist[\\/]/,
					parser: { dynamicImportMode: 'eager' },
				},
			],
		},
	});
	await new Promise((resolve, reject) =>
		compiler.run((error, stats) => {
			compiler.close(() => {});
			if (error || stats.hasErrors()) {
				reject(error || new Error(stats.toString({ all: false, errors: true })));
			} else resolve();
		})
	);
	const optionalCss = [];
	try {
		optionalCss.push(await fs.readFile(path.join(root, 'assets/css/appearance-tokens.css'), 'utf8'));
	} catch (error) {
		if (error.code !== 'ENOENT') throw error;
	}
	const css = [
		...optionalCss,
		sass.compile(path.join(root, 'assets/scss/main.scss'), { silenceDeprecations: [ 'legacy-js-api' ] }).css,
		sass.compile(path.join(root, 'assets/scss/components/_notes.scss'), { silenceDeprecations: [ 'legacy-js-api' ] }).css,
		sass.compile(path.join(root, 'assets/scss/components/_rich-content.scss'), { silenceDeprecations: [ 'legacy-js-api' ] }).css,
		sass.compile(path.join(root, 'assets/scss/components/_work-reporting.scss'), { silenceDeprecations: [ 'legacy-js-api' ] }).css,
	].join('\n');
	await fs.writeFile(path.join(output, 'fixture.css'), css);
	await fs.writeFile(
		path.join(output, 'index.html'),
		'<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Pandatask pseudo locale</title><link rel="stylesheet" href="fixture.css"><style>body{margin:0;padding:16px;font-family:system-ui}</style><div id="root"></div><script src="fixture.js"></script></html>'
	);
	const server = http.createServer(async (request, response) => {
		const pathname = new URL(request.url, 'http://localhost').pathname;
		const filename = pathname === '/' ? 'index.html' : path.basename(pathname);
		response.setHeader('Cache-Control', 'no-store');
		response.setHeader(
			'Content-Type',
			filename.endsWith('.js')
				? 'text/javascript'
				: filename.endsWith('.css')
					? 'text/css'
					: 'text/html'
		);
		try {
			response.end(await fs.readFile(path.join(output, filename)));
		} catch {
			response.writeHead(404).end();
		}
	});
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	return {
		base: `http://127.0.0.1:${ server.address().port }`,
		close: async () => {
			await new Promise((resolve) => server.close(resolve));
			await fs.rm(output, { recursive: true, force: true });
		},
	};
};

const potText = await fs.readFile(path.join(root, 'languages/pandatask.pot'), 'utf8');
const pseudoMessages = buildPseudoMessages(potText);
const pseudo = (text) => pseudoMessages[text]?.[0] ?? pseudoText(text);

const scanPage = async (page, surface) => {
	const violations = await page.evaluate(() => {
		const normalize = (text) => text.replace(/\s+/g, ' ').trim();
		const candidates = window.__pseudoFixtureCandidates || [];
		const MONTHS = 'Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec|January|February|March|April|May|June|July|August|September|October|November|December|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday|Mon|Tue|Wed|Thu|Fri|Sat|Sun|AM|PM';
		const isAllowedData = (text) => {
			const trimmed = normalize(text);
			if (!trimmed) return true;
			if (!/[A-Za-z]/.test(trimmed)) return true;
			const withoutDates = trimmed.replace(new RegExp(`\\b(?:${ MONTHS })\\b`, 'g'), '');
			if (!withoutDates || /^[\d\s.,:;/+–—-]+$/.test(withoutDates)) return true;
			for (const candidate of candidates) {
				if (trimmed === candidate) return true;
				if (candidate.length >= 6 && trimmed.startsWith(candidate)) return true;
			}
			return false;
		};
		const stripPseudoSpans = (text) => {
			let remaining = '';
			let index = 0;
			while (index < text.length) {
				if (text[index] === '[') {
					const close = text.indexOf(']', index + 1);
					if (close !== -1) {
						index = close + 1;
						continue;
					}
				}
				remaining += text[index];
				index += 1;
			}
			return remaining;
		};
		const englishOutside = (text) => {
			const leftover = stripPseudoSpans(text);
			if (!/[A-Za-z]/.test(leftover)) return false;
			if (isAllowedData(leftover)) return false;
			if (isAllowedData(text)) return false;
			return true;
		};
		const isVisible = (element) => {
			for (let node = element; node && node.nodeType === 1; node = node.parentElement) {
				if (node.hidden || node.getAttribute('aria-hidden') === 'true' && node !== element) return false;
				const style = getComputedStyle(node);
				if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') return false;
			}
			return true;
		};
		const isSkipped = (element) =>
			Boolean(element.closest('script,style,noscript,template,textarea,[contenteditable="true"],.ProseMirror,.iarf-mermaid,.pandat69-rich-content-rendered'));
		const describe = (element) => {
			const tag = element.tagName.toLowerCase();
			const classes = typeof element.className === 'string' && element.className
				? `.${ element.className.trim().split(/\s+/).slice(0, 2).join('.') }`
				: '';
			return `${ tag }${ classes }`;
		};
		const report = [];
		const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
		while (walker.nextNode()) {
			const node = walker.currentNode;
			const element = node.parentElement;
			if (!element || isSkipped(element) || !isVisible(element)) continue;
			const text = normalize(node.nodeValue || '');
			if (englishOutside(text)) {
				report.push(`text in ${ describe(element) }: "${ text.slice(0, 120) }"`);
			}
		}
		for (const element of document.querySelectorAll('*')) {
			if (isSkipped(element) || !isVisible(element)) continue;
			for (const attribute of [ 'aria-label', 'title', 'placeholder', 'alt' ]) {
				const value = element.getAttribute(attribute);
				if (!value) continue;
				if (englishOutside(value)) {
					report.push(`${ attribute } on ${ describe(element) }: "${ value.slice(0, 120) }"`);
				}
			}
		}
		return report;
	});
	assert.deepEqual(
		violations,
		[],
		`untranslated English on ${ surface } (pseudo-locale must wrap every visible string):\n${ violations.join('\n') }`
	);
};

const browser = await chromium.launch({
	headless: true,
	args: [ '--disable-gpu', '--disable-dev-shm-usage' ],
});
const errors = [];
let compiled;
try {
	// Board in every view, then a lazily loaded task-detail dialog.
	compiled = await compileFixture('filters', pseudoMessages);
	const fixtures = {
		filters: await fs.readFile(path.join(root, 'tests/fixtures/filters.jsx'), 'utf8'),
		'form-layout': await fs.readFile(path.join(root, 'tests/fixtures/form-layout.jsx'), 'utf8'),
		'notes-ui': await fs.readFile(path.join(root, 'tests/fixtures/notes-ui.jsx'), 'utf8'),
		inbox: await fs.readFile(path.join(root, 'tests/fixtures/inbox.jsx'), 'utf8'),
		'work-reporting': await fs.readFile(path.join(root, 'tests/fixtures/work-reporting.jsx'), 'utf8'),
		'task-details': await fs.readFile(path.join(root, 'tests/fixtures/task-details.jsx'), 'utf8'),
	};
	const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
	const page = await context.newPage();
	page.on('pageerror', (error) => errors.push(`filters: ${ error.message }`));
	page.addInitScript((candidates) => {
		window.__pseudoFixtureCandidates = candidates;
	}, fixtureDataCandidates(fixtures.filters));
	await page.goto(compiled.base);
	await page.locator('.pandat69-compact-title').first().waitFor({ timeout: 20000 });
	await scanPage(page, 'board compact view');
	const appearanceLabel = pseudo('Appearance: %s').replace('%s', pseudo('System'));
	await page.getByRole('button', { name: appearanceLabel }).click();
	await page.waitForTimeout(200);
	await scanPage(page, 'appearance menu');
	await page.keyboard.press('Escape');
	await page.waitForTimeout(200);
	for (const view of [ 'List', 'Kanban', 'Calendar', 'Gantt' ]) {
		await page.getByRole('radio', { name: pseudo(view) }).click();
		await page.waitForTimeout(400);
		await scanPage(page, `board ${ view } view`);
	}
	await page.getByRole('radio', { name: pseudo('Compact') }).click();
	await page.locator('.pandat69-compact-title').first().click();
	await page.getByRole('dialog').waitFor({ timeout: 15000 });
	await page.waitForTimeout(400);
	await scanPage(page, 'lazily loaded task dialog');
	await context.close();
	await compiled.close();
	compiled = null;

	// Remaining fixtures: each compiled separately, pages share one
	// browser and scan their visible product text and accessible labels.
	const others = [
		{ fixture: 'form-layout', query: '?form=task', wait: 'select[name="project_id"], input[name="name"], form', surface: 'task form' },
		{ fixture: 'form-layout', query: '?form=completion', wait: 'dialog[open], .pandat69-completion-dialog', surface: 'completion dialog' },
		{ fixture: 'form-layout', query: '?form=board-settings', wait: '.pandat69-board-settings, .pandat69-status-manager', surface: 'board settings' },
		{ fixture: 'notes-ui', query: '?mode=edit', wait: 'dialog[open]', surface: 'notes dialog' },
		{ fixture: 'inbox', query: '', wait: '.pandat69-inbox, main', surface: 'Inbox' },
		{ fixture: 'work-reporting', query: '', wait: '.pandat69-root, main', surface: 'work log' },
		{ fixture: 'task-details', query: '', wait: '.pandat69-task-detail, .pandat69-root', surface: 'task detail' },
	];
	const byFixture = new Map();
	for (const entry of others) {
		if (!byFixture.has(entry.fixture)) {
			byFixture.set(entry.fixture, await compileFixture(entry.fixture, pseudoMessages));
		}
		const server = byFixture.get(entry.fixture);
		const otherContext = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const otherPage = await otherContext.newPage();
		otherPage.on('pageerror', (error) => errors.push(`${ entry.fixture }: ${ error.message }`));
		otherPage.addInitScript((candidates) => {
			window.__pseudoFixtureCandidates = candidates;
		}, fixtureDataCandidates(fixtures[entry.fixture]));
		await otherPage.goto(server.base + '/' + entry.query);
		await otherPage.locator(entry.wait).first().waitFor({ timeout: 20000 });
		await otherPage.waitForTimeout(600);
		await scanPage(otherPage, entry.surface);
		await otherContext.close();
	}
	for (const server of byFixture.values()) await server.close();
	assert.deepEqual(errors, [], `page errors in pseudo-locale run:\n${ errors.join('\n') }`);
	console.log('Pseudo-locale UI passed: every visible string is wrapped and translated, including lazy views and dialogs.');
} catch (error) {
	if (compiled) await compiled.close().catch(() => {});
	throw error;
} finally {
	await browser.close();
}
