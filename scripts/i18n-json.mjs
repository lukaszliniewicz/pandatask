#!/usr/bin/env node
// Builds one combined WordPress script-translation JSON catalogue per
// languages/pandatask-<locale>.po (L-05). The JavaScript bundle is split
// into main.js plus many lazy chunks, and WordPress keys Json files by
// script handle or source path, so every JavaScript string of the domain
// ships in a single file loaded for the main script handle.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const languagesDir = path.join(root, 'languages');
const DEFAULT_PLURAL_FORMS = 'nplurals=2; plural=(n != 1);';

function unescapePo(value) {
	return value.replace(/\\([\\"ntr])/g, (_, symbol) => {
		if (symbol === 'n') return '\n';
		if (symbol === 't') return '\t';
		if (symbol === 'r') return '\r';
		if (symbol === '"') return '"';
		return '\\';
	});
}

function flush(entries, current) {
	if (!current || current.msgid === null) return;
	entries.push(current);
}

// Minimal PO parser: msgctxt, msgid, msgid_plural, msgstr and msgstr[N],
// with multi-line quoted continuations. Comments and source references
// are ignored.
export function parsePo(text) {
	const entries = [];
	let current = null;
	let field = null;
	let pluralIndex = null;
	const start = () => {
		flush(entries, current);
		current = {
			msgctxt: null,
			msgid: null,
			msgid_plural: null,
			msgstr: '',
			plurals: [],
		};
		field = null;
		pluralIndex = null;
	};
	start();
	for (const rawLine of text.split(/\r?\n/)) {
		const line = rawLine.trim();
		if (line === '') {
			start();
			continue;
		}
		if (line.startsWith('#')) continue;
		const quoted = /^"(.*)"$/.exec(line);
		if (quoted) {
			if (field === 'msgstr' && pluralIndex !== null) {
				current.plurals[pluralIndex] += unescapePo(quoted[1]);
			} else if (field && field !== 'msgstr[]') {
				current[field] += unescapePo(quoted[1]);
			}
			continue;
		}
		let match = /^msgctxt\s+"(.*)"$/.exec(line);
		if (match) {
			current.msgctxt = unescapePo(match[1]);
			field = 'msgctxt';
			pluralIndex = null;
			continue;
		}
		match = /^msgid\s+"(.*)"$/.exec(line);
		if (match) {
			current.msgid = unescapePo(match[1]);
			field = 'msgid';
			pluralIndex = null;
			continue;
		}
		match = /^msgid_plural\s+"(.*)"$/.exec(line);
		if (match) {
			current.msgid_plural = unescapePo(match[1]);
			field = 'msgid_plural';
			pluralIndex = null;
			continue;
		}
		match = /^msgstr\[(\d+)\]\s+"(.*)"$/.exec(line);
		if (match) {
			pluralIndex = Number(match[1]);
			current.plurals[pluralIndex] = unescapePo(match[2]);
			field = 'msgstr';
			continue;
		}
		match = /^msgstr\s+"(.*)"$/.exec(line);
		if (match) {
			current.msgstr = unescapePo(match[1]);
			field = 'msgstr';
			pluralIndex = null;
			continue;
		}
	}
	flush(entries, current);
	return entries;
}

function headerField(header, name) {
	const match = new RegExp(`^${name}:\\s*(.*)$`, 'm').exec(header);
	return match ? match[1].trim() : '';
}

// Builds the combined Jed catalogue WordPress prints through
// wp_set_script_translations: the same shape `wp i18n make-json`
// writes for one source file, holding every string of the locale.
export function poToJed(poText, locale) {
	const entries = parsePo(poText);
	const messages = {};
	let language = locale;
	let pluralForms = DEFAULT_PLURAL_FORMS;
	for (const entry of entries) {
		if (entry.msgid === '') {
			const header = entry.msgstr;
			language = headerField(header, 'Language') || locale;
			pluralForms = headerField(header, 'Plural-Forms') || DEFAULT_PLURAL_FORMS;
			continue;
		}
		const key = entry.msgctxt ? `${entry.msgctxt}\u0004${entry.msgid}` : entry.msgid;
		if (entry.msgid_plural !== null) {
			if (!entry.plurals.some((form) => form !== '')) continue;
			messages[key] = entry.plurals.map((form) => form ?? '');
		} else {
			if (entry.msgstr === '') continue;
			messages[key] = [entry.msgstr];
		}
	}
	return {
		domain: 'messages',
		locale_data: {
			messages: {
				'': {
					domain: 'messages',
					lang: language,
					'plural-forms': pluralForms,
				},
				...messages,
			},
		},
	};
}

function main() {
	if (!fs.existsSync(languagesDir)) {
		console.log('No languages directory; nothing to build.');
		return;
	}
	const files = fs
		.readdirSync(languagesDir)
		.filter((name) => /^pandatask-.+\.po$/.test(name))
		.sort();
	for (const file of files) {
		const locale = file.slice('pandatask-'.length, -'.po'.length);
		if (!/^[a-zA-Z0-9_@-]+$/.test(locale)) {
			throw new Error(`Invalid locale in translation file name: ${file}`);
		}
		const jed = poToJed(
			fs.readFileSync(path.join(languagesDir, file), 'utf8'),
			locale
		);
		const output = path.join(languagesDir, `pandatask-${locale}.json`);
		fs.writeFileSync(output, `${JSON.stringify(jed, null, 4)}\n`);
		const count = Object.keys(jed.locale_data.messages).length - 1;
		console.log(
			`Wrote languages/pandatask-${locale}.json (${count} string(s)).`
		);
	}
	if (files.length === 0) {
		console.log('No languages/pandatask-<locale>.po files; nothing to build.');
	}
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	main();
}
