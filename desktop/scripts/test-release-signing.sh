#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

# Local dry run of the release signing steps in RELEASING.md and in the
# tagged release workflow (.github-workflows/release.yml, installed at
# the public repository root as .github/workflows/desktop-capture-release.yml).
# It signs with a throwaway TEST key generated fresh in a temporary
# directory, stages the release assets exactly as the workflow does,
# writes and checks SHA256SUMS, and then verifies the result with the
# installer's own check by installing from the staged assets. Test keys
# are created per run under the system temporary directory and deleted
# by the EXIT trap; they are never committed and are not release keys.

SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
SIGN_SCRIPT="$SCRIPT_DIR/sign-release.sh"
INSTALLER="$SCRIPT_DIR/install-linux.sh"
TMP_ROOT=$(mktemp -d "${TMPDIR:-/tmp}/pandatask-release-dry-run.XXXXXXXX")
trap 'rm -rf -- "$TMP_ROOT"' EXIT

# Signed-release dry run only makes sense with a real identity: the
# signing script refuses the public-tree placeholder in identity.json.
# The expected install path follows whatever identity.json declares.
APP_ID=$(sed -n 's/.*"appId"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$SCRIPT_DIR/../identity.json" | head -n 1)
[[ $APP_ID =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || { printf 'test-release-signing: could not read a valid appId from desktop/identity.json\n' >&2; exit 1; }
if [[ $APP_ID == 'invalid.example.pandatask.capture' ]]; then
  printf 'test-release-signing: refusing to run the signed-release dry run with the placeholder identity in desktop/identity.json (see desktop/IDENTITY.md)\n' >&2
  exit 1
fi

fail() {
  printf 'test-release-signing: %s\n' "$*" >&2
  exit 1
}

assert_file_exists() {
  [[ -f $1 && ! -L $1 ]] || fail "expected file to exist: $1"
}

assert_command_fails() {
  if "$@" >"$TMP_ROOT/assert.stdout" 2>"$TMP_ROOT/assert.stderr"; then
    fail 'expected command to fail'
  fi
}

command -v openssl >/dev/null || fail 'openssl is required'
assert_file_exists "$SIGN_SCRIPT"
assert_file_exists "$INSTALLER"

# Throwaway TEST keypair for this dry run only.
TEST_PRIVATE="$TMP_ROOT/test-release-private.pem"
TEST_PUBLIC="$TMP_ROOT/test-release-public.pem"
openssl genpkey -algorithm ED25519 -out "$TEST_PRIVATE" >/dev/null 2>&1 || fail 'could not generate the throwaway test key'
openssl pkey -in "$TEST_PRIVATE" -pubout -out "$TEST_PUBLIC" >/dev/null 2>&1 || fail 'could not derive the throwaway test public key'

FIXTURE="$TMP_ROOT/fixture.AppImage"
cat > "$FIXTURE" <<'FIXTURE'
#!/bin/sh
printf 'pandatask capture release dry run fixture\n'
FIXTURE

ASSETS="$TMP_ROOT/release-assets"
mkdir -p -- "$ASSETS"
cp -- "$FIXTURE" "$ASSETS/Pandatask-Capture.AppImage"
cp -- "$INSTALLER" "$ASSETS/install-linux.sh"
chmod 700 -- "$ASSETS/install-linux.sh"
cp -- "$TEST_PUBLIC" "$ASSETS/release-public-key.pem"
# The staged test release carries its own throwaway key, so pin that
# key's fingerprint in the staged installer copy, as sync-identity.mjs
# does in the source tree after a real key change.
TEST_PUBLIC_KEY_SHA256=$(openssl pkey -pubin -in "$TEST_PUBLIC" -outform DER 2>/dev/null | sha256sum) || fail 'could not fingerprint the throwaway test public key'
TEST_PUBLIC_KEY_SHA256=${TEST_PUBLIC_KEY_SHA256%% *}
sed -i "s/^readonly RELEASE_PUBLIC_KEY_SHA256=.*/readonly RELEASE_PUBLIC_KEY_SHA256='$TEST_PUBLIC_KEY_SHA256'/" "$ASSETS/install-linux.sh" || fail 'could not pin the throwaway test public key fingerprint in the staged installer'
grep -Fq "readonly RELEASE_PUBLIC_KEY_SHA256='$TEST_PUBLIC_KEY_SHA256'" "$ASSETS/install-linux.sh" || fail 'staged installer does not carry the throwaway test public key fingerprint'

# Fail closed without a signing key, before any signature is produced.
assert_command_fails env -u PANDATASK_RELEASE_SIGNING_KEY \
  bash "$SIGN_SCRIPT" \
  --appimage "$ASSETS/Pandatask-Capture.AppImage" \
  --public-key "$ASSETS/release-public-key.pem" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig"
grep -Fq 'PANDATASK_RELEASE_SIGNING_KEY is not set' "$TMP_ROOT/assert.stderr" || fail 'missing signing key failure did not explain itself'
[[ ! -e $ASSETS/Pandatask-Capture.AppImage.sig ]] || fail 'a signature was produced without a signing key'

# Fail closed when the pinned public key is missing.
assert_command_fails env PANDATASK_RELEASE_SIGNING_KEY="$(cat -- "$TEST_PRIVATE")" \
  bash "$SIGN_SCRIPT" \
  --appimage "$ASSETS/Pandatask-Capture.AppImage" \
  --public-key "$TMP_ROOT/no-such-public-key.pem" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig"
[[ ! -e $ASSETS/Pandatask-Capture.AppImage.sig ]] || fail 'a signature was produced without the pinned public key'

# Fail closed when the signing key does not match the pinned public key.
OTHER_PRIVATE="$TMP_ROOT/other-test-private.pem"
OTHER_PUBLIC="$TMP_ROOT/other-test-public.pem"
openssl genpkey -algorithm ED25519 -out "$OTHER_PRIVATE" >/dev/null 2>&1 || fail 'could not generate the second throwaway test key'
openssl pkey -in "$OTHER_PRIVATE" -pubout -out "$OTHER_PUBLIC" >/dev/null 2>&1 || fail 'could not derive the second throwaway test public key'
assert_command_fails env PANDATASK_RELEASE_SIGNING_KEY="$(cat -- "$TEST_PRIVATE")" \
  bash "$SIGN_SCRIPT" \
  --appimage "$ASSETS/Pandatask-Capture.AppImage" \
  --public-key "$OTHER_PUBLIC" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig"
[[ ! -e $ASSETS/Pandatask-Capture.AppImage.sig ]] || fail 'a signature was produced for a mismatched pinned public key'

# The workflow signing step, with the throwaway test key.
PANDATASK_RELEASE_SIGNING_KEY="$(cat -- "$TEST_PRIVATE")" \
  bash "$SIGN_SCRIPT" \
  --appimage "$ASSETS/Pandatask-Capture.AppImage" \
  --public-key "$ASSETS/release-public-key.pem" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig"
assert_file_exists "$ASSETS/Pandatask-Capture.AppImage.sig"
[[ $(stat -c '%s' -- "$ASSETS/Pandatask-Capture.AppImage.sig") == 64 ]] || fail 'test signature is not 64 bytes'

# SHA256SUMS over the staged assets, by bare filename, as in the workflow.
(
  cd -- "$ASSETS"
  sha256sum Pandatask-Capture.AppImage Pandatask-Capture.AppImage.sig install-linux.sh release-public-key.pem > SHA256SUMS
  sha256sum -c SHA256SUMS >/dev/null
) || fail 'SHA256SUMS verification failed'

# The installer's own check: install from the staged asset directory,
# where install-linux.sh sits beside the pinned test public key.
INSTALL_ROOT="$TMP_ROOT/install root"
"$ASSETS/install-linux.sh" \
  --appimage "$ASSETS/Pandatask-Capture.AppImage" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig" \
  --version 0.0.0-test \
  --root "$INSTALL_ROOT" >/dev/null
INSTALLED="$INSTALL_ROOT/.local/share/$APP_ID/releases/0.0.0-test/Pandatask-Capture.AppImage"
assert_file_exists "$INSTALLED"
cmp -s -- "$ASSETS/Pandatask-Capture.AppImage" "$INSTALLED" || fail 'installer did not install the verified test AppImage bytes'

# Tampered bytes must be rejected by the installer and write nothing.
TAMPERED="$TMP_ROOT/tampered.AppImage"
cp -- "$ASSETS/Pandatask-Capture.AppImage" "$TAMPERED"
printf 'tampered' >> "$TAMPERED"
TAMPER_ROOT="$TMP_ROOT/tampered root"
assert_command_fails "$ASSETS/install-linux.sh" \
  --appimage "$TAMPERED" \
  --signature "$ASSETS/Pandatask-Capture.AppImage.sig" \
  --version 0.0.0-test \
  --root "$TAMPER_ROOT"
[[ ! -e $TAMPER_ROOT ]] || fail 'tampered AppImage created install artifacts'

printf 'Release signing dry run passed (throwaway test key, deleted with its temporary directory).\n'
