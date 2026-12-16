import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import AdmZip from 'adm-zip';

// Development-only Composer packages (composer.json require-dev). The plugin
// package is built with composer install --no-dev, so none of these may
// appear under vendor/. SA-13 found a release archive that carried them.
const DEV_VENDOR_PACKAGES = [
  'dealerdirect/phpcodesniffer-composer-installer',
  'gin0115/buddypress-stubs',
  'php-stubs/wordpress-stubs',
  'php-stubs/generator',
  'phpcsstandards/phpcsextra',
  'phpcsstandards/phpcsutils',
  'phpstan/phpstan',
  'squizlabs/php_codesniffer',
  'wp-coding-standards/wpcs',
];

export function checkPluginEntries(entries) {
  if (!entries.length) throw new Error('Plugin package is empty.');
  for (const entry of entries) {
    const name = entry.entryName;
    if (!name.startsWith('pandatask/') || name.includes('\\') || name.split('/').includes('..')) {
      throw new Error('Plugin package contains an unexpected path.');
    }
    if (name.split('/').some((part) => ['desktop', 'browser-extension', 'node_modules', 'target'].includes(part))) {
      throw new Error(`Separate client/build tree in plugin package: ${name}`);
    }
    if (name.startsWith('pandatask/tests/')) {
      throw new Error(`Test tree in plugin package: ${name}`);
    }
    if (name.endsWith('.scss')) {
      throw new Error(`SCSS source in plugin package: ${name}`);
    }
    for (const devPackage of DEV_VENDOR_PACKAGES) {
      if (name.includes(`/vendor/${devPackage}/`)) {
        throw new Error(`Development Composer package in plugin package: ${devPackage} (${name})`);
      }
    }
  }
  if (!entries.some((entry) => entry.entryName === 'pandatask/pandatask.php')) {
    throw new Error('Plugin entry point is missing.');
  }
  if (!entries.some((entry) => entry.entryName === 'pandatask/uninstall.php')) {
    throw new Error('Plugin uninstall file is missing.');
  }
  if (!entries.some((entry) => entry.entryName === 'pandatask/LICENSE')) {
    throw new Error('Plugin licence file is missing.');
  }
  if (!entries.some((entry) => entry.entryName === 'pandatask/THIRD-PARTY-NOTICES.md')) {
    throw new Error('Plugin third-party notices file is missing.');
  }
  // Every bundled JS chunk must carry its licence pointer into the
  // package: an extracted *.LICENSE.txt beside it, or a banner in the
  // chunk itself naming THIRD-PARTY-NOTICES.md (Q-02, X02-07). When the
  // entry carries no readable data the check fails closed.
  const entryNames = new Set(entries.map((entry) => entry.entryName));
  for (const entry of entries) {
    if (!/^pandatask\/build\/[^/]+\.js$/.test(entry.entryName)) {
      continue;
    }
    if (entryNames.has(`${entry.entryName}.LICENSE.txt`)) {
      continue;
    }
    const data = typeof entry.getData === 'function' ? entry.getData() : null;
    const head = data ? data.subarray(0, 4096).toString('utf8') : '';
    if (!head.includes('THIRD-PARTY-NOTICES.md')) {
      throw new Error(`Plugin JS chunk has no licence file or notices banner: ${entry.entryName}`);
    }
  }
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const archive = new AdmZip(await readFile(process.argv[2] ?? 'pandatask.zip'));
  checkPluginEntries(archive.getEntries());
  console.log('Plugin package boundary passed.');
}
