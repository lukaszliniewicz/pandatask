import assert from "node:assert/strict";
import { readFile, readdir } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  checkDesktopIdentity,
  isPlaceholderDesktopIdentity,
  PLACEHOLDER_DESKTOP_IDENTITY,
  readDesktopIdentity,
} from "./sync-identity.mjs";

const desktopRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");

async function read(relativePath) {
  return readFile(path.join(desktopRoot, relativePath), "utf8");
}

async function sourcePaths(directory, prefix = "") {
  const entries = await readdir(path.join(desktopRoot, directory, prefix), {
    withFileTypes: true,
  });
  const paths = [];

  for (const entry of entries) {
    const relativePath = path.join(prefix, entry.name);
    if (entry.isDirectory()) {
      paths.push(...(await sourcePaths(directory, relativePath)));
    } else {
      paths.push(relativePath);
    }
  }

  return paths;
}

const packageJson = JSON.parse(await read("package.json"));
const packageLock = JSON.parse(await read("package-lock.json"));
const cargoToml = await read("src-tauri/Cargo.toml");
const cargoLock = await read("src-tauri/Cargo.lock");
const tauriConfig = JSON.parse(await read("src-tauri/tauri.conf.json"));
const pathSource = await read("src-tauri/src/path.rs");
const keyStoreSource = await read("src-tauri/src/key_store.rs");
const librarySource = await read("src-tauri/src/lib.rs");
const commandSource = await read("src-tauri/src/commands.rs");
const releaseSource = await read("src-tauri/src/release.rs");

// identity.json is the canonical identity (see IDENTITY.md). In the IARF
// build it must keep the IARF values byte for byte: the app ID is also the
// data and config directory, the keyring services, the .desktop and KWin
// rule names, and changing any of it would strand existing installs away
// from their stored passwords. The public tree carries the placeholder
// identity instead, which must match PLACEHOLDER_DESKTOP_IDENTITY exactly.
const desktopIdentity = await readDesktopIdentity(desktopRoot);
if (isPlaceholderDesktopIdentity(desktopIdentity)) {
  assert.deepEqual(
    desktopIdentity,
    PLACEHOLDER_DESKTOP_IDENTITY,
    "the public-tree placeholder identity in identity.json must not be partially edited",
  );
}
const identityMismatches = await checkDesktopIdentity(desktopRoot, desktopIdentity);
assert.deepEqual(
  identityMismatches,
  [],
  `derived identity copies must agree with identity.json; run node scripts/sync-identity.mjs\n${identityMismatches.join("\n")}`,
);

assert.equal(packageJson.name, desktopIdentity.npmPackageName);
assert.equal(packageJson.license, "GPL-3.0-or-later");
assert.equal(typeof packageJson.version, "string");
assert.equal(packageJson.packageManager, "npm@11.17.0");
assert.equal(packageJson.engines.node, "24.19.0");
assert.equal(packageLock.name, packageJson.name);
assert.equal(packageLock.version, packageJson.version);
assert.equal(packageLock.packages[""].name, packageJson.name);
assert.equal(packageLock.packages[""].version, packageJson.version);
assert.equal(packageLock.packages[""].license, packageJson.license);
assert.deepEqual(packageLock.packages[""].dependencies, packageJson.dependencies);
assert.deepEqual(packageLock.packages[""].devDependencies, packageJson.devDependencies);
assert.deepEqual(packageLock.packages[""].engines, packageJson.engines);

assert.equal(
  cargoToml.match(/^\[package\]\nname = "pandatask-capture"\nversion = "([^"]+)"$/m)?.[1],
  packageJson.version,
  "Cargo.toml must use the desktop package version",
);
assert.match(cargoToml, /^license = "GPL-3\.0-or-later"$/m);
assert.match(cargoToml, /^default-run = "pandatask-capture"$/m);
assert.match(cargoToml, /^autobins = false$/m);
assert.match(cargoToml, /^name = "pandatask_capture"$/m);
assert.equal((cargoToml.match(/^\[\[bin\]\]$/gm) ?? []).length, 1);
assert.match(cargoToml, /^\[\[bin\]\]\nname = "pandatask-capture"\npath = "src\/main\.rs"$/m);
assert.doesNotMatch(cargoToml, /compass-native-host|browser-smoke/i);

assert.equal(
  cargoLock.match(/^\[\[package\]\]\nname = "pandatask-capture"\nversion = "([^"]+)"$/m)?.[1],
  packageJson.version,
  "Cargo.lock must use the desktop package version",
);
assert.equal(tauriConfig.productName, desktopIdentity.productName);
assert.equal(tauriConfig.version, packageJson.version);
assert.equal(tauriConfig.identifier, desktopIdentity.appId);

assert.match(pathSource, /CAPTURE_APP_IDENTIFIER\s*:\s*&str\s*=\s*crate::identity::APP_ID/);
const pathProductionSource = pathSource.split("#[cfg(test)]", 1)[0];
const keyStoreProductionSource = keyStoreSource.split("#[cfg(test)]", 1)[0];
// Built from parts so this shipped check does not spell the retired
// predecessor app ID out verbatim (X03-06).
const retiredAppId = ["eu", "liniewicz", "carlina", "compass"].join(".");
assert.ok(!pathProductionSource.includes(retiredAppId), "retired app ID must not be selected for paths");
assert.match(keyStoreSource, /KEYRING_SERVICE\s*:\s*&str\s*=\s*crate::identity::KEYRING_SERVICE/);
assert.match(keyStoreSource, /KEYRING_ACCOUNT\s*:\s*&str\s*=\s*"capture-spool-key-v1"/);
assert.match(
  keyStoreSource,
  /DELIVERY_KEYRING_SERVICE\s*:\s*&str\s*=\s*crate::identity::DELIVERY_KEYRING_SERVICE/,
);
assert.ok(!keyStoreProductionSource.includes(retiredAppId), "retired app ID must not be selected for credentials");

// No Rust source may carry an identity literal: every key-store service,
// the app identifier, the KDE shortcut component and the D-Bus source
// interface come from the constants build.rs generates from identity.json.
const rustSources = [];
for (const relativePath of await sourcePaths("src-tauri/src")) {
  if (relativePath.endsWith(".rs") || relativePath.endsWith(".js")) {
    rustSources.push(`${relativePath}:\n${await read(`src-tauri/src/${relativePath}`)}`);
  }
}
assert.ok(
  !/net\.iarf/.test(rustSources.join("\n")),
  "Rust sources must take identity values from crate::identity, not literals (see desktop/IDENTITY.md)",
);
assert.match(await read("src-tauri/src/source_context.rs"), /crate::identity::DBUS_SOURCE_INTERFACE/);
assert.match(await read("src-tauri/build.rs"), /identity\.json/);

assert.match(librarySource, /CaptureDeliveryController::start/);
assert.match(librarySource, /native-fixture[\s\S]*CaptureDeliveryController::local_only/);
assert.doesNotMatch(commandSource, /pair_with_carlina|cancel_pairing/);
assert.match(commandSource, /fn\s+connect_pandatask\b/);
const selectedRuntimeSource = `${librarySource}\n${commandSource}\n${releaseSource}`;
assert.ok(!/https?:\/\//i.test(selectedRuntimeSource), "selected delivery and release modules must contain no absolute URL");
assert.ok(!/native[\s_-]*messaging|native[_-]?host/i.test(selectedRuntimeSource), "selected runtime must not reference native messaging hosts");

const scripts = Object.keys(packageJson.scripts);
assert.ok(scripts.includes("check:isolation"));
for (const retainedScript of ["dev", "check", "test", "build", "tauri", "bundle:appimage"]) {
  assert.ok(scripts.includes(retainedScript), `missing retained package script: ${retainedScript}`);
}
assert.deepEqual(
  scripts.filter((name) => /browser|firefox|amo|native.?host|release|sign:|package:(?!.*appimage)|smoke/i.test(name)),
  [],
  "excluded browser, native-host, and release package scripts must stay absent",
);

// The release signing secret must never be job-level env in the release
// workflow GitHub will run, where npm lifecycle scripts and crate build
// scripts could read it. Only the preflight and signing steps may map
// it. The export installs the staged desktop copy at the repository
// root as .github/workflows/desktop-capture-release.yml (D09-03), so
// the installed path takes precedence here; the staged path is the
// private-tree fallback, and when both exist they must match.
async function readIfExists(absolutePath) {
  try {
    return await readFile(absolutePath, "utf8");
  } catch (error) {
    if (error.code === "ENOENT") {
      return null;
    }
    throw error;
  }
}
const repoRoot = path.resolve(desktopRoot, "..");
const installedWorkflow = await readIfExists(
  path.join(repoRoot, ".github", "workflows", "desktop-capture-release.yml"),
);
const stagedWorkflow = await readIfExists(
  path.join(desktopRoot, ".github-workflows", "release.yml"),
);
assert.ok(
  installedWorkflow !== null || stagedWorkflow !== null,
  "desktop release workflow not found at .github/workflows/desktop-capture-release.yml or the staged desktop/.github-workflows/release.yml",
);
if (installedWorkflow !== null && stagedWorkflow !== null) {
  assert.equal(
    installedWorkflow,
    stagedWorkflow,
    "the installed desktop release workflow differs from the staged copy; the export installs the staged copy verbatim",
  );
}
const releaseWorkflow = installedWorkflow ?? stagedWorkflow;
const workflowLines = releaseWorkflow.split("\n");
const secretMapping = /^\s+PANDATASK_RELEASE_SIGNING_KEY:\s*\$\{\{\s*secrets\.PANDATASK_RELEASE_SIGNING_KEY\s*\}\}/;
for (let index = 0; index < workflowLines.length; index += 1) {
  if (!/^ {4}env:$/.test(workflowLines[index])) {
    continue;
  }
  for (let blockIndex = index + 1; blockIndex < workflowLines.length; blockIndex += 1) {
    const blockLine = workflowLines[blockIndex];
    if (/^ {0,4}\S/.test(blockLine)) {
      break;
    }
    assert.ok(
      !secretMapping.test(blockLine),
      "the release signing secret must not be set in job-level env in the release workflow",
    );
  }
}
const stepStarts = workflowLines
  .map((line, index) => ({ line, index }))
  .filter(({ line }) => /^ {6}- (?:name|uses):/.test(line));
const stepsWithSecret = [];
let secretMappingCount = 0;
for (let stepIndex = 0; stepIndex < stepStarts.length; stepIndex += 1) {
  const { line, index } = stepStarts[stepIndex];
  const end = stepIndex + 1 < stepStarts.length ? stepStarts[stepIndex + 1].index : workflowLines.length;
  const label = line.replace(/^ {6}- (?:name|uses):\s*/, "").trim();
  const mappings = workflowLines.slice(index, end).filter((candidate) => secretMapping.test(candidate));
  secretMappingCount += mappings.length;
  if (mappings.length > 0) {
    stepsWithSecret.push(label);
  }
}
assert.equal(secretMappingCount, 2, "the release signing secret must be mapped in exactly two workflow steps");
assert.deepEqual(
  stepsWithSecret,
  [
    "Fail closed without signing secret or pinned public key",
    "Stage, sign and checksum the release assets",
  ],
  "only the preflight and signing steps may receive the release signing secret",
);

const rustSourcePaths = await sourcePaths("src-tauri/src");
assert.deepEqual(
  rustSourcePaths.filter((relativePath) => /native[-_ ]?host|browser[-_ ]?smoke/i.test(relativePath)),
  [],
  "excluded native-host and browser-smoke Rust producers must stay absent",
);

console.log("Pandatask Capture isolation checks passed.");
