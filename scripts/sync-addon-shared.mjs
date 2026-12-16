import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const mappings = [
  {
    source: resolve(root, 'shared/notes/note-capture.js'),
    target: resolve(root, 'browser-extension/note-capture.js'),
  },
  {
    source: resolve(root, 'shared/notes/pending-captures.js'),
    target: resolve(root, 'browser-extension/pending-captures.js'),
  },
];

const args = process.argv.slice(2);
if (args.length > 1 || (args.length === 1 && args[0] !== '--check')) {
  process.stderr.write('Usage: node scripts/sync-addon-shared.mjs [--check]\n');
  process.exitCode = 2;
} else {
  const checkOnly = args[0] === '--check';
  let differs = false;
  for (const { source, target } of mappings) {
    const canonical = await readFile(source);
    let mirror;
    try {
      mirror = await readFile(target);
    } catch (error) {
      if (error.code !== 'ENOENT' || checkOnly) {
        if (checkOnly && error.code === 'ENOENT') {
          process.stderr.write(`Missing generated addon copy: ${target}\n`);
          differs = true;
          continue;
        }
        throw error;
      }
    }
    if (mirror && canonical.equals(mirror)) {
      continue;
    }
    differs = true;
    if (!checkOnly) {
      await writeFile(target, canonical);
      process.stdout.write(`Generated ${target}\n`);
    } else {
      process.stderr.write(`Generated addon copy differs: ${target}\n`);
    }
  }
  const identity = JSON.parse(await readFile(resolve(root, 'browser-extension/identity.json'), 'utf8'));
  const manifest = JSON.parse(await readFile(resolve(root, 'browser-extension/manifest.json'), 'utf8'));
  const gecko = manifest.browser_specific_settings?.gecko;
  // The public tree carries the placeholder identity (see
  // browser-extension/IDENTITY.md): an @example.invalid ID with empty
  // updateUrl and xpiBaseUrl, and no update_url in the manifest at all.
  // A real identity must keep updateUrl under xpiBaseUrl.
  const placeholderShape = identity.updateUrl === '' && identity.xpiBaseUrl === '';
  const identityMismatch = !gecko
    || gecko.id !== identity.id
    || (placeholderShape
      ? gecko.update_url !== undefined
      : gecko.update_url !== identity.updateUrl || identity.updateUrl !== `${identity.xpiBaseUrl}/updates.json`);
  if (identityMismatch) {
    process.stderr.write('Extension identity does not match browser-extension/manifest.json. Keep identity.json and the manifest together.\n');
    process.exitCode = 1;
  } else if (checkOnly && !differs) {
    process.stdout.write('Shared Notes addon copies match byte-for-byte.\n');
  } else if (checkOnly) {
    process.exitCode = 1;
  }
}
