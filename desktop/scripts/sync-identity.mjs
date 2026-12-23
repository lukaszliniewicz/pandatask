// Keeps every generated copy of the desktop identity in agreement with
// identity.json, the canonical source (see IDENTITY.md).
//
//   node scripts/sync-identity.mjs           rewrite derived files
//   node scripts/sync-identity.mjs --check   report mismatches, change nothing
//   node scripts/sync-identity.mjs --check <desktop-root>
//
// Rust does not use this script: src-tauri/build.rs reads identity.json at
// build time and generates the constants in src/identity.rs. The files
// rewritten here are the ones that cannot read it at build time: the npm
// manifests, the Tauri configuration, the standalone shell scripts and the
// KWin rule. check-isolation.mjs and the public-tree export both use the
// exported helpers below.
import { createHash, createPublicKey } from "node:crypto";
import { readFile, readdir, rename, rm, writeFile } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";

export const PLACEHOLDER_DESKTOP_IDENTITY = Object.freeze({
  appId: "invalid.example.pandatask.capture",
  productName: "Pandatask Capture",
  npmPackageName: "@example.invalid/pandatask-capture",
  keyringService: "invalid.example.pandatask.capture",
  dbusSourceInterface: "invalid.example.CaptureSource",
});

export const SOURCE_INTERFACE_TOKEN = "__PANDATASK_SOURCE_INTERFACE__";

// SHA-256 of the DER (SPKI) form of a PEM public key. The installer
// embeds this fingerprint for scripts/release-public-key.pem and refuses
// a different adjacent key, so syncing keeps the two in step.
export function releasePublicKeySha256(pemText) {
  const key = createPublicKey(pemText);
  return createHash("sha256").update(key.export({ type: "spki", format: "der" })).digest("hex");
}

const REVERSE_DNS = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/;
const NPM_NAME = /^@?[a-z0-9][a-z0-9._-]*(?:\/[a-z0-9][a-z0-9._-]*)?$/;
const DBUS_INTERFACE = /^[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)+$/;

export function validateDesktopIdentity(identity) {
  if (!identity || typeof identity !== "object" || Array.isArray(identity)) {
    throw new Error("identity.json must contain a JSON object.");
  }
  const problems = [];
  if (typeof identity.appId !== "string" || !REVERSE_DNS.test(identity.appId)) {
    problems.push("appId must be a reverse-DNS name such as net.example.pandatask.capture");
  }
  const hasControlCharacter = (value) => [...value].some((char) => char.codePointAt(0) < 0x20);
  if (
    typeof identity.productName !== "string" ||
    identity.productName.trim() === "" ||
    /['"\\]/.test(identity.productName) ||
    (typeof identity.productName === "string" && hasControlCharacter(identity.productName))
  ) {
    problems.push("productName must be non-empty and contain no quotes or control characters");
  }
  if (typeof identity.npmPackageName !== "string" || !NPM_NAME.test(identity.npmPackageName)) {
    problems.push("npmPackageName must be a valid npm package name");
  }
  if (typeof identity.keyringService !== "string" || !REVERSE_DNS.test(identity.keyringService)) {
    problems.push("keyringService must be a reverse-DNS name");
  }
  if (typeof identity.dbusSourceInterface !== "string" || !DBUS_INTERFACE.test(identity.dbusSourceInterface)) {
    problems.push("dbusSourceInterface must be a dotted D-Bus interface name");
  }
  if (problems.length) {
    throw new Error(`identity.json is invalid: ${problems.join("; ")} (see desktop/IDENTITY.md).`);
  }
  return identity;
}

export async function readDesktopIdentity(root) {
  const text = await readFile(path.join(root, "identity.json"), "utf8");
  return validateDesktopIdentity(JSON.parse(text));
}

export function isPlaceholderDesktopIdentity(identity) {
  return identity?.appId === PLACEHOLDER_DESKTOP_IDENTITY.appId;
}

// Signed-release packaging refuses if ANY identity field still carries its
// placeholder value, not only appId: a half-customised identity.json would
// otherwise sign a release whose npm name, keyring service or D-Bus
// interface still points at the neutral placeholder.
// The compositor tells Capture's windows apart by title, so the panel's differs.
function windowTitle(window, identity) {
  return window.label === "panel" ? `${identity.productName} panel` : identity.productName;
}

export const PLACEHOLDER_IDENTITY_FIELDS = ["appId", "npmPackageName", "keyringService", "dbusSourceInterface"];

export function placeholderIdentityFields(identity) {
  return PLACEHOLDER_IDENTITY_FIELDS.filter((field) => identity?.[field] === PLACEHOLDER_DESKTOP_IDENTITY[field]);
}

function kwinClassPattern(appId) {
  return appId.split(".").map((label) => label.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join("[.]");
}

async function readText(root, relativePath, mismatches) {
  try {
    return await readFile(path.join(root, relativePath), "utf8");
  } catch {
    mismatches?.push(`${relativePath}: missing`);
    return null;
  }
}

async function readJson(root, relativePath, mismatches) {
  const text = await readText(root, relativePath, mismatches);
  if (text === null) {
    return null;
  }
  try {
    return JSON.parse(text);
  } catch {
    mismatches?.push(`${relativePath}: not valid JSON`);
    return null;
  }
}

async function writeText(root, relativePath, text, changed) {
  const absolute = path.join(root, relativePath);
  let current = null;
  try {
    current = await readFile(absolute, "utf8");
  } catch {
    // A missing file is created below with the derived content.
  }
  if (current !== text) {
    await writeFile(absolute, text);
    changed.push(relativePath);
  }
}

function replaceOnce(text, regex, replacement, label, mismatches) {
  if (!regex.test(text)) {
    mismatches?.push(`${label}: expected line not found`);
    return text;
  }
  return text.replace(regex, replacement);
}

function capture(text, regex) {
  return text?.match(regex)?.[1] ?? null;
}

// Rewrites the derived files under root to match identity. Returns the
// relative paths that changed. With checkOnly, writes nothing and returns
// the mismatch descriptions instead of throwing on the first one.
export async function syncDesktopIdentity(root, identity, { checkOnly = false } = {}) {
  validateDesktopIdentity(identity);
  const changed = [];
  const mismatches = [];
  const note = (message) => mismatches.push(message);

  const applyJson = async (relativePath, mutate, expectations) => {
    const data = await readJson(root, relativePath, checkOnly ? mismatches : undefined);
    if (!data) {
      if (!checkOnly) {
        throw new Error(`${relativePath}: missing or not valid JSON; cannot sync identity.`);
      }
      return;
    }
    if (checkOnly) {
      for (const [label, actual, expected] of expectations(data)) {
        if (actual !== expected) {
          note(`${relativePath}: ${label} is ${JSON.stringify(actual)}, identity.json says ${JSON.stringify(expected)}`);
        }
      }
      return;
    }
    const updated = mutate(structuredClone(data));
    await writeText(root, relativePath, `${JSON.stringify(updated, null, 2)}\n`, changed);
  };

  await applyJson(
    "package.json",
    (data) => {
      data.name = identity.npmPackageName;
      return data;
    },
    (data) => [["name", data.name, identity.npmPackageName]],
  );
  await applyJson(
    "package-lock.json",
    (data) => {
      data.name = identity.npmPackageName;
      if (data.packages?.[""]) {
        data.packages[""].name = identity.npmPackageName;
      }
      return data;
    },
    (data) => [
      ["name", data.name, identity.npmPackageName],
      ["packages[\"\"].name", data.packages?.[""]?.name, identity.npmPackageName],
    ],
  );
  await applyJson(
    "src-tauri/tauri.conf.json",
    (data) => {
      data.identifier = identity.appId;
      data.productName = identity.productName;
      if (Array.isArray(data.app?.windows)) {
        for (const window of data.app.windows) {
          if (typeof window.title === "string") {
            window.title = windowTitle(window, identity);
          }
        }
      }
      return data;
    },
    (data) => [
      ["identifier", data.identifier, identity.appId],
      ["productName", data.productName, identity.productName],
      ...(data.app?.windows ?? []).map((window, index) => [
        `app.windows[${index}].title`,
        window.title,
        windowTitle(window, identity),
      ]),
    ],
  );

  // The installer fingerprint follows the pinned release key, when the
  // root carries one. Fixture roots without that key skip the field, so
  // identity-only sync fixtures stay valid.
  let expectedReleasePublicKeySha256 = null;
  try {
    const pemText = await readFile(path.join(root, "scripts/release-public-key.pem"), "utf8");
    expectedReleasePublicKeySha256 = releasePublicKeySha256(pemText);
  } catch (error) {
    if (error?.code !== "ENOENT") {
      if (checkOnly) {
        note(`scripts/release-public-key.pem: not a valid public key (${error.message})`);
      } else {
        throw new Error(`scripts/release-public-key.pem: not a valid public key (${error.message})`);
      }
    }
  }

  const shellExpectations = [
    {
      relativePath: "scripts/install-linux.sh",
      fields: [
        ["APP_ID", /^readonly APP_ID='([^']*)'/m, identity.appId],
        ["APP_NAME", /^readonly APP_NAME='([^']*)'/m, identity.productName],
        ["DESKTOP_NAME", /^readonly DESKTOP_NAME='([^']*)'/m, `${identity.appId}.desktop`],
        ...(expectedReleasePublicKeySha256
          ? [["RELEASE_PUBLIC_KEY_SHA256", /^readonly RELEASE_PUBLIC_KEY_SHA256='([^']*)'/m, expectedReleasePublicKeySha256]]
          : []),
      ],
    },
    {
      relativePath: "scripts/uninstall-linux.sh",
      fields: [
        ["APP_ID", /^readonly APP_ID='([^']*)'/m, identity.appId],
        ["DESKTOP_NAME", /^readonly DESKTOP_NAME='([^']*)'/m, `${identity.appId}.desktop`],
      ],
    },
  ];
  for (const { relativePath, fields } of shellExpectations) {
    const text = await readText(root, relativePath, checkOnly ? mismatches : undefined);
    if (text === null) {
      if (!checkOnly) {
        throw new Error(`${relativePath}: missing; cannot sync identity.`);
      }
      continue;
    }
    if (checkOnly) {
      for (const [label, regex, expected] of fields) {
        const actual = capture(text, regex);
        if (actual !== expected) {
          note(`${relativePath}: ${label} is ${JSON.stringify(actual)}, identity.json says ${JSON.stringify(expected)}`);
        }
      }
      continue;
    }
    let updated = text;
    for (const [, regex, expected] of fields) {
      updated = replaceOnce(updated, regex, (match) => match.replace(/'[^']*'/, `'${expected}'`), relativePath, undefined);
    }
    await writeText(root, relativePath, updated, changed);
  }

  const recoverPath = "scripts/recover-linux.sh";
  const recoverRegex = /(\/\.config\}\/)[^\s"']+/;
  const recoverText = await readText(root, recoverPath, checkOnly ? mismatches : undefined);
  if (recoverText === null) {
    if (!checkOnly) {
      throw new Error(`${recoverPath}: missing; cannot sync identity.`);
    }
  } else if (checkOnly) {
    const actual = capture(recoverText, /profile_root=[^\n]*\/\.config\}\/([^\s"']+)/);
    if (actual !== identity.appId) {
      note(`${recoverPath}: profile directory is ${JSON.stringify(actual)}, identity.json appId says ${JSON.stringify(identity.appId)}`);
    }
  } else {
    const updated = replaceOnce(recoverText, recoverRegex, `$1${identity.appId}`, recoverPath, undefined);
    await writeText(root, recoverPath, updated, changed);
  }

  // The KWin source script receives the D-Bus interface from Rust at
  // runtime; the token must stay in the file so no build keeps a literal.
  const kwinSourcePath = "src-tauri/src/kwin_source.js";
  const kwinSource = await readText(root, kwinSourcePath, checkOnly ? mismatches : undefined);
  if (kwinSource !== null && !kwinSource.includes(SOURCE_INTERFACE_TOKEN)) {
    note(`${kwinSourcePath}: missing the ${SOURCE_INTERFACE_TOKEN} token; Rust substitutes identity.json dbusSourceInterface at runtime`);
  }

  const linuxRelative = "linux";
  let kwinFiles = [];
  try {
    kwinFiles = (await readdir(path.join(root, linuxRelative))).filter((name) => name.endsWith(".kwinrule")).sort();
  } catch {
    note(`${linuxRelative}: missing`);
  }
  const expectedRuleName = `${identity.appId}.kwinrule`;
  if (checkOnly) {
    if (kwinFiles.length !== 1 || kwinFiles[0] !== expectedRuleName) {
      note(`${linuxRelative}: KWin rule file is ${JSON.stringify(kwinFiles)}, identity.json appId says ${JSON.stringify(expectedRuleName)}`);
    }
  }
  const ruleName = kwinFiles.length === 1 ? kwinFiles[0] : expectedRuleName;
  const ruleRelative = `${linuxRelative}/${ruleName}`;
  const ruleText = await readText(root, ruleRelative, checkOnly ? mismatches : undefined);
  if (ruleText !== null) {
    const expectedClass = kwinClassPattern(identity.appId);
    const wmclass = capture(ruleText, /^wmclass=(\S+)$/m);
    const expectedWmclass = `^(${expectedClass}|[Pp]andatask-capture)$`;
    if (checkOnly) {
      if (wmclass !== expectedWmclass) {
        note(`${ruleRelative}: wmclass is ${JSON.stringify(wmclass)}, identity.json appId says ${JSON.stringify(expectedWmclass)}`);
      }
      const header = capture(ruleText, /^\[([^\]]+)\]/m);
      if (header !== identity.productName) {
        note(`${ruleRelative}: section header is ${JSON.stringify(header)}, identity.json productName says ${JSON.stringify(identity.productName)}`);
      }
    } else {
      let updated = ruleText;
      updated = updated.replace(/^\[.*\]$/m, `[${identity.productName}]`);
      updated = updated.replace(/^Description=.*$/m, `Description=${identity.productName} floating widget`);
      updated = updated.replace(/^wmclass=.*$/m, `wmclass=${expectedWmclass}`);
      await writeText(root, ruleRelative, updated, changed);
      if (ruleName !== expectedRuleName) {
        await rename(path.join(root, ruleRelative), path.join(root, linuxRelative, expectedRuleName));
        changed.push(`${linuxRelative}/${expectedRuleName} (renamed from ${ruleName})`);
        await rm(path.join(root, ruleRelative), { force: true }).catch(() => {});
      }
    }
  } else if (!checkOnly && kwinFiles.length === 1) {
    throw new Error(`${ruleRelative}: missing; cannot sync identity.`);
  }

  return checkOnly ? mismatches : changed;
}

export async function checkDesktopIdentity(root, identity) {
  return syncDesktopIdentity(root, identity, { checkOnly: true });
}

async function main() {
  const args = process.argv.slice(2);
  const checkOnly = args.includes("--check");
  const positional = args.filter((arg) => arg !== "--check");
  if (positional.length > 1 || args.some((arg) => arg.startsWith("--") && arg !== "--check")) {
    process.stderr.write("Usage: node scripts/sync-identity.mjs [--check] [desktop-root]\n");
    process.exitCode = 2;
    return;
  }
  const scriptDir = path.dirname(fileURLToPath(import.meta.url));
  const root = positional[0] ? path.resolve(positional[0]) : path.resolve(scriptDir, "..");
  const identity = await readDesktopIdentity(root);
  if (checkOnly) {
    const mismatches = await checkDesktopIdentity(root, identity);
    if (mismatches.length) {
      process.stderr.write(`Desktop identity is out of agreement with identity.json:\n${mismatches.map((line) => `  ${line}`).join("\n")}\n`);
      process.stderr.write("Run node scripts/sync-identity.mjs to rewrite the derived files (see desktop/IDENTITY.md).\n");
      process.exitCode = 1;
    } else {
      process.stdout.write("Desktop identity files agree with identity.json.\n");
    }
    return;
  }
  const changed = await syncDesktopIdentity(root, identity);
  process.stdout.write(changed.length ? `Synced identity into: ${changed.join(", ")}\n` : "Desktop identity files already agree with identity.json.\n");
}

const invokedPath = process.argv[1] ? path.resolve(process.argv[1]) : "";
if (invokedPath === fileURLToPath(import.meta.url)) {
  await main().catch((error) => {
    process.stderr.write(`sync-identity: ${error.message}\n`);
    process.exitCode = 1;
  });
}
