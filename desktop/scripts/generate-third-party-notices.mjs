import { spawnSync } from "node:child_process";
import { existsSync, readFileSync, readdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const outputPath = path.join(root, "THIRD_PARTY_NOTICES.md");
const checkOnly = process.argv.includes("--check");

function run(command, args) {
  const result = spawnSync(command, args, {
    cwd: root,
    encoding: "utf8",
    maxBuffer: 64 * 1024 * 1024,
  });
  if (result.error) {
    throw result.error;
  }
  if (result.status !== 0) {
    throw new Error(`${command} ${args.join(" ")} failed:\n${result.stderr ?? ""}`);
  }
  return result.stdout;
}

function parseJsonOutput(command, args) {
  const result = spawnSync(command, args, {
    cwd: root,
    encoding: "utf8",
    maxBuffer: 64 * 1024 * 1024,
  });
  if (result.error) {
    throw result.error;
  }
  // npm ls still prints its JSON tree on stdout when it reports problems.
  return JSON.parse(result.stdout);
}

function cargoLicence(package_) {
  if (package_.license) {
    return package_.license;
  }
  if (package_.license_file) {
    return `Licence file: ${package_.license_file}`;
  }
  return "Not recorded in Cargo metadata";
}

function rustDependencies() {
  const metadata = JSON.parse(
    run("cargo", [
      "metadata",
      "--locked",
      "--format-version",
      "1",
      "--manifest-path",
      "src-tauri/Cargo.toml",
    ]),
  );
  const byId = new Map(metadata.packages.map((package_) => [package_.id, package_]));
  const rootPackage = metadata.packages.find(
    (package_) => package_.name === "pandatask-capture",
  );
  if (!rootPackage) {
    throw new Error("pandatask-capture package not found in Cargo metadata");
  }
  const nodes = new Map(metadata.resolve.nodes.map((node) => [node.id, node]));
  const seen = new Set();
  const queue = [rootPackage.id];
  while (queue.length > 0) {
    const id = queue.pop();
    if (seen.has(id)) {
      continue;
    }
    seen.add(id);
    const node = nodes.get(id);
    for (const dependency of node?.deps ?? []) {
      // Normal dependencies only: build and development dependencies are
      // not shipped in the client binary.
      const kinds = dependency.dep_kinds.map((kind) => kind.kind);
      if (kinds.includes(null)) {
        queue.push(dependency.pkg);
      }
    }
  }
  seen.delete(rootPackage.id);
  return [...seen]
    .map((id) => byId.get(id))
    .filter(Boolean)
    .map((package_) => ({
      name: package_.name,
      version: package_.version,
      licence: cargoLicence(package_),
      manifestDir: path.dirname(package_.manifest_path),
      licenceFile: package_.license_file ?? null,
    }))
    .sort(
      (a, b) =>
        a.name.localeCompare(b.name) || a.version.localeCompare(b.version),
    );
}

function npmLicence(package_) {
  if (typeof package_.license === "string" && package_.license) {
    return package_.license;
  }
  if (Array.isArray(package_.licenses)) {
    return package_.licenses
      .map((entry) => (typeof entry === "string" ? entry : entry?.type))
      .filter(Boolean)
      .join(" OR ");
  }
  return "Not recorded in package.json";
}

function scanNodeModules(directory, found) {
  let entries;
  try {
    entries = readdirSync(directory, { withFileTypes: true });
  } catch {
    return;
  }
  for (const entry of entries) {
    if (entry.name.startsWith(".")) {
      continue;
    }
    const fullPath = path.join(directory, entry.name);
    if (!entry.isDirectory()) {
      continue;
    }
    const manifestPath = path.join(fullPath, "package.json");
    if (existsSync(manifestPath)) {
      try {
        const package_ = JSON.parse(readFileSync(manifestPath, "utf8"));
        if (package_.name && package_.version) {
          found.set(`${package_.name}@${package_.version}`, { package_, directory: fullPath });
        }
      } catch {
        // A malformed installed manifest is reported as not recorded.
      }
    }
    if (entry.name.startsWith("@")) {
      scanNodeModules(fullPath, found);
    }
    scanNodeModules(path.join(fullPath, "node_modules"), found);
  }
}

function npmDependencies() {
  const tree = parseJsonOutput("npm", ["ls", "--json", "--prod", "--all"]);
  const installed = new Map();
  scanNodeModules(path.join(root, "node_modules"), installed);
  const seen = new Map();
  const walk = (dependencies) => {
    for (const [name, entry] of Object.entries(dependencies ?? {})) {
      const version = entry?.version ?? "unknown";
      seen.set(`${name}@${version}`, { name, version });
      walk(entry?.dependencies);
    }
  };
  walk(tree.dependencies);
  return [...seen.values()]
    .map(({ name, version }) => {
      const found = installed.get(`${name}@${version}`);
      return {
        name,
        version,
        licence: npmLicence(found?.package_ ?? {}),
        manifestDir: found?.directory ?? null,
        licenceFile: null,
      };
    })
    .sort(
      (a, b) =>
        a.name.localeCompare(b.name) || a.version.localeCompare(b.version),
    );
}

// Licence texts (Q-02, D09-01). The appendix reproduces every licence
// file a package ships, verbatim, so copyright lines and texts travel
// with the release assets. A package with no licence file in its
// installed copy fails generation unless a reviewed entry below covers
// it, keyed by name and version so an update is reviewed afresh.
const LICENCE_FILE_PATTERN =
  /^(licen[cs]e|copying|notice)(?:[-._][a-z0-9]+)*$/i;
const LICENCE_FILE_EXCLUDED_EXTENSIONS = /\.(?:js|mjs|cjs|ts|json|toml)$/i;

export function licenceFileNames(entries) {
  return entries
    .filter(
      (entry) =>
        LICENCE_FILE_PATTERN.test(entry) &&
        !LICENCE_FILE_EXCLUDED_EXTENSIONS.test(entry),
    )
    .sort((a, b) => a.localeCompare(b));
}

function mitText(holderLine) {
  const lines = ["MIT License", ""];
  if (holderLine) {
    lines.push(`Copyright (c) ${holderLine}`, "");
  }
  lines.push(
    "Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the \"Software\"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:",
    "",
    "The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.",
    "",
    "THE SOFTWARE IS PROVIDED \"AS IS\", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.",
    "",
  );
  return lines.join("\n");
}

// Reviewed fallbacks for packages that ship no licence file in their
// published archive. `extraFiles` names licence notices the crate does
// ship under another name; `mitHolder` is the copyright holder recorded
// in the crate itself for the standard MIT text (one of the licences
// the crate offers, or its recorded licence), or null when the crate
// records no holder at all.
const REVIEWED_LICENCE_TEXTS = new Map([
  // cesu8 states its dual Apache-2.0/MIT terms and the Rust Project's
  // copyright in COPYRIGHT-RUST.txt, and its lib.rs header names
  // The Rust Project Developers and Eric Kidd.
  ["cesu8@1.1.0", { extraFiles: ["COPYRIGHT-RUST.txt"], mitHolder: "2012-2014 The Rust Project Developers and Eric Kidd" }],
  // jni-sys-macros records no licence file; its Cargo.toml names
  // Robert Bragg as author.
  ["jni-sys-macros@0.4.1", { extraFiles: [], mitHolder: "Robert Bragg" }],
  // r-efi ships its triple-licence grant and copyright holders in its
  // AUTHORS file instead of a licence file.
  ["r-efi@6.0.0", { extraFiles: ["AUTHORS"], mitHolder: null, mitText: false }],
  // rsqlite-vfs records MIT through its rusqlite workspace licence
  // and ships no licence file or holder line.
  ["rsqlite-vfs@0.1.1", { extraFiles: [], mitHolder: null }],
  // rustls-platform-verifier-android ships no licence file; the
  // sibling rustls-platform-verifier crate of the same project ships
  // LICENSE-MIT headed Copyright (c) 2022 1Password.
  ["rustls-platform-verifier-android@0.1.1", { extraFiles: [], mitHolder: "2022 1Password" }],
  // The winapi crates ship no licence file; their lib.rs header reads
  // Copyright (c) 2016 winapi-rs developers, licensed MIT/Apache-2.0.
  ["winapi-i686-pc-windows-gnu@0.4.0", { extraFiles: [], mitHolder: "2016 winapi-rs developers" }],
  ["winapi-x86_64-pc-windows-gnu@0.4.0", { extraFiles: [], mitHolder: "2016 winapi-rs developers" }],
  // is-reference and locate-character ship no licence file; their
  // README licence section records MIT and their package.json names
  // Rich Harris as author.
  ["is-reference@3.0.3", { extraFiles: [], mitHolder: "Rich Harris" }],
  ["locate-character@3.0.0", { extraFiles: [], mitHolder: "Rich Harris" }],
]);

function normaliseLicenceText(text) {
  return text.replace(/\r\n?/g, "\n").trim() + "\n";
}

export function licenceBlocksForPackage(pkg) {
  const blocks = [];
  if (pkg.manifestDir && existsSync(pkg.manifestDir)) {
    const files = new Set(licenceFileNames(readdirSync(pkg.manifestDir)));
    if (pkg.licenceFile) {
      files.add(pkg.licenceFile);
    }
    for (const file of [...files].sort((a, b) => a.localeCompare(b))) {
      const fullPath = path.join(pkg.manifestDir, file);
      if (!existsSync(fullPath)) {
        continue;
      }
      const text = normaliseLicenceText(readFileSync(fullPath, "utf8"));
      if (text.trim().length > 0) {
        blocks.push({ file, text });
      }
    }
  }
  if (blocks.length > 0) {
    return blocks;
  }
  const reviewed = REVIEWED_LICENCE_TEXTS.get(`${pkg.name}@${pkg.version}`);
  if (!reviewed) {
    return [];
  }
  for (const file of reviewed.extraFiles) {
    if (pkg.manifestDir && existsSync(path.join(pkg.manifestDir, file))) {
      const text = normaliseLicenceText(
        readFileSync(path.join(pkg.manifestDir, file), "utf8"),
      );
      if (text.trim().length > 0) {
        blocks.push({ file, text });
      }
    }
  }
  if (reviewed.mitText !== false) {
    blocks.push({
      file: "standard MIT text (the package ships no licence file)",
      text: mitText(reviewed.mitHolder),
    });
  }
  return blocks;
}

export function withLicenceTexts(packages) {
  const missing = [];
  const enriched = packages.map((pkg) => {
    const blocks = licenceBlocksForPackage(pkg);
    if (blocks.length === 0) {
      missing.push(`${pkg.name}@${pkg.version}`);
    }
    return { ...pkg, blocks };
  });
  if (missing.length > 0) {
    throw new Error(
      `No licence text found for package(s): ${missing.join(", ")}. ` +
        "Run `cargo fetch --locked` and `npm ci` so the installed copies are present, " +
        "or add a reviewed licence text to desktop/scripts/generate-third-party-notices.mjs.",
    );
  }
  return enriched;
}

export function fenceFor(text) {
  let longest = 0;
  for (const match of text.matchAll(/`+/g)) {
    longest = Math.max(longest, match[0].length);
  }
  return "`".repeat(Math.max(3, longest + 1));
}

function cell(value) {
  return String(value).replaceAll("|", "\\|");
}

function table(rows) {
  const lines = [
    "| Package | Version | Licence |",
    "| --- | --- | --- |",
    ...rows.map(
      (row) => `| ${cell(row.name)} | ${cell(row.version)} | ${cell(row.licence)} |`,
    ),
  ];
  return lines.join("\n");
}

function appendix(title, packages) {
  const lines = [`## ${title}`, ""];
  for (const pkg of packages) {
    lines.push(`### ${pkg.name}@${pkg.version} (${cell(pkg.licence)})`, "");
    for (const block of pkg.blocks) {
      const fence = fenceFor(block.text);
      lines.push(`\`${cell(block.file)}\`:`, "", fence + "text", block.text.trimEnd(), fence, "");
    }
  }
  return lines;
}

export function renderNotices(rust, npm) {
  return [
    "# Third-party notices",
    "",
    "Pandatask Capture is distributed with the third-party software listed below.",
    "This file is generated from `cargo metadata`, `npm ls --json --prod` and the",
    "licence files in the installed copies (the Cargo registry cache and",
    "`node_modules/`). Do not edit it by hand. Regenerate it with",
    "`npm run notices:generate` after `cargo fetch --locked` and `npm ci`",
    "whenever the lockfiles change; `npm run check:notices` fails when this",
    "file is stale.",
    "",
    "The Rust list covers normal dependencies reachable from the",
    "`pandatask-capture` package in the Cargo resolve graph (all targets).",
    "Build and development dependencies are excluded. Licence expressions are",
    "copied from package metadata. Where an expression joins licences with",
    "`AND`, every licence applies, so every licence text of the package is",
    "reproduced below. Where it offers a choice with `OR`, every licence file",
    "the package ships is likewise reproduced. The packages that ship no",
    "licence file (seven crates and two npm packages) are covered by reviewed",
    "entries: the notice the crate does ship where it has one, and the",
    "standard MIT text under the copyright holder the crate records. The",
    "MPL-2.0 text of `option-ext` is reproduced in full in its section below.",
    "",
    "## Rust dependencies",
    "",
    table(rust),
    "",
    "## npm production dependencies",
    "",
    table(npm),
    "",
    "## Licence texts",
    "",
    "The licence text of each package above, as shipped with the installed",
    "copy. Where a package ships several licence files, each one is",
    "reproduced in full.",
    "",
    ...appendix("Rust dependencies", rust),
    ...appendix("npm production dependencies", npm),
    "",
  ].join("\n");
}

function main() {
  const rust = withLicenceTexts(rustDependencies());
  const npm = withLicenceTexts(npmDependencies());
  const content = renderNotices(rust, npm);
  if (checkOnly) {
    let current = null;
    try {
      current = readFileSync(outputPath, "utf8");
    } catch {
      current = null;
    }
    if (current !== content) {
      console.error(
        "THIRD_PARTY_NOTICES.md is stale. Run `npm run notices:generate` and commit the result.",
      );
      process.exit(1);
    }
    console.log(
      `THIRD_PARTY_NOTICES.md is up to date (${rust.length} Rust and ${npm.length} npm packages).`,
    );
  } else {
    writeFileSync(outputPath, content);
    console.log(
      `Wrote THIRD_PARTY_NOTICES.md (${rust.length} Rust and ${npm.length} npm packages).`,
    );
  }
}

if (
  process.argv[1] &&
  path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
  main();
}
