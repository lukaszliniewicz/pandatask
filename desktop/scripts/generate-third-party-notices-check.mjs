// Node test for the notices generator helpers. Named without a .test.
// segment so vitest (which owns desktop/src) does not claim it; run it
// with `npm run test:notices`.
import assert from "node:assert/strict";
import { mkdtempSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import { test } from "node:test";
import {
  fenceFor,
  licenceBlocksForPackage,
  licenceFileNames,
  renderNotices,
  withLicenceTexts,
} from "./generate-third-party-notices.mjs";

function tempCrate(files) {
  const directory = mkdtempSync(path.join(tmpdir(), "pandatask-crate-"));
  for (const [name, contents] of Object.entries(files)) {
    writeFileSync(path.join(directory, name), contents);
  }
  return directory;
}

test("licence file names include underscore variants and exclude scripts", () => {
  assert.deepEqual(
    licenceFileNames([
      "LICENSE_MIT",
      "LICENSE-APACHE",
      "license-update.mjs",
      "Cargo.toml",
      "LICENSE",
    ]),
    ["LICENSE", "LICENSE_MIT", "LICENSE-APACHE"],
  );
});

test("licence blocks read every licence file a crate ships", () => {
  const directory = tempCrate({
    "LICENSE-MIT": "MIT text\nCopyright (c) Example\n",
    "LICENSE-APACHE": "Apache text\n",
    "build.rs": "fn main() {}\n",
  });
  const blocks = licenceBlocksForPackage({
    name: "example",
    version: "1.0.0",
    licence: "MIT OR Apache-2.0",
    manifestDir: directory,
    licenceFile: null,
  });
  assert.deepEqual(
    blocks.map((block) => block.file),
    ["LICENSE-APACHE", "LICENSE-MIT"],
  );
  assert.match(blocks[1].text, /Copyright \(c\) Example/);
});

test("a package with no licence text and no reviewed entry fails", () => {
  const directory = tempCrate({ "README.md": "hi\n" });
  const pkg = {
    name: "mystery",
    version: "9.9.9",
    licence: "MIT",
    manifestDir: directory,
    licenceFile: null,
  };
  assert.deepEqual(licenceBlocksForPackage(pkg), []);
  assert.throws(() => withLicenceTexts([pkg]), /No licence text found .* mystery@9\.9\.9/);
});

test("a reviewed entry supplies the standard MIT text with its recorded holder", () => {
  const directory = tempCrate({});
  const blocks = licenceBlocksForPackage({
    name: "is-reference",
    version: "3.0.3",
    licence: "MIT",
    manifestDir: directory,
    licenceFile: null,
  });
  assert.equal(blocks.length, 1);
  assert.match(blocks[0].text, /Copyright \(c\) Rich Harris/);
  assert.match(blocks[0].text, /Permission is hereby granted/);
});

test("rendered notices keep AND expressions and reproduce each text in a fence", () => {
  const rust = [
    {
      name: "example-sys",
      version: "1.0.0",
      licence: "ISC AND (Apache-2.0 OR ISC)",
      blocks: [
        { file: "LICENSE", text: "ISC text\n" },
        { file: "LICENSE-APACHE", text: "Apache```text\n" },
      ],
    },
  ];
  const content = renderNotices(rust, []);
  assert.match(content, /\| example-sys \| 1\.0\.0 \| ISC AND \(Apache-2\.0 OR ISC\) \|/);
  assert.match(content, /### example-sys@1\.0\.0 \(ISC AND \(Apache-2\.0 OR ISC\)\)/);
  assert.ok(content.includes("````text\nApache```text\n````"));
  assert.ok(fenceFor("a ``` b").length > 3);
});
