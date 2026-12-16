#!/usr/bin/env node
// Regenerates languages/pandatask.pot from PHP and JavaScript sources
// (L-05). WP-CLI 2.12.0 is located through --wp-cli, PANDATASK_WP_CLI or
// the workstation pin under $XDG_DATA_HOME/iarf-tools. The
// POT-Creation-Date header is left empty so the committed catalogue is
// byte-for-byte reproducible and `--check` can compare it directly.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { parsePo } from './i18n-json.mjs';
import { matchesPattern, parsePatterns } from './public-tree/export.mjs';

const require = createRequire(import.meta.url);

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const destination = path.join(root, 'languages', 'pandatask.pot');
const WP_CLI_VERSION = '2.12.0';

const EXCLUDED_ENTRIES = [
	'node_modules',
	'vendor',
	'build',
	'release',
	'tests',
	'docs',
	'desktop',
	'browser-extension',
	'ops',
	'shared',
	'stubs',
	'quality-baselines',
	'.git',
	'languages',
	'scripts',
];
const EXCLUDED = EXCLUDED_ENTRIES.join(',');
const SOURCE_EXTENSIONS = new Set(['.php', '.js', '.jsx', '.mjs', '.ts', '.tsx']);
const EXTRA_EXTENSIONS = new Set(['.mjs', '.ts', '.tsx']);

function parseOptions(argv) {
	const options = { check: false, wpCli: null };
	for (let index = 0; index < argv.length; index++) {
		const arg = argv[index];
		if (arg === '--check') {
			options.check = true;
		} else if (arg === '--wp-cli' || arg.startsWith('--wp-cli=')) {
			const value = arg === '--wp-cli' ? argv[++index] : arg.slice('--wp-cli='.length);
			if (!value) {
				throw new Error('--wp-cli requires a path.');
			}
			options.wpCli = value;
		}
	}
	return options;
}

function pinnedWpCli() {
	const dataHome = process.env.XDG_DATA_HOME || path.join(os.homedir(), '.local', 'share');
	return path.join(dataHome, 'iarf-tools', `wp-cli-${WP_CLI_VERSION}.phar`);
}

function requireWpCliFile(candidate, source, pin) {
	if (!fs.existsSync(candidate) || !fs.statSync(candidate).isFile()) {
		throw new Error(
			`WP-CLI ${WP_CLI_VERSION} not found at ${source} path ${candidate}. ` +
				`Expected --wp-cli <path>, PANDATASK_WP_CLI, or the workstation pin ${pin}.`
		);
	}
	return path.resolve(candidate);
}

function resolveWpCli(explicitPath) {
	const pin = pinnedWpCli();
	if (explicitPath) {
		return requireWpCliFile(explicitPath, '--wp-cli', pin);
	}
	if (process.env.PANDATASK_WP_CLI) {
		return requireWpCliFile(process.env.PANDATASK_WP_CLI, 'PANDATASK_WP_CLI', pin);
	}
	if (fs.existsSync(pin) && fs.statSync(pin).isFile()) {
		return path.resolve(pin);
	}
	throw new Error(
		`WP-CLI ${WP_CLI_VERSION} not found. ` +
			`Expected --wp-cli <path>, PANDATASK_WP_CLI, or the workstation pin ${pin}.`
	);
}

function checkWpCliVersion(wpCliPath) {
	const result = spawnSync('php', [wpCliPath, '--version'], { encoding: 'utf8' });
	if (result.error) {
		throw result.error;
	}
	const version = `${result.stdout ?? ''}${result.stderr ?? ''}`.trim();
	const expected = new RegExp(`^WP-CLI ${WP_CLI_VERSION.replace(/\./g, '\\.')}$`, 'm');
	if (result.status !== 0 || !expected.test(version)) {
		throw new Error(
			`WP-CLI ${WP_CLI_VERSION} is required; ${wpCliPath} reported ${version || `exit ${result.status}`}.`
		);
	}
}

export function findPrivateOnlySources() {
	const patterns = parsePatterns(
		fs.readFileSync(path.join(root, 'scripts', 'public-tree', 'exclude.txt'), 'utf8')
	);
	const skip = new Set(EXCLUDED_ENTRIES);
	const found = [];
	const walk = (directory) => {
		for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
			const absolute = path.join(directory, entry.name);
			const relative = path.relative(root, absolute).split(path.sep).join('/');
			if (entry.isDirectory()) {
				if (skip.has(entry.name) || skip.has(relative)) {
					continue;
				}
				walk(absolute);
				continue;
			}
			if (!SOURCE_EXTENSIONS.has(path.extname(entry.name))) {
				continue;
			}
			if (patterns.some((pattern) => matchesPattern(pattern, relative))) {
				found.push(relative);
			}
		}
	};
	walk(root);
	return found.sort();
}

function stagedExtension(extension) {
	return extension === 'tsx' ? 'jsx' : 'js';
}

function stageExtraSource(absolute, relative, staging, requireBabel, presetTypescript) {
	const extension = path.extname(relative).slice(1);
	const stagedPath = path.join(staging, `${relative}.${stagedExtension(extension)}`);
	fs.mkdirSync(path.dirname(stagedPath), { recursive: true });
	const source = fs.readFileSync(absolute, 'utf8');
	if (extension === 'mjs') {
		fs.writeFileSync(stagedPath, source);
		return;
	}
	const result = requireBabel.transformSync(source, {
		filename: absolute,
		configFile: false,
		babelrc: false,
		retainLines: true,
		presets: [
			[
				presetTypescript,
				{ isTSX: extension === 'tsx', allExtensions: true },
			],
		],
	});
	if (!result || !result.code) {
		throw new Error(`Could not transform ${relative} for POT extraction.`);
	}
	fs.writeFileSync(stagedPath, result.code);
}

// WP-CLI's JavaScript extractor only scans .js and .jsx files. Copy
// .mjs/.ts/.tsx sources with a scanned extension, then merge the partial
// catalogue so their strings and source references stay in the POT.
function stageExtraSources(staging, privateOnly) {
	const requireBabel = require('@babel/core');
	const presetTypescript = require.resolve('@babel/preset-typescript');
	const skip = new Set(EXCLUDED_ENTRIES);
	let staged = 0;
	const walk = (directory) => {
		for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
			const absolute = path.join(directory, entry.name);
			const relative = path.relative(root, absolute).split(path.sep).join('/');
			if (entry.isDirectory()) {
				if (skip.has(entry.name) || skip.has(relative)) {
					continue;
				}
				walk(absolute);
				continue;
			}
			if (!EXTRA_EXTENSIONS.has(path.extname(entry.name)) || privateOnly.has(relative)) {
				continue;
			}
			stageExtraSource(absolute, relative, staging, requireBabel, presetTypescript);
			staged += 1;
		}
	};
	walk(root);
	return staged;
}

function stagePrivateSources(privateSources, staging) {
	const requireBabel = require('@babel/core');
	const presetTypescript = require.resolve('@babel/preset-typescript');
	for (const relative of privateSources) {
		const absolute = path.join(root, relative);
		const extension = path.extname(relative);
		if (EXTRA_EXTENSIONS.has(extension)) {
			stageExtraSource(absolute, relative, staging, requireBabel, presetTypescript);
		} else {
			const target = path.join(staging, relative);
			fs.mkdirSync(path.dirname(target), { recursive: true });
			fs.copyFileSync(absolute, target);
		}
	}
}

function rewriteStagedReferences(text) {
	return text.replace(/\.(mjs|ts|tsx)\.(?:js|jsx)/g, '.$1');
}

function runMakePot(args, cwd, wpCliPath) {
	const result = spawnSync(
		'php',
		[
			wpCliPath,
			'i18n',
			'make-pot',
			...args,
			'--slug=pandatask',
			'--domain=pandatask',
			'--package-name=Pandatask',
			'--skip-audit',
			'--headers={"POT-Creation-Date":"","Report-Msgid-Bugs-To":"https://github.com/lukaszliniewicz/Pandatask/issues"}',
		],
		{ cwd, encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }
	);
	if (result.error) throw result.error;
	if (result.status !== 0) {
		throw new Error(
			`wp i18n make-pot failed (exit ${result.status}): ${result.stderr || result.stdout}`
		);
	}
}

function splitPotEntries(text) {
	const entries = [];
	let lines = [];
	const flush = () => {
		if (lines.length) entries.push(lines.join('\n'));
		lines = [];
	};
	for (const line of text.split('\n')) {
		if (line === '') flush();
		else lines.push(line);
	}
	flush();
	return entries;
}

function potEntryKey(entry) {
	const [parsed] = parsePo(entry);
	if (!parsed) {
		throw new Error('Could not parse a POT entry.');
	}
	return JSON.stringify([parsed.msgctxt, parsed.msgid, parsed.msgid_plural]);
}

export function appendPrivateCatalogue(publicText, privateText) {
	const publicKeys = new Set(splitPotEntries(publicText).map(potEntryKey));
	const appended = splitPotEntries(privateText).filter(
		(entry) => !publicKeys.has(potEntryKey(entry))
	);
	if (appended.length === 0) {
		return publicText;
	}
	const separator = publicText.endsWith('\n') ? '\n' : '\n\n';
	return `${publicText}${separator}${appended.join('\n\n')}\n`;
}

export function generatePot(target, { wpCli = null } = {}) {
	const wpCliPath = resolveWpCli(wpCli);
	checkWpCliVersion(wpCliPath);
	const privateOnly = findPrivateOnlySources();
	const excluded = [...EXCLUDED_ENTRIES, ...privateOnly].join(',');
	const staging = fs.mkdtempSync(path.join(os.tmpdir(), 'pandatask-pot-sources-'));
	try {
		const partial = path.join(staging, 'extra.pot');
		const staged = stageExtraSources(path.join(staging, 'tree'), new Set(privateOnly));
		const args = [
			'.',
			target,
			`--exclude=${excluded}`,
		];
		if (staged > 0) {
			runMakePot(
				[
					path.join(staging, 'tree'),
					partial,
					`--exclude=${excluded}`,
				],
				root,
				wpCliPath
			);
			const partialText = rewriteStagedReferences(
				fs.readFileSync(partial, 'utf8')
			);
			fs.writeFileSync(partial, partialText);
			args.push(`--merge=${partial}`);
		}
		runMakePot(args, root, wpCliPath);
		let generated = fs.readFileSync(target, 'utf8');
		if (privateOnly.length > 0) {
			const privateStaging = path.join(staging, 'private-tree');
			fs.mkdirSync(privateStaging, { recursive: true });
			stagePrivateSources(privateOnly, privateStaging);
			const privateCatalogue = path.join(staging, 'private.pot');
			runMakePot(['.', privateCatalogue], privateStaging, wpCliPath);
			const privateText = rewriteStagedReferences(
				fs.readFileSync(privateCatalogue, 'utf8')
			);
			generated = appendPrivateCatalogue(generated, privateText);
			fs.writeFileSync(target, generated);
		}
		return generated;
	} finally {
		fs.rmSync(staging, { recursive: true, force: true });
	}
}

function main() {
	const options = parseOptions(process.argv.slice(2));
	const check = options.check;
	if (!check) {
		fs.mkdirSync(path.dirname(destination), { recursive: true });
		const generated = generatePot(destination, { wpCli: options.wpCli });
		const count = (generated.match(/^msgid ".*"$/gm) || []).length;
		console.log(
			`Wrote languages/pandatask.pot (${count} msgid lines).`
		);
		return;
	}
	if (!fs.existsSync(destination)) {
		console.error(
			'languages/pandatask.pot is missing; run `npm run i18n:pot` and commit the result.'
		);
		process.exitCode = 1;
		return;
	}
	const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'pandatask-pot-'));
	try {
		const generated = generatePot(path.join(temporary, 'pandatask.pot'), {
			wpCli: options.wpCli,
		});
		const committed = fs.readFileSync(destination, 'utf8');
		if (generated !== committed) {
			const generatedLines = generated.split('\n');
			const committedLines = committed.split('\n');
			let line = 0;
			while (
				line < generatedLines.length &&
				line < committedLines.length &&
				generatedLines[line] === committedLines[line]
			) {
				line++;
			}
			console.error(
				'languages/pandatask.pot is out of date with the sources ' +
					`(first difference at line ${line + 1}); run \`npm run i18n:pot\` and commit the result.`
			);
			process.exitCode = 1;
			return;
		}
		console.log('languages/pandatask.pot matches the sources.');
	} finally {
		fs.rmSync(temporary, { recursive: true, force: true });
	}
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
	try {
		main();
	} catch (error) {
		console.error(error.message);
		process.exitCode = 1;
	}
}
