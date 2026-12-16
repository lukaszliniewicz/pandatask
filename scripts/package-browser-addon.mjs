import { mkdir, readFile, rename, rm } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import bestzip from 'bestzip';
const source = new URL('../browser-extension/', import.meta.url);
const manifest = JSON.parse(await readFile(new URL('manifest.json', source), 'utf8'));
if (!/^\d+\.\d+\.\d+$/.test(manifest.version)) throw new Error('Invalid add-on version.');
const identity = JSON.parse(await readFile(new URL('identity.json', source), 'utf8'));
const gecko = manifest.browser_specific_settings?.gecko;
// An unsigned package may carry the public-tree placeholder identity
// (empty updateUrl and no manifest update_url); only signed-release
// packaging refuses it (scripts/firefox-addon-release.mjs).
const placeholderShape = identity.updateUrl === '' && identity.xpiBaseUrl === '';
const identityMismatch = !gecko || gecko.id !== identity.id
  || (placeholderShape ? gecko.update_url !== undefined : gecko.update_url !== identity.updateUrl);
if (identityMismatch) {
  throw new Error('manifest.json identity does not match browser-extension/identity.json. Update identity.json and manifest.json together.');
}
const directory = new URL('../dist/browser-extension/', import.meta.url);
await mkdir(directory, { recursive: true });
const destination = path.resolve(fileURLToPath(directory), `pandatask-quick-capture-${manifest.version}.zip`);
// Explicit runtime allowlist: no fixtures, credentials, lint config or test code.
const temporary = `${destination}.${crypto.randomUUID()}.zip`;
try {
  await bestzip({ cwd: fileURLToPath(source), destination: temporary, source: [
    'manifest.json', 'popup.html', 'popup.js', 'options.html', 'options.js', 'common.js',
    'capture-model.js', 'note-capture.js', 'note-composer.js', 'pending-captures.js', 'context-capture.js', 'destination-picker.js', 'quick-commands.js', 'background.js', 'style.css', 'README.md', 'PRIVACY.md', 'LICENSE', ...Object.values(manifest.icons),
  ] });
  await rename(temporary, destination);
} finally { await rm(temporary, { force: true }); }
console.log(destination);
