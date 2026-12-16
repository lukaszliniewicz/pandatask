import assert from 'node:assert/strict';
import { test } from 'node:test';
import { checkPluginEntries } from '../scripts/check-plugin-package.mjs';

const entries = (...names) => names.map((entryName) => ({ entryName }));
const required = ['pandatask/pandatask.php', 'pandatask/uninstall.php', 'pandatask/LICENSE', 'pandatask/THIRD-PARTY-NOTICES.md'];
const entriesWithData = (...items) => items.map((item) => typeof item === 'string'
  ? { entryName: item }
  : { entryName: item.name, getData: () => Buffer.from(item.data) });

test('plugin package permits runtime PHP, shared modules and vendor', () => {
  checkPluginEntries(entries(...required, 'pandatask/shared/notes/note-capture.js', 'pandatask/vendor/autoload.php', 'pandatask/vendor/mcp/sdk/composer.json', 'pandatask/build/main.js.LICENSE.txt'));
});
test('plugin package requires a licence file or notices banner on every JS chunk (Q-02)', () => {
  // Extracted licence file beside the chunk.
  checkPluginEntries(entries(...required, 'pandatask/build/9418.js', 'pandatask/build/9418.js.LICENSE.txt'));
  // Banner inside the chunk pointing at the notices.
  checkPluginEntries(entriesWithData(...required, { name: 'pandatask/build/7224.js', data: '/*! see THIRD-PARTY-NOTICES.md */ code();' }));
  // Neither: the chunk ships third-party code with no licence pointer.
  assert.throws(
    () => checkPluginEntries(entriesWithData(...required, { name: 'pandatask/build/7224.js', data: 'code();' })),
    /no licence file or notices banner/
  );
  // No readable data to prove a banner: fail closed.
  assert.throws(
    () => checkPluginEntries(entries(...required, 'pandatask/build/7224.js')),
    /no licence file or notices banner/
  );
});
test('plugin package rejects the entire desktop tree and separate client outputs', () => {
  for (const file of ['desktop/README.md', 'desktop/src-tauri/src/lib.rs', 'browser-extension/manifest.json', 'node_modules/a.js', 'target/app']) {
    assert.throws(() => checkPluginEntries(entries('pandatask/pandatask.php', 'pandatask/uninstall.php', `pandatask/${file}`)), /Separate client/);
  }
  assert.throws(() => checkPluginEntries(entries('pandatask/../desktop/a')), /unexpected path/);
  assert.throws(() => checkPluginEntries(entries('other/pandatask.php')), /unexpected path/);
  assert.throws(() => checkPluginEntries(entries('pandatask/README.txt')), /entry point/);
  assert.throws(() => checkPluginEntries(entries('pandatask/pandatask.php')), /uninstall file/);
});
test('plugin package requires the licence and third-party notices (SA-13)', () => {
  assert.throws(() => checkPluginEntries(entries('pandatask/pandatask.php', 'pandatask/uninstall.php', 'pandatask/THIRD-PARTY-NOTICES.md')), /licence file is missing/);
  assert.throws(() => checkPluginEntries(entries('pandatask/pandatask.php', 'pandatask/uninstall.php', 'pandatask/LICENSE')), /third-party notices file is missing/);
});
test('plugin package rejects tests, SCSS sources and development Composer packages (SA-13)', () => {
  assert.throws(() => checkPluginEntries(entries(...required, 'pandatask/tests/security-policy.php')), /Test tree/);
  assert.throws(() => checkPluginEntries(entries(...required, 'pandatask/assets/scss/main.scss')), /SCSS source/);
  for (const devPackage of ['phpstan/phpstan', 'squizlabs/php_codesniffer', 'wp-coding-standards/wpcs', 'php-stubs/wordpress-stubs']) {
    assert.throws(() => checkPluginEntries(entries(...required, `pandatask/vendor/${devPackage}/composer.json`)), /Development Composer package/, devPackage);
  }
  // Production phpstan/phpdoc-parser (a dependency of mcp/sdk) is not a
  // development package and stays allowed.
  checkPluginEntries(entries(...required, 'pandatask/vendor/phpstan/phpdoc-parser/composer.json'));
});

test('plugin package layout check is meaningful with or without the private includes tree', () => {
  // The private build ships includes/; the public export has no includes/
  // directory. Both packages pass the same boundary checks and still reject
  // tests, SCSS and development packages.
  checkPluginEntries(entries(...required, 'pandatask/includes/private-module.php', 'pandatask/build/main.js.LICENSE.txt'));
  checkPluginEntries(entries(...required, 'pandatask/templates/shortcode.php', 'pandatask/build/main.js.LICENSE.txt'));
  assert.throws(
    () => checkPluginEntries(entries(...required, 'pandatask/includes/debug.php', 'pandatask/vendor/phpstan/phpstan/phpstan')),
    /Development Composer package/
  );
});
