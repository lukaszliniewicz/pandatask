import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { findPrivateOnlySources } from '../scripts/i18n-pot.mjs';
import { poToJed } from '../scripts/i18n-json.mjs';
import { filterPotForPublicTree, matchesPattern, parsePatterns } from '../scripts/public-tree/export.mjs';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (relative) => fs.readFileSync(path.join(repoRoot, relative), 'utf8');

test('the committed POT catalogue matches the PHP and JavaScript sources', () => {
	const potPath = path.join(repoRoot, 'languages/pandatask.pot');
	assert.ok(fs.existsSync(potPath), 'languages/pandatask.pot must be committed');
	const result = spawnSync(process.execPath, ['scripts/i18n-pot.mjs', '--check'], {
		cwd: repoRoot,
		encoding: 'utf8',
	});
	assert.equal(result.status, 0, `${result.stdout}\n${result.stderr}`);
});

test('the committed POT filters to a public byte prefix without private-only references', () => {
	const excludes = parsePatterns(read('scripts/public-tree/exclude.txt'));
	const pot = read('languages/pandatask.pot');
	const prefix = filterPotForPublicTree(pot, excludes);
	assert.ok(pot.startsWith(prefix), 'the filtered POT must be a byte prefix of the committed POT');
	assert.ok(prefix.endsWith('\n'));
	for (const line of prefix.split('\n')) {
		if (!line.startsWith('#:')) continue;
		for (const reference of line.slice(2).trim().split(/\s+/).filter(Boolean)) {
			const file = reference.replace(/:\d+$/, '');
			assert.equal(
				excludes.some((pattern) => matchesPattern(pattern, file)),
				false,
				`public POT must not reference private-only path ${ file }`
			);
		}
	}
});

test('the POT covers .mjs and .ts sources WP-CLI does not scan directly', () => {
	const pot = read('languages/pandatask.pot');
	const privateOnlySourcesPresent = findPrivateOnlySources().length > 0;
	const required = [
		'Overview',
		'Task report',
		'Remove %s filter',
		'The request was cancelled.',
		'Tasks could not be loaded completely. Please refresh and try again.',
		'Appearance: %s',
		'For this visit. Browser storage unavailable.',
		...(privateOnlySourcesPresent ? [ 'For this visit. Allow UI preferences to remember.' ] : []),
	];
	for (const msgid of required) {
		assert.ok(
			pot.includes(`msgid "${ msgid }"`),
			`languages/pandatask.pot must include ${ msgid }`
		);
	}
	assert.match(pot, /#: src\/boardTabs\.mjs:7/);
	assert.match(pot, /#: src\/filterModel\.mjs:81/);
	assert.match(pot, /#: src\/api\/client\.ts:83/);
	assert.match(pot, /#: assets\/js\/floating-bug-reporter\.js:/);
});

test('the JavaScript catalogue combines every string of a locale into one Jed file', () => {
	const jed = poToJed(
		[
			'msgid ""',
			'msgstr ""',
			'"Language: de_DE\\n"',
			'"Plural-Forms: nplurals=2; plural=(n != 1);\\n"',
			'',
			'msgid "One item"',
			'msgid_plural "%d items"',
			'msgstr[0] "Ein Eintrag"',
			'msgstr[1] "%d Einträge"',
			'',
			'msgctxt "greeting"',
			'msgid "Hello %1$s"',
			'msgstr "Hallo %1$s!"',
			'',
			'msgid "Untranslated"',
			'msgstr ""',
			'',
		].join('\n'),
		'de_DE'
	);
	assert.deepEqual(jed.locale_data.messages[''], {
		domain: 'messages',
		lang: 'de_DE',
		'plural-forms': 'nplurals=2; plural=(n != 1);',
	});
	assert.deepEqual(jed.locale_data.messages['One item'], [
		'Ein Eintrag',
		'%d Einträge',
	]);
	assert.deepEqual(jed.locale_data.messages['greeting\u0004Hello %1$s'], [
		'Hallo %1$s!',
	]);
	assert.equal('Untranslated' in jed.locale_data.messages, false);
});

test('PHP text domain and combined script translation loading are wired', () => {
	const bootstrap = read('pandatask.php');
	assert.match(bootstrap, /Text Domain:\s+pandatask/);
	assert.match(bootstrap, /Domain Path:\s+\/languages/);

	const plugin = read('src/Plugin.php');
	assert.match(plugin, /add_action\(\s*'init',\s*array\(\s*\$this,\s*'load_textdomain'\s*\)\s*\)/);
	assert.match(plugin, /load_plugin_textdomain\(\s*'pandatask',\s*false,\s*dirname\(\s*plugin_basename\(\s*dirname\(\s*__DIR__\s*\)\s*\.\s*'\/pandatask\.php'\s*\)\s*\)\s*\.\s*'\/languages'/);

	const assets = read('src/Bootstrap/AssetRegistrar.php');
	assert.match(assets, /load_script_translation_file/);
	assert.match(assets, /wp_set_script_translations\(\s*\$handle,\s*'pandatask'/);
	assert.match(assets, /'\/languages\/pandatask-'\s*\.\s*\$locale\s*\.\s*'\.json'/);
	assert.match(assets, /register_script_translations\(\s*'pandat69-bundle'\s*\)/);
});

test('the public tree export keeps languages and the i18n tooling', () => {
	const excludes = parsePatterns(read('scripts/public-tree/exclude.txt'));
	for (const relative of [
		'languages/pandatask.pot',
		'scripts/i18n-pot.mjs',
		'scripts/i18n-json.mjs',
		'tests/i18n-catalogue.test.mjs',
	]) {
		assert.equal(
			excludes.some((pattern) => matchesPattern(pattern, relative)),
			false,
			`${relative} must stay in the public tree`
		);
	}
});
