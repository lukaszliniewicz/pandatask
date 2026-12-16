// Fails closed while any field of desktop/identity.json still carries its
// public-tree placeholder value. A signed release must never ship a
// placeholder identity: existing installs would not update to it, and the
// signing key would be spent on an artefact nobody can install over a real
// one. A local development build with the placeholder is fine and is not
// gated here; only signed-release packaging runs this script (the release
// workflow preflight and scripts/sign-release.sh).
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  placeholderIdentityFields,
  PLACEHOLDER_DESKTOP_IDENTITY,
  readDesktopIdentity,
} from "./sync-identity.mjs";

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, "..");

let identity;
try {
  identity = await readDesktopIdentity(root);
} catch (error) {
  process.stderr.write(`Refusing to package a signed release: desktop/identity.json cannot be used (${error.message})\n`);
  process.exitCode = 1;
}

if (!process.exitCode) {
  const placeholderFields = placeholderIdentityFields(identity);
  if (placeholderFields.length) {
    const described = placeholderFields
      .map((field) => `${field} ${PLACEHOLDER_DESKTOP_IDENTITY[field]}`)
      .join(", ");
    process.stderr.write(
      [
        "Refusing to package a signed release with the placeholder identity in desktop/identity.json.",
        `Still placeholder: ${described}.`,
        "Set your own appId, productName, npmPackageName, keyringService and dbusSourceInterface in desktop/identity.json, run node scripts/sync-identity.mjs, and see desktop/IDENTITY.md (and RELEASING.md for the signing key).",
        "A local development build with the placeholder identity works and installs as a separate app; only signed releases are refused.",
        "",
      ].join("\n"),
    );
    process.exitCode = 1;
  } else {
    process.stdout.write(`Signed-release identity check passed for ${identity.appId}.\n`);
  }
}
