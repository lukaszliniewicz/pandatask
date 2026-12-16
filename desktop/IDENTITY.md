# Desktop client identity

The canonical desktop identity lives in `identity.json` in this directory:

| Field | Used for |
|---|---|
| `appId` | The Tauri bundle identifier, the data and config directory names, the `.desktop` file name, the KWin rule name, and the KDE shortcut component |
| `productName` | Display name in the Tauri config, installer and window rules |
| `npmPackageName` | The npm package name in `package.json` and `package-lock.json` |
| `keyringService` | The operating-system keyring service for the spool key and, with suffixes, the delivery, credential and screencast token entries |
| `dbusSourceInterface` | The private D-Bus interface between the app and its KWin source script |

Some consumers cannot read the file at build time, so their copies are generated from it:

- Rust reads it in `src-tauri/build.rs`, which generates the constants in `src-tauri/src/identity.rs` (app identifier, keyring services, D-Bus interface). Edit `identity.json`, never the generated file.
- `src-tauri/tauri.conf.json`, `package.json`, `package-lock.json`, `scripts/install-linux.sh`, `scripts/uninstall-linux.sh`, `scripts/recover-linux.sh` and `linux/<appId>.kwinrule` carry copies that `scripts/sync-identity.mjs` rewrites. Run `npm run sync:identity` after editing `identity.json`; `node scripts/sync-identity.mjs --check` (also run by `npm run check:isolation`) fails until every copy agrees.

(The shell scripts keep a literal copy on purpose: the installer is shipped on its own beside the AppImage and must work without the source tree. The sync script keeps that literal honest. It also keeps the installer's embedded `RELEASE_PUBLIC_KEY_SHA256` fingerprint in step with `scripts/release-public-key.pem`, so the installer refuses a different adjacent key.)

## The maintainer's identity never changes in the maintainer's build

The values in `identity.json` in the maintainer's own build are the identity existing installs depend on. Keep them unchanged there. The app ID is not cosmetic: it names the data and config directories, the keyring services holding the spool key and the paired account passwords, and the desktop and window-rule entries. Changing any of it makes a different app that cannot see an existing install's captures or stored passwords, and existing installs stop receiving updates under the old identity. `npm run check:isolation` fails if the derived copies disagree with `identity.json`.

## Forking: set your own identity

A fork needs its own identity, never the maintainer's:

1. Choose your own reverse-DNS app ID under a domain you control, your own npm scope, and your own keyring service and D-Bus interface names.
2. Set all five fields in `identity.json`.
3. Run `npm run sync:identity` and `npm run check:isolation` until they pass.
4. Set up your own release signing key as described in `RELEASING.md`; the pinned public key and installer in this tree belong to the maintainer's release process. After replacing `scripts/release-public-key.pem`, run `npm run sync:identity` again so the fingerprint embedded in `scripts/install-linux.sh` follows the new key.

A build under a new identity installs beside the maintainer's one with separate data and vault entries; it does not migrate or replace an existing install.

## The public tree placeholder

The public source export (`scripts/public-tree/export.mjs`) replaces `identity.json` with a placeholder (`invalid.example.pandatask.capture`, an `@example.invalid` npm name) and rewrites every derived copy to match, so a build from the public tree installs as a separate app and never touches the maintainer build's data or vault entries. A local development build with the placeholder works. Signed-release packaging refuses while it is in place: the release workflow runs `scripts/check-release-identity.mjs` before building, and `scripts/sign-release.sh` refuses to sign, both naming `desktop/identity.json` as the file to edit.
