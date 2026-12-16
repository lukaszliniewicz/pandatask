#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
INSTALLER="$SCRIPT_DIR/install-linux.sh"
UNINSTALLER="$SCRIPT_DIR/uninstall-linux.sh"
TMP_ROOT=$(mktemp -d "${TMPDIR:-/tmp}/pandatask-install-test.XXXXXXXX")
trap 'rm -rf -- "$TMP_ROOT"' EXIT

# The expected install directory is whatever identity.json declares, so
# this test also passes on a placeholder-identity (public tree) build.
APP_ID=$(sed -n 's/.*"appId"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$SCRIPT_DIR/../identity.json" | head -n 1)
[[ $APP_ID =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || { printf 'test-install-linux: could not read a valid appId from desktop/identity.json\n' >&2; exit 1; }

fail() {
  printf 'test-install-linux: %s\n' "$*" >&2
  exit 1
}

assert_file_exists() {
  [[ -f $1 ]] || fail "expected file to exist: $1"
}

assert_file_absent() {
  [[ ! -e $1 && ! -L $1 ]] || fail "expected path to be absent: $1"
}

hash_file() {
  local output
  output=$(sha256sum -- "$1") || fail "could not hash test fixture: $1"
  local digest=${output%% *}
  printf '%s' "${digest#\\}"
}

assert_install_fails() {
  if "$@" >"$TMP_ROOT/failure.stdout" 2>"$TMP_ROOT/failure.stderr"; then
    fail 'expected installer command to fail'
  fi
}

SOURCE_ONE="$TMP_ROOT/dummy source 'one'.AppImage"
SOURCE_TWO="$TMP_ROOT/dummy source two.AppImage"
cat > "$SOURCE_ONE" <<'FIXTURE_ONE'
#!/bin/sh
printf 'fixture-one\n'
printf 'argc=%s\n' "$#"
printf 'arg=<%s>\n' "$@"
FIXTURE_ONE
cat > "$SOURCE_TWO" <<'FIXTURE_TWO'
#!/bin/sh
printf 'fixture-two\n'
printf 'argc=%s\n' "$#"
printf 'arg=<%s>\n' "$@"
FIXTURE_TWO

# The installer verifies a detached Ed25519 signature against the public
# key pinned next to it. Tests copy the installer into a scratch directory
# with a throwaway test key beside the copy; the repository installer and
# its (future) release key are never touched.
TEST_INSTALLER_DIR="$TMP_ROOT/installer"
mkdir -p -- "$TEST_INSTALLER_DIR"
cp -- "$INSTALLER" "$TEST_INSTALLER_DIR/install-linux.sh"
chmod 700 -- "$TEST_INSTALLER_DIR/install-linux.sh"
openssl genpkey -algorithm ED25519 -out "$TMP_ROOT/test-release-private.pem" >/dev/null 2>&1 || fail 'could not generate the test release key'
openssl pkey -in "$TMP_ROOT/test-release-private.pem" -pubout -out "$TEST_INSTALLER_DIR/release-public-key.pem" >/dev/null 2>&1 || fail 'could not derive the test release public key'
# The installer pins the fingerprint of the key beside it. Point the
# copied installer's fingerprint at the throwaway test key, as
# sync-identity.mjs does after a real key change.
TEST_PUBLIC_KEY_SHA256=$(openssl pkey -pubin -in "$TEST_INSTALLER_DIR/release-public-key.pem" -outform DER 2>/dev/null | sha256sum) || fail 'could not fingerprint the test release public key'
TEST_PUBLIC_KEY_SHA256=${TEST_PUBLIC_KEY_SHA256%% *}
sed -i "s/^readonly RELEASE_PUBLIC_KEY_SHA256=.*/readonly RELEASE_PUBLIC_KEY_SHA256='$TEST_PUBLIC_KEY_SHA256'/" "$TEST_INSTALLER_DIR/install-linux.sh" || fail 'could not pin the test release public key fingerprint in the copied installer'
grep -Fq "readonly RELEASE_PUBLIC_KEY_SHA256='$TEST_PUBLIC_KEY_SHA256'" "$TEST_INSTALLER_DIR/install-linux.sh" || fail 'copied installer does not carry the test release public key fingerprint'
sign_fixture() {
  openssl pkeyutl -sign -inkey "$TMP_ROOT/test-release-private.pem" -rawin -in "$1" -out "$1.sig" >/dev/null 2>&1 || fail "could not sign the test fixture: $1"
}
sign_fixture "$SOURCE_ONE"
sign_fixture "$SOURCE_TWO"
INSTALLER="$TEST_INSTALLER_DIR/install-linux.sh"

LAUNCH_ARG_ONE='argument with spaces'
LAUNCH_ARG_TWO="double\"quote and 'single' quote"

assert_launcher_output() {
  local expected_sentinel=$1
  shift
  local expected actual
  expected=$(printf '%s\nargc=%s\narg=<%s>\narg=<%s>' "$expected_sentinel" "$#" "$1" "$2")
  actual=$("$LAUNCHER" "$@") || fail 'generated launcher could not execute its fixture payload'
  [[ $actual == "$expected" ]] || fail "launcher selected the wrong payload or changed argv: $actual"
}

assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root ''
if "$UNINSTALLER" --root '' >"$TMP_ROOT/empty-root.stdout" 2>"$TMP_ROOT/empty-root.stderr"; then
  fail 'empty uninstall --root unexpectedly succeeded'
fi

WRONG_ROOT="$TMP_ROOT/tampered signature root"
SOURCE_TAMPERED="$TMP_ROOT/dummy source tampered.AppImage"
cp -- "$SOURCE_ONE" "$SOURCE_TAMPERED"
printf 'tampered' >> "$SOURCE_TAMPERED"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_TAMPERED" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$WRONG_ROOT"
[[ ! -e $WRONG_ROOT ]] || fail 'tampered AppImage created alternate-root artifacts'
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$TMP_ROOT/missing.sig" --version 1.0 --root "$WRONG_ROOT"
[[ ! -e $WRONG_ROOT ]] || fail 'missing signature created alternate-root artifacts'

NO_KEY_DIR="$TMP_ROOT/installer without pinned key"
mkdir -p -- "$NO_KEY_DIR"
cp -- "$TEST_INSTALLER_DIR/install-linux.sh" "$NO_KEY_DIR/install-linux.sh"
chmod 700 -- "$NO_KEY_DIR/install-linux.sh"
assert_install_fails "$NO_KEY_DIR/install-linux.sh" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$WRONG_ROOT"
[[ ! -e $WRONG_ROOT ]] || fail 'installer without a pinned release key created artifacts'

# A substituted bundle fails at the fingerprint check even when the
# AppImage is validly signed by the substituted adjacent key: the
# installer's pinned fingerprint is for the throwaway test key above.
ATTACKER_DIR="$TMP_ROOT/installer with substituted key"
mkdir -p -- "$ATTACKER_DIR"
cp -- "$TEST_INSTALLER_DIR/install-linux.sh" "$ATTACKER_DIR/install-linux.sh"
chmod 700 -- "$ATTACKER_DIR/install-linux.sh"
openssl genpkey -algorithm ED25519 -out "$TMP_ROOT/attacker-private.pem" >/dev/null 2>&1 || fail 'could not generate the substituted test key'
openssl pkey -in "$TMP_ROOT/attacker-private.pem" -pubout -out "$ATTACKER_DIR/release-public-key.pem" >/dev/null 2>&1 || fail 'could not derive the substituted test public key'
openssl pkeyutl -sign -inkey "$TMP_ROOT/attacker-private.pem" -rawin -in "$SOURCE_ONE" -out "$SOURCE_ONE.attacker.sig" >/dev/null 2>&1 || fail 'could not sign the fixture with the substituted test key'
assert_install_fails "$ATTACKER_DIR/install-linux.sh" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.attacker.sig" --version 1.0 --root "$WRONG_ROOT"
[[ ! -e $WRONG_ROOT ]] || fail 'installer with a substituted release key created artifacts'
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version '..' --root "$TMP_ROOT/unsafe version root"
[[ ! -e "$TMP_ROOT/unsafe version root" ]] || fail 'unsafe version created alternate-root artifacts'

LINKED_ROOT="$TMP_ROOT/root with internal symlink"
LINK_TARGET="$TMP_ROOT/external symlink target"
mkdir -p -- "$LINKED_ROOT" "$LINK_TARGET"
ln -s -- "$LINK_TARGET" "$LINKED_ROOT/.local"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$LINKED_ROOT"
[[ ! -e "$LINK_TARGET/share" ]] || fail 'installer wrote outside --root through a nested symlink'

SOURCE_LINK="$TMP_ROOT/source symlink.AppImage"
ln -s -- "$SOURCE_ONE" "$SOURCE_LINK"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_LINK" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$TMP_ROOT/symlink root"
[[ ! -e "$TMP_ROOT/symlink root" ]] || fail 'symlink input created alternate-root artifacts'

ROOT="$TMP_ROOT/install root with space and 'single' and \"quote\""
OUTSIDE_DATA="$TMP_ROOT/outside data"
OUTSIDE_CONFIG="$TMP_ROOT/outside config"
OUTSIDE_BIN="$TMP_ROOT/outside bin"
env XDG_DATA_HOME="$OUTSIDE_DATA" XDG_CONFIG_HOME="$OUTSIDE_CONFIG" XDG_BIN_HOME="$OUTSIDE_BIN" \
  "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$ROOT"

DATA_HOME="$ROOT/.local/share"
APP_DATA="$DATA_HOME/$APP_ID"
RELEASE_ONE="$APP_DATA/releases/1.0/Pandatask-Capture.AppImage"
LAUNCHER="$ROOT/.local/bin/pandatask-capture"
DESKTOP="$DATA_HOME/applications/$APP_ID.desktop"
AUTOSTART="$ROOT/.config/autostart/$APP_ID.desktop"
CURRENT="$APP_DATA/current"
MANIFEST="$APP_DATA/install.manifest"

assert_file_exists "$RELEASE_ONE"
assert_file_exists "$LAUNCHER"
assert_file_exists "$DESKTOP"
assert_file_exists "$AUTOSTART"
assert_file_exists "$MANIFEST"
cmp -s -- "$SOURCE_ONE" "$RELEASE_ONE" || fail 'installed release bytes differ from the input'
[[ $(stat -c '%a' -- "$RELEASE_ONE") == 700 ]] || fail 'AppImage mode is not 700'
[[ $(readlink -- "$CURRENT") == "$RELEASE_ONE" ]] || fail 'current symlink does not select the requested version'
grep -Fq -- '--autostart' "$AUTOSTART" || fail 'autostart entry does not pass --autostart'
grep -Fq -- 'Hidden=false' "$AUTOSTART" || fail 'autostart entry does not request visible startup'
grep -Fq -- '\"quote\"' "$DESKTOP" || fail 'desktop entry did not escape quotes in its executable path'
grep -Fq -- "'\\''" "$LAUNCHER" || fail 'launcher did not shell-quote a single quote in its path'
bash -n "$LAUNCHER" || fail 'generated launcher is not valid shell'
assert_launcher_output fixture-one "$LAUNCH_ARG_ONE" "$LAUNCH_ARG_TWO"
if command -v desktop-file-validate >/dev/null 2>&1; then
  desktop-file-validate "$DESKTOP" "$AUTOSTART" || fail 'generated desktop entry is invalid'
fi
[[ ! -e $OUTSIDE_DATA && ! -e $OUTSIDE_CONFIG && ! -e $OUTSIDE_BIN ]] || fail '--root wrote through XDG variables outside its prefix'

MANIFEST_HASH=$(hash_file "$MANIFEST")
"$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$ROOT" >/dev/null
[[ $(hash_file "$MANIFEST") == "$MANIFEST_HASH" ]] || fail 'same-version install was not idempotent'
mapfile -t release_dirs < <(find "$APP_DATA/releases" -mindepth 1 -maxdepth 1 -type d -print)
[[ ${#release_dirs[@]} == 1 ]] || fail 'idempotent install created another release directory'
LOCK_FILE="$APP_DATA/.install.lock"
[[ -f $LOCK_FILE && ! -L $LOCK_FILE && $(stat -c '%a' -- "$LOCK_FILE") == 600 ]] || fail 'install lock is missing or not mode 600'
printf 'lock content must not be truncated\n' > "$LOCK_FILE"
LOCK_READY="$TMP_ROOT/held lock ready"
(
  exec {held_lock_fd}>>"$LOCK_FILE"
  flock -n "$held_lock_fd" || exit 1
  printf 'ready\n' > "$LOCK_READY"
  sleep 2
) &
held_lock_pid=$!
for ((attempt = 0; attempt < 40; attempt += 1)); do
  [[ -f $LOCK_READY ]] && break
  sleep 0.05
done
[[ -f $LOCK_READY ]] || fail 'could not acquire test lock in the holder process'
assert_install_fails "$INSTALLER" --appimage "$SOURCE_TWO" --signature "$SOURCE_TWO.sig" --version 3.0 --root "$ROOT"
if "$UNINSTALLER" --root "$ROOT" >"$TMP_ROOT/locked-uninstall.stdout" 2>"$TMP_ROOT/locked-uninstall.stderr"; then
  fail 'uninstall proceeded while another process held the install lock'
fi
wait "$held_lock_pid"
[[ $(cat -- "$LOCK_FILE") == 'lock content must not be truncated' ]] || fail 'installer truncated the append-only lock file'
[[ $(readlink -- "$CURRENT") == "$RELEASE_ONE" ]] || fail 'locked operations changed the current release'
assert_file_exists "$LAUNCHER"

CURRENT_BEFORE_CONFLICT=$(readlink -- "$CURRENT")
assert_install_fails "$INSTALLER" --appimage "$SOURCE_TWO" --signature "$SOURCE_TWO.sig" --version 1.0 --root "$ROOT"
cmp -s -- "$SOURCE_ONE" "$RELEASE_ONE" || fail 'conflicting version replaced the existing release'
[[ $(readlink -- "$CURRENT") == "$CURRENT_BEFORE_CONFLICT" ]] || fail 'conflicting version changed the current release'

"$INSTALLER" --appimage "$SOURCE_TWO" --signature "$SOURCE_TWO.sig" --version 2.0 --no-autostart --root "$ROOT"
RELEASE_TWO="$APP_DATA/releases/2.0/Pandatask-Capture.AppImage"
assert_file_exists "$RELEASE_TWO"
assert_file_exists "$RELEASE_ONE"
assert_file_absent "$AUTOSTART"
[[ $(readlink -- "$CURRENT") == "$RELEASE_TWO" ]] || fail 'new version was not selected as current'
assert_launcher_output fixture-two "$LAUNCH_ARG_ONE" "$LAUNCH_ARG_TWO"

"$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --no-autostart --root "$ROOT" >/dev/null
[[ $(readlink -- "$CURRENT") == "$RELEASE_ONE" ]] || fail 'rollback did not select the prior release'
assert_launcher_output fixture-one "$LAUNCH_ARG_ONE" "$LAUNCH_ARG_TWO"

PREFERENCES="$APP_DATA/preferences.json"
VAULT_KEEP="$APP_DATA/vault/keep"
SPOOL_KEEP="$APP_DATA/spool/keep"
mkdir -p -- "${VAULT_KEEP%/*}" "${SPOOL_KEEP%/*}"
printf '{"launchVisible":true}\n' > "$PREFERENCES"
printf 'vault fixture\n' > "$VAULT_KEEP"
printf 'spool fixture\n' > "$SPOOL_KEEP"
"$UNINSTALLER" --root "$ROOT"
assert_file_absent "$LAUNCHER"
assert_file_absent "$DESKTOP"
assert_file_absent "$AUTOSTART"
assert_file_absent "$CURRENT"
assert_file_absent "$MANIFEST"
assert_file_exists "$RELEASE_ONE"
assert_file_exists "$RELEASE_TWO"
assert_file_exists "$PREFERENCES"
assert_file_exists "$VAULT_KEEP"
assert_file_exists "$SPOOL_KEEP"

UNOWNED_ROOT="$TMP_ROOT/unowned desktop root"
UNOWNED_DESKTOP="$UNOWNED_ROOT/.local/share/applications/$APP_ID.desktop"
mkdir -p -- "${UNOWNED_DESKTOP%/*}"
printf 'unrelated user desktop entry\n' > "$UNOWNED_DESKTOP"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$UNOWNED_ROOT"
[[ $(cat -- "$UNOWNED_DESKTOP") == 'unrelated user desktop entry' ]] || fail 'installer modified an unrelated desktop entry'
[[ ! -e "$UNOWNED_ROOT/.local/share/$APP_ID/releases/1.0/Pandatask-Capture.AppImage" ]] || fail 'unowned desktop conflict still published a release'

NO_AUTO_ROOT="$TMP_ROOT/no autostart root"
"$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --no-autostart --root "$NO_AUTO_ROOT" >/dev/null
NO_AUTO_DATA="$NO_AUTO_ROOT/.local/share"
NO_AUTO_APP="$NO_AUTO_DATA/$APP_ID"
NO_AUTO_ENTRY="$NO_AUTO_ROOT/.config/autostart/$APP_ID.desktop"
assert_file_absent "$NO_AUTO_ENTRY"
grep -Fxq -- 'autostart_sha256=-' "$NO_AUTO_APP/install.manifest" || fail 'no-autostart manifest did not record absence'
"$UNINSTALLER" --root "$NO_AUTO_ROOT" >/dev/null
assert_file_exists "$NO_AUTO_APP/releases/1.0/Pandatask-Capture.AppImage"

AUTOSTART_ROOT="$TMP_ROOT/autostart uninstall root"
"$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$AUTOSTART_ROOT" >/dev/null
AUTOSTART_ENTRY="$AUTOSTART_ROOT/.config/autostart/$APP_ID.desktop"
assert_file_exists "$AUTOSTART_ENTRY"
"$UNINSTALLER" --root "$AUTOSTART_ROOT" >/dev/null
assert_file_absent "$AUTOSTART_ENTRY"
assert_file_exists "$AUTOSTART_ROOT/.local/share/$APP_ID/releases/1.0/Pandatask-Capture.AppImage"

XDG_HOME="$TMP_ROOT/xdg test home"
XDG_DATA="$TMP_ROOT/xdg test data"
XDG_CONFIG_OLD="$TMP_ROOT/xdg old config"
XDG_BIN_OLD="$TMP_ROOT/xdg old bin"
XDG_CONFIG_NEW="$TMP_ROOT/xdg new config"
XDG_BIN_NEW="$TMP_ROOT/xdg new bin"
env HOME="$XDG_HOME" XDG_DATA_HOME="$XDG_DATA" XDG_CONFIG_HOME="$XDG_CONFIG_OLD" XDG_BIN_HOME="$XDG_BIN_OLD" \
  "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 >/dev/null
assert_file_exists "$XDG_BIN_OLD/pandatask-capture"
assert_file_exists "$XDG_CONFIG_OLD/autostart/$APP_ID.desktop"
env HOME="$XDG_HOME" XDG_DATA_HOME="$XDG_DATA" XDG_CONFIG_HOME="$XDG_CONFIG_NEW" XDG_BIN_HOME="$XDG_BIN_NEW" \
  "$UNINSTALLER" >/dev/null
assert_file_absent "$XDG_BIN_OLD/pandatask-capture"
assert_file_absent "$XDG_CONFIG_OLD/autostart/$APP_ID.desktop"
assert_file_absent "$XDG_BIN_NEW/pandatask-capture"
assert_file_exists "$XDG_DATA/$APP_ID/releases/1.0/Pandatask-Capture.AppImage"

MODIFIED_ROOT="$TMP_ROOT/modified managed file root"
"$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$MODIFIED_ROOT" >/dev/null
MODIFIED_LAUNCHER="$MODIFIED_ROOT/.local/bin/pandatask-capture"
MODIFIED_BACKUP="$TMP_ROOT/modified launcher expected bytes"
printf 'local user change\n' >> "$MODIFIED_LAUNCHER"
cp -- "$MODIFIED_LAUNCHER" "$MODIFIED_BACKUP"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_TWO" --signature "$SOURCE_TWO.sig" --version 2.0 --root "$MODIFIED_ROOT"
cmp -s -- "$MODIFIED_BACKUP" "$MODIFIED_LAUNCHER" || fail 'installer overwrote a modified managed launcher'
assert_file_absent "$MODIFIED_ROOT/.local/share/$APP_ID/releases/2.0/Pandatask-Capture.AppImage"
if "$UNINSTALLER" --root "$MODIFIED_ROOT" >"$TMP_ROOT/modified-uninstall.stdout" 2>"$TMP_ROOT/modified-uninstall.stderr"; then
  fail 'uninstall unexpectedly removed an edited launcher without reporting it'
fi
cmp -s -- "$MODIFIED_BACKUP" "$MODIFIED_LAUNCHER" || fail 'uninstall removed a modified managed launcher'
assert_file_exists "$MODIFIED_ROOT/.local/share/$APP_ID/install.manifest"

LOCK_SYMLINK_ROOT="$TMP_ROOT/symlink lock root"
LOCK_SYMLINK_APP="$LOCK_SYMLINK_ROOT/.local/share/$APP_ID"
LOCK_EXTERNAL="$TMP_ROOT/external lock target"
mkdir -p -- "$LOCK_SYMLINK_APP" "$LOCK_EXTERNAL"
printf 'external lock target\n' > "$LOCK_EXTERNAL/keep"
ln -s -- "$LOCK_EXTERNAL/keep" "$LOCK_SYMLINK_APP/.install.lock"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$LOCK_SYMLINK_ROOT"
if "$UNINSTALLER" --root "$LOCK_SYMLINK_ROOT" >"$TMP_ROOT/symlink-lock-uninstall.stdout" 2>"$TMP_ROOT/symlink-lock-uninstall.stderr"; then
  fail 'uninstall accepted a symlink lock file'
fi
[[ $(cat -- "$LOCK_EXTERNAL/keep") == 'external lock target' ]] || fail 'symlink lock handling modified its target'

LOCK_DIRECTORY_ROOT="$TMP_ROOT/nonregular lock root"
LOCK_DIRECTORY_APP="$LOCK_DIRECTORY_ROOT/.local/share/$APP_ID"
mkdir -p -- "$LOCK_DIRECTORY_APP/.install.lock"
assert_install_fails "$INSTALLER" --appimage "$SOURCE_ONE" --signature "$SOURCE_ONE.sig" --version 1.0 --root "$LOCK_DIRECTORY_ROOT"
if "$UNINSTALLER" --root "$LOCK_DIRECTORY_ROOT" >"$TMP_ROOT/nonregular-lock-uninstall.stdout" 2>"$TMP_ROOT/nonregular-lock-uninstall.stderr"; then
  fail 'uninstall accepted a non-regular lock path'
fi

printf 'Linux installer tests passed.\n'
