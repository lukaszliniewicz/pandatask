import { createHash, randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { lstat, link, mkdir, open, readFile, rename, rm, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { isDeepStrictEqual } from 'node:util';
import AdmZip from 'adm-zip';

const identity = JSON.parse(readFileSync(new URL('../browser-extension/identity.json', import.meta.url), 'utf8'));
if (typeof identity?.id !== 'string' || typeof identity?.updateUrl !== 'string' || typeof identity?.xpiBaseUrl !== 'string') {
  throw new Error('browser-extension/identity.json must define id, updateUrl and xpiBaseUrl.');
}
const EXPECTED_ID = identity.id;
const UPDATE_URL = identity.updateUrl;
const XPI_BASE_URL = identity.xpiBaseUrl;
// The public tree carries a placeholder identity (see
// browser-extension/IDENTITY.md). Signed-release preparation refuses it;
// an unsigned local package with the placeholder still builds.
const PLACEHOLDER_IDENTITY = typeof EXPECTED_ID === 'string'
  && (EXPECTED_ID.endsWith('@example.invalid') || UPDATE_URL === '' || XPI_BASE_URL === '');
const MAX_ARCHIVE_BYTES = 20 * 1024 * 1024;
const MAX_EXPANDED_BYTES = 40 * 1024 * 1024;
const MAX_ENTRIES = 256;

const REQUIRED_ARGUMENTS = new Map([
  ['--xpi', 'xpiPath'],
  ['--unsigned', 'unsignedPath'],
  ['--output-dir', 'outputDir'],
]);

function fail(message) {
  throw new Error(message);
}

function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function validateEntryName(name) {
  if (typeof name !== 'string' || name.length === 0) fail('ZIP entry has an empty or invalid name.');
  if (name.includes('\0')) fail(`ZIP entry name contains a NUL byte: ${JSON.stringify(name)}.`);
  if (name.includes('\\')) fail(`ZIP entry name contains a backslash: ${JSON.stringify(name)}.`);
  if (name.startsWith('/') || /^[A-Za-z]:/.test(name)) {
    fail(`ZIP entry name is absolute: ${JSON.stringify(name)}.`);
  }

  const pathWithoutTrailingSlash = name.endsWith('/') ? name.slice(0, -1) : name;
  const segments = pathWithoutTrailingSlash.split('/');
  if (segments.some((segment) => segment === '' || segment === '.' || segment === '..')) {
    fail(`ZIP entry name contains an unsafe path segment: ${JSON.stringify(name)}.`);
  }

  return pathWithoutTrailingSlash.toLowerCase();
}

function decodeManifest(data, label) {
  let manifest;
  try {
    manifest = JSON.parse(data.toString('utf8'));
  } catch {
    fail(`${label} manifest.json is not valid JSON.`);
  }
  if (!isRecord(manifest)) fail(`${label} manifest.json must contain a JSON object.`);
  return manifest;
}

function parseVersion(version, label) {
  if (typeof version !== 'string' || !/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/.test(version)) {
    fail(`${label} manifest version must be a semantic three-component version.`);
  }
  return version;
}

async function readBoundedFile(filePath, label) {
  let file;
  try {
    file = await open(filePath, 'r');
  } catch (error) {
    throw new Error(`Could not read ${label} archive: ${error.message}`, { cause: error });
  }

  try {
    const metadata = await file.stat();
    if (!metadata.isFile()) fail(`${label} archive path must name a regular file.`);
    if (metadata.size > MAX_ARCHIVE_BYTES) {
      fail(`${label} archive exceeds the ${MAX_ARCHIVE_BYTES}-byte compressed size limit.`);
    }

    const chunks = [];
    const chunk = Buffer.alloc(64 * 1024);
    let totalBytes = 0;
    while (true) {
      const { bytesRead } = await file.read(chunk, 0, chunk.length, null);
      if (bytesRead === 0) break;
      totalBytes += bytesRead;
      if (totalBytes > MAX_ARCHIVE_BYTES) {
        fail(`${label} archive exceeds the ${MAX_ARCHIVE_BYTES}-byte compressed size limit.`);
      }
      chunks.push(Buffer.from(chunk.subarray(0, bytesRead)));
    }
    return Buffer.concat(chunks, totalBytes);
  } catch (error) {
    if (error.code) throw new Error(`Could not read ${label} archive: ${error.message}`, { cause: error });
    throw error;
  } finally {
    await file.close();
  }
}

function readArchive(data, label) {
  let zip;
  let zipEntries;
  try {
    zip = new AdmZip(data);
    zipEntries = zip.getEntries();
  } catch (error) {
    if (/duplicate entry name/i.test(error.message)) {
      throw new Error(`${label} archive contains a duplicate ZIP entry name.`, { cause: error });
    }
    throw new Error(`${label} input is not a readable ZIP archive.`, { cause: error });
  }

  if (zipEntries.length === 0) fail(`${label} archive is empty.`);
  if (zipEntries.length > MAX_ENTRIES) fail(`${label} archive exceeds the ${MAX_ENTRIES}-entry limit.`);

  const entries = new Map();
  const foldedNames = new Set();
  let expandedBytes = 0;

  for (const entry of zipEntries) {
    const name = entry.entryName;
    const foldedName = validateEntryName(name);
    if (foldedNames.has(foldedName)) fail(`${label} archive contains a duplicate ZIP entry name: ${JSON.stringify(name)}.`);
    foldedNames.add(foldedName);

    const headerSize = entry.header?.size;
    const compressedSize = entry.header?.compressedSize;
    if (!Number.isSafeInteger(headerSize) || headerSize < 0 || headerSize > MAX_EXPANDED_BYTES) {
      fail(`${label} archive has an invalid or oversized entry: ${JSON.stringify(name)}.`);
    }
    if (!Number.isSafeInteger(compressedSize) || compressedSize < 0 || compressedSize > MAX_ARCHIVE_BYTES) {
      fail(`${label} archive has an invalid compressed entry: ${JSON.stringify(name)}.`);
    }
    expandedBytes += headerSize;
    if (expandedBytes > MAX_EXPANDED_BYTES) {
      fail(`${label} archive exceeds the ${MAX_EXPANDED_BYTES}-byte expanded size limit.`);
    }
    if (entry.isDirectory && (headerSize !== 0 || compressedSize !== 0)) {
      fail(`${label} archive contains a directory entry with content: ${JSON.stringify(name)}.`);
    }

    let contents;
    try {
      contents = entry.getData();
    } catch (error) {
      throw new Error(`${label} archive contains an invalid or unsupported entry: ${JSON.stringify(name)}.`, { cause: error });
    }
    if (!Buffer.isBuffer(contents) || contents.length !== headerSize) {
      fail(`${label} archive entry size does not match its contents: ${JSON.stringify(name)}.`);
    }
    entries.set(name, contents);
  }

  const manifests = zipEntries.filter((entry) => entry.entryName === 'manifest.json' && !entry.isDirectory);
  if (manifests.length !== 1) fail(`${label} archive must contain exactly one root manifest.json.`);
  const manifest = decodeManifest(entries.get('manifest.json'), label);

  return { entries, manifest };
}

function hasMozillaSignatureMetadata(entries) {
  // These markers establish structure only; this tool does not cryptographically verify Mozilla's signature.
  const names = new Set([...entries.keys()].map((name) => name.toLowerCase()));
  const hasClassicSignature = [
    'meta-inf/mozilla.rsa',
    'meta-inf/mozilla.sf',
    'meta-inf/manifest.mf',
  ].every((name) => names.has(name));
  const hasCoseSignature = ['meta-inf/cose.sig', 'meta-inf/cose.manifest']
    .every((name) => names.has(name));
  return hasClassicSignature || hasCoseSignature;
}

function validateManifestPair(signed, unsigned) {
  const signedVersion = parseVersion(signed.version, 'Signed');
  const unsignedVersion = parseVersion(unsigned.version, 'Unsigned');
  if (signedVersion !== unsignedVersion) fail('Signed and unsigned manifest versions do not match.');

  if (!isDeepStrictEqual(signed.browser_specific_settings, unsigned.browser_specific_settings)) {
    fail('Signed and unsigned browser_specific_settings do not match.');
  }

  const gecko = signed.browser_specific_settings?.gecko;
  if (!isRecord(gecko)) fail('Signed manifest is missing browser_specific_settings.gecko.');
  if (gecko.id !== EXPECTED_ID) fail(`Signed manifest ID must be ${EXPECTED_ID}.`);
  if (gecko.update_url !== UPDATE_URL) fail(`Signed manifest update_url must be ${UPDATE_URL}.`);
  if (typeof gecko.strict_min_version !== 'string' || gecko.strict_min_version.trim() === '') {
    fail('Signed manifest is missing browser_specific_settings.gecko.strict_min_version.');
  }

  return { version: signedVersion, minimumFirefoxVersion: gecko.strict_min_version };
}

function validateManifestSemanticParity(signed, unsigned) {
  if (!isDeepStrictEqual(signed, unsigned)) {
    fail('Signed and unsigned manifest.json contents do not match semantically.');
  }
}

function validateRuntimeParity(signedEntries, unsignedEntries) {
  const isMetaInf = (name) => name.toLowerCase().startsWith('meta-inf/');
  const isByteComparedRuntime = (name) => name !== 'manifest.json' && !isMetaInf(name);
  const signedRuntime = new Map([...signedEntries].filter(([name]) => isByteComparedRuntime(name)));
  const unsignedRuntime = new Map([...unsignedEntries].filter(([name]) => isByteComparedRuntime(name)));

  if (signedRuntime.size !== unsignedRuntime.size) {
    fail('Signed and unsigned archives do not contain the same runtime files.');
  }
  for (const [name, signedBytes] of signedRuntime) {
    const unsignedBytes = unsignedRuntime.get(name);
    if (!unsignedBytes || !signedBytes.equals(unsignedBytes)) {
      fail(`Signed and unsigned runtime entry differs or is missing: ${JSON.stringify(name)}.`);
    }
  }
}

async function ensureImmutableXpi(destination, bytes) {
  try {
    const metadata = await lstat(destination);
    if (!metadata.isFile()) fail(`Versioned XPI path already exists and is not a regular file: ${destination}.`);
    if (metadata.size !== bytes.length) fail(`Versioned XPI already exists with different bytes: ${destination}.`);
    const existingBytes = await readFile(destination);
    if (!existingBytes.equals(bytes)) {
      fail(`Versioned XPI already exists with different bytes: ${destination}.`);
    }
    return;
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
  }

  const temporaryPath = `${destination}.${randomUUID()}.tmp`;
  try {
    await writeFile(temporaryPath, bytes, { flag: 'wx', mode: 0o644 });
    try {
      await link(temporaryPath, destination);
    } catch (error) {
      if (error.code !== 'EEXIST') throw error;
      const metadata = await lstat(destination);
      if (!metadata.isFile() || metadata.size !== bytes.length || !(await readFile(destination)).equals(bytes)) {
        fail(`Versioned XPI already exists with different bytes: ${destination}.`);
      }
    }
  } finally {
    await rm(temporaryPath, { force: true });
  }
}

async function replaceFeedAtomically(feedPath, bytes) {
  const temporaryPath = path.join(path.dirname(feedPath), `.updates-${randomUUID()}.tmp`);
  try {
    await writeFile(temporaryPath, bytes, { flag: 'wx', mode: 0o644 });
    await rename(temporaryPath, feedPath);
  } finally {
    await rm(temporaryPath, { force: true });
  }
}

export async function prepareFirefoxRelease({ xpiPath, unsignedPath, outputDir } = {}) {
  if (PLACEHOLDER_IDENTITY) {
    fail('Refusing to prepare a signed Firefox release with the placeholder identity in browser-extension/identity.json. Set the add-on ID, updateUrl and xpiBaseUrl there (and in manifest.json) before packaging a signed release; see browser-extension/IDENTITY.md.');
  }
  for (const [field, value] of Object.entries({ xpiPath, unsignedPath, outputDir })) {
    if (typeof value !== 'string' || value.trim() === '') fail(`${field} must be a non-empty path.`);
  }

  const [xpiBytes, unsignedBytes] = await Promise.all([
    readBoundedFile(xpiPath, 'signed XPI'),
    readBoundedFile(unsignedPath, 'unsigned package'),
  ]);
  const signedArchive = readArchive(xpiBytes, 'Signed XPI');
  const unsignedArchive = readArchive(unsignedBytes, 'Unsigned package');

  if (!hasMozillaSignatureMetadata(signedArchive.entries)) {
    fail('Signed XPI is missing recognized Mozilla signature metadata.');
  }
  const { version, minimumFirefoxVersion } = validateManifestPair(
    signedArchive.manifest,
    unsignedArchive.manifest,
  );
  validateManifestSemanticParity(signedArchive.manifest, unsignedArchive.manifest);
  validateRuntimeParity(signedArchive.entries, unsignedArchive.entries);

  const xpiName = `pandatask-quick-capture-${version}.xpi`;
  const updateLink = `${XPI_BASE_URL}/${xpiName}`;
  const updateHash = `sha256:${createHash('sha256').update(xpiBytes).digest('hex')}`;
  const feed = {
    addons: {
      [EXPECTED_ID]: {
        updates: [{
          version,
          update_link: updateLink,
          update_hash: updateHash,
          applications: { gecko: { strict_min_version: minimumFirefoxVersion } },
        }],
      },
    },
  };
  const feedBytes = Buffer.from(`${JSON.stringify(feed, null, 2)}\n`, 'utf8');

  const resolvedOutputDir = path.resolve(outputDir);
  const xpiDestination = path.join(resolvedOutputDir, xpiName);
  const feedDestination = path.join(resolvedOutputDir, 'updates.json');
  await mkdir(resolvedOutputDir, { recursive: true });
  await ensureImmutableXpi(xpiDestination, xpiBytes);
  await replaceFeedAtomically(feedDestination, feedBytes);

  return {
    version,
    xpiPath: xpiDestination,
    feedPath: feedDestination,
    updateHash,
  };
}

function parseArguments(argv) {
  const values = {};
  for (let index = 0; index < argv.length; index += 1) {
    const flag = argv[index];
    const field = REQUIRED_ARGUMENTS.get(flag);
    if (!field) fail(`Unknown argument: ${flag}.`);
    if (Object.hasOwn(values, field)) fail(`Duplicate argument: ${flag}.`);

    const value = argv[index + 1];
    if (value === undefined || value.startsWith('--') || value.trim() === '') {
      fail(`Missing value for ${flag}.`);
    }
    values[field] = value;
    index += 1;
  }

  for (const [flag, field] of REQUIRED_ARGUMENTS) {
    if (!Object.hasOwn(values, field)) fail(`Missing required argument: ${flag}.`);
  }
  return values;
}

async function main() {
  const args = parseArguments(process.argv.slice(2));
  const result = await prepareFirefoxRelease(args);
  process.stdout.write(`${result.xpiPath}\n${result.feedPath}\n`);
}

const invokedPath = process.argv[1] ? path.resolve(process.argv[1]) : '';
if (invokedPath === fileURLToPath(import.meta.url)) {
  main().catch((error) => {
    process.stderr.write(`Firefox release preparation failed: ${error.message}\n`);
    process.exitCode = 1;
  });
}
