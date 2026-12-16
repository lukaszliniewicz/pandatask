# Releasing Pandatask Capture

Status: the tagged release workflow is
`.github/workflows/desktop-capture-release.yml`, which runs on `capture-v*`
tags. It fails closed until the `PANDATASK_RELEASE_SIGNING_KEY` Actions
secret is set (see "Release signing key" below); the public key at
`desktop/scripts/release-public-key.pem` is committed in this repository.
A local dry run with a throwaway test key proves the signing steps
(`bash scripts/test-release-signing.sh`). The in-app updater remains a
stub (see "Update channel" below) until a Pandatask signing key and
channel are accepted.

## Version bump

The version lives in three places and must agree: `package.json`,
`src-tauri/Cargo.toml` and `src-tauri/tauri.conf.json`. The isolation
check (`npm run check:isolation`) fails until `Cargo.lock` and
`package-lock.json` agree with them too, so regenerate both lockfiles as
part of the bump and commit them together.

Tag desktop releases as `capture-v<version>`, for example
`capture-v0.1.12`. The prefix keeps desktop tags apart from plugin tags
in the same repository. An earlier draft of this document used
`desktop-*` tags; `capture-v*` replaces that scheme, and the workflow
trigger, the tag-version check and this section all use it.

## Release job

On a `capture-v*` tag, the release job
(`.github/workflows/desktop-capture-release.yml`) does the following:

1. Fails closed before building anything if the
   `PANDATASK_RELEASE_SIGNING_KEY` secret is empty, or if the pinned
   public key `desktop/scripts/release-public-key.pem` is missing or is not an
   Ed25519 public key, with a message saying what to set or commit.
   A following step also refuses to build while `identity.json` still
   carries the public-tree placeholder identity (see `IDENTITY.md`);
   `scripts/sign-release.sh` repeats that refusal before signing.
2. Checks out the tagged tree cleanly, checks the tag version against
   `package.json`, and runs `npm ci`.
3. Runs every gate in the checklist below. A red gate stops the release.
4. Builds the frontend and the AppImage with locked dependencies
   (`npm run bundle:appimage`), the pinned Node and Rust toolchains,
   and `SOURCE_DATE_EPOCH` taken from the tagged commit, so the build
   inputs are reproducible.
5. Signs the AppImage with the release key through
   `scripts/sign-release.sh`: a detached 64-byte Ed25519 signature
   (`openssl pkeyutl -sign -inkey <private-key> -rawin`). The script
   writes the secret to a private temporary file, checks that the
   signing key matches the pinned public key, and verifies the
   signature against that pinned key before anything is published.
6. Stages `Pandatask-Capture.AppImage`, its `.sig`,
   `scripts/install-linux.sh` and `scripts/release-public-key.pem`,
   writes `SHA256SUMS` over those staged files by bare filename and
   checks it, then publishes a tagged release containing those files
   and release notes. Build artefacts are attached to the release
   only; they are never committed.

The same signing steps run locally in the dry run
`bash scripts/test-release-signing.sh`, which uses a throwaway test
key generated in a temporary directory and deleted afterwards, and
verifies the result by installing from the staged assets with the
installer's own signature check.

To rotate the key, generate a new pair as below, commit the new public
key, run `npm run sync:identity` so the fingerprint embedded in
`scripts/install-linux.sh` follows the new key, update the Actions
secret, and announce the change in the release notes. Installers shipped
with older releases keep verifying older artefacts with the key pinned
beside them.

## Release signing key (maintainer, once, on their own machine)

The private key is written straight to a mode-600 file outside any repository and is never printed; only the
public half is printed.

```bash
install -d -m 700 ~/.config/pandatask-release && (umask 077 && openssl genpkey -algorithm ed25519 -out ~/.config/pandatask-release/capture-release-key.pem)
(umask 022 && openssl pkey -in ~/.config/pandatask-release/capture-release-key.pem -pubout -out ~/.config/pandatask-release/capture-release-key.pub.pem)
cat ~/.config/pandatask-release/capture-release-key.pub.pem
```

Then:

- **Public key into the repository.** The public half is not secret. It is committed as
  `desktop/scripts/release-public-key.pem` (copy `capture-release-key.pub.pem` there and commit it).
  The installer and the release job pin it from there.
- **Private key into CI (the maintainer, personally).** The maintainer
  stores the key as the Actions secret `PANDATASK_RELEASE_SIGNING_KEY` from their own terminal, signed in to
  `gh` with admin rights on the repository. The shell feeds the file to `gh` on standard input, so the key is
  never printed, never on the command line and never in shell history:

  ```bash
  gh secret set PANDATASK_RELEASE_SIGNING_KEY --app actions --repo lukaszliniewicz/pandatask < ~/.config/pandatask-release/capture-release-key.pem
  ```

  Optional, before it: `openssl pkey -in ~/.config/pandatask-release/capture-release-key.pem -pubout | cmp -s - desktop/scripts/release-public-key.pem && echo matches`
  (run from the repository root) prints `matches` only if the key file is the private half of the pinned public
  key, and shows nothing secret either way. Afterwards `gh secret list --app actions --repo lukaszliniewicz/pandatask`
  shows the secret's name and date, never its value. The release workflow exposes the secret only to its two
  signing steps and writes it to a private temporary file, never to the log. Only the maintainer runs these
  steps, and no automation reads the key.
- **Offline backup.** Keep a copy of `capture-release-key.pem` in the password manager (as an attachment) or on
  encrypted offline storage. Losing it means a new key and a new pinned public key; leaking it means the same,
  plus revoking trust in releases signed after the leak.
- **Never** commit the private key, put it in the workspace, or send it to anyone.

## Installer signature verification

`scripts/install-linux.sh` no longer trusts a caller supplied checksum.
It takes `--appimage` and `--signature` (absolute paths) plus `--version`,
locates `release-public-key.pem` beside itself, and verifies the detached
Ed25519 signature over the AppImage bytes with `openssl pkeyutl -verify`
before copying anything. The SHA-256 it records in the install manifest
is computed locally after verification. A missing pinned key, a missing
or malformed signature, or a tampered file fails closed and writes
nothing. Options `--no-autostart` and `--root` are unchanged.

`scripts/test-install-linux.sh` covers this with a throwaway local key:
it copies the installer into a scratch directory with a generated test
public key beside the copy, signs the fixture AppImages, and checks that
tampered bytes, a missing signature and a missing pinned key are all
rejected without creating artefacts. Test keys are generated per run and
never committed.

## Update channel while the updater is a stub

`src-tauri/src/release.rs` currently reports that capture is unmanaged
and that update checks are unavailable, so the app never updates itself
and never inherits another product's update endpoint.

Until a signed update channel is accepted, updates are manual:

1. Watch the tagged releases for the new AppImage and signature.
2. Run the installer from the new release with the new `--version`.
3. The installer keeps previous versions on disk. Rolling back means
   running the previous release installer again; application data is
   kept either way.

When signing is in place, a future update can wire the release check to
the signed release feed. That change owns the endpoint, the update
signature format, and the migration from manual installs.

## Pre-release checklist

Run from `desktop/` unless stated:

- `npm run check`
- `npm run check:isolation`
- `node scripts/check-release-identity.mjs`
- `npm run check:ipc`
- `cargo fetch --locked` (so the notices generator can read the licence
  files from the Cargo registry cache), then `npm run check:notices`
  and `npm run test:notices`
- `npm test`
- `npm run lint`
- `npm run check:cycles`
- `npm run check:dead-code`
- `bash scripts/test-install-linux.sh`
- `bash scripts/test-release-signing.sh`
- From `src-tauri/`: `cargo fmt --check`
- From `src-tauri/`: `cargo clippy --locked --no-default-features --all-targets -- -D warnings`
- From `src-tauri/`: `cargo test --locked --no-default-features`
- From `src-tauri/`: `cargo clippy --locked --features desktop --all-targets -- -D warnings`
- From `src-tauri/`: `cargo test --locked --features desktop`

Then bump the version, regenerate the lockfiles, re-run
`npm run check:isolation`, tag, and let the release job build and sign.
