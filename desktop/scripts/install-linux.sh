#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

readonly APP_ID='invalid.example.pandatask.capture'
readonly APP_NAME='Pandatask Capture'
# SHA-256 of the DER form of the pinned release public key
# (scripts/release-public-key.pem). sync-identity.mjs keeps this in step
# with that key; the installer refuses a different adjacent key.
readonly RELEASE_PUBLIC_KEY_SHA256='ce6fe3c621968b936815acc7cddae86faf19ee7979dfdb5dc9324a5ab75d92da'
readonly IMAGE_NAME='Pandatask-Capture.AppImage'
readonly DESKTOP_NAME='invalid.example.pandatask.capture.desktop'
readonly MANIFEST_FORMAT='pandatask-capture-install-v1'
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P) || exit 1

fail() {
  printf 'install-linux: %s\n' "$*" >&2
  exit 1
}

usage() {
  cat >&2 <<'USAGE'
Usage: install-linux.sh --appimage ABSOLUTE_PATH --signature ABSOLUTE_PATH --version VERSION [--no-autostart] [--root ABSOLUTE_PATH]
USAGE
  exit 2
}

has_control() {
  [[ $1 =~ [[:cntrl:]] ]]
}

require_clean_path() {
  local label=$1
  local path=$2
  [[ $path == /* ]] || fail "$label must be an absolute path"
  ! has_control "$path" || fail "$label cannot contain control characters"
}

sha256_file() {
  local output
  output=$(sha256sum -- "$1") || return 1
  local digest=${output%% *}
  printf '%s' "${digest#\\}"
}

encode_path() {
  printf '%s' "$1" | base64 | tr -d '\n'
}

decode_path() {
  printf '%s' "$1" | base64 --decode
}

shell_single_quote() {
  local value=$1
  value=${value//\'/\'\\\'\'}
  printf "'%s'" "$value"
}

desktop_quote() {
  local value=$1
  value=${value//\\/\\\\}
  value=${value//\"/\\\"}
  value=${value//%/%%}
  printf '"%s"' "$value"
}

ensure_root_directory() {
  local target=$1
  local relative component current
  [[ $target == "$INSTALL_ROOT"/* ]] || fail "internal path escaped the alternate install root"
  relative=${target#"$INSTALL_ROOT"/}
  current=$INSTALL_ROOT
  local -a components=()
  IFS='/' read -r -a components <<< "$relative"
  for component in "${components[@]}"; do
    [[ -n $component && $component != . && $component != .. ]] || fail "unsafe internal install path"
    current="$current/$component"
    if [[ -L $current ]]; then
      fail "refusing a symlink inside the alternate install root: $current"
    elif [[ -e $current ]]; then
      [[ -d $current ]] || fail "install path is not a directory: $current"
    else
      mkdir -m 700 -- "$current" || fail "could not create install directory: $current"
    fi
  done
}

ensure_directory() {
  local target=$1
  if ((ROOT_PROVIDED)); then
    ensure_root_directory "$target"
  else
    mkdir -p -- "$target" || fail "could not create install directory: $target"
  fi
}

canonical_directory() {
  (cd -- "$1" && pwd -P)
}

flush_path() {
  if command -v sync >/dev/null 2>&1; then
    sync -f -- "$1" >/dev/null 2>&1 || true
  fi
}

atomic_replace_file() {
  local source=$1
  local destination=$2
  local mode=$3
  local parent=${destination%/*}
  local base=${destination##*/}
  local temporary
  temporary=$(mktemp "$parent/.${base}.tmp.XXXXXXXX") || return 1
  if ! cp -- "$source" "$temporary" || ! chmod "$mode" -- "$temporary"; then
    rm -f -- "$temporary"
    return 1
  fi
  flush_path "$temporary"
  if ! mv -f -- "$temporary" "$destination"; then
    rm -f -- "$temporary"
    return 1
  fi
  flush_path "$parent"
}

atomic_restore_file() {
  local backup=$1
  local destination=$2
  local parent=${destination%/*}
  local base=${destination##*/}
  local temporary
  temporary=$(mktemp "$parent/.${base}.restore.XXXXXXXX") || return 1
  if ! cp -p -- "$backup" "$temporary"; then
    rm -f -- "$temporary"
    return 1
  fi
  flush_path "$temporary"
  if ! mv -f -- "$temporary" "$destination"; then
    rm -f -- "$temporary"
    return 1
  fi
  flush_path "$parent"
}

atomic_replace_link() {
  local target=$1
  local destination=$2
  local parent=${destination%/*}
  local base=${destination##*/}
  local temporary="$parent/.${base}.link.$$.$RANDOM"
  ln -s -- "$target" "$temporary" || return 1
  flush_path "$parent"
  if ! mv -Tf -- "$temporary" "$destination"; then
    rm -f -- "$temporary"
    return 1
  fi
  flush_path "$parent"
}

acquire_install_lock() {
  local lock_file=$1
  command -v flock >/dev/null 2>&1 || fail 'flock is required'
  if [[ -e $lock_file || -L $lock_file ]]; then
    [[ -f $lock_file && ! -L $lock_file ]] || fail 'refusing a non-regular or symlink install lock'
  fi
  exec {LOCK_FD}>>"$lock_file" || fail 'could not open the install lock'
  [[ -f $lock_file && ! -L $lock_file ]] || fail 'refusing a non-regular or symlink install lock'
  chmod 600 -- "$lock_file" || fail 'could not secure the install lock'
  flock -n "$LOCK_FD" || fail 'another install or uninstall is in progress'
}

declare -A PRIOR=()
load_manifest() {
  local file=$1
  local line key value
  local -a required=(format app_id install_root_b64 data_home_b64 config_home_b64 bin_home_b64 app_dir_b64 launcher_path_b64 desktop_path_b64 autostart_path_b64 current_path_b64 current_target_b64 release_file_b64 release_sha256 launcher_sha256 desktop_sha256 autostart_sha256)
  [[ -f $file && ! -L $file ]] || fail "install manifest is not a regular file"
  PRIOR=()
  while IFS= read -r line || [[ -n $line ]]; do
    [[ $line == *=* ]] || fail "install manifest is malformed"
    key=${line%%=*}
    value=${line#*=}
    case "$key" in
      format|app_id|install_root_b64|data_home_b64|config_home_b64|bin_home_b64|app_dir_b64|launcher_path_b64|desktop_path_b64|autostart_path_b64|current_path_b64|current_target_b64|release_file_b64|release_sha256|launcher_sha256|desktop_sha256|autostart_sha256) ;;
      *) fail "install manifest contains an unsupported field" ;;
    esac
    [[ -z ${PRIOR[$key]+x} ]] || fail "install manifest contains a duplicate field"
    PRIOR[$key]=$value
  done < "$file"
  for key in "${required[@]}"; do
    [[ -n ${PRIOR[$key]+x} ]] || fail "install manifest is incomplete"
  done
  [[ ${PRIOR[format]} == "$MANIFEST_FORMAT" && ${PRIOR[app_id]} == "$APP_ID" ]] || fail "install manifest belongs to a different application"
}

validate_prior_manifest() {
  local recorded_root recorded_data recorded_config recorded_bin recorded_app recorded_launcher recorded_desktop recorded_autostart recorded_current recorded_target recorded_release relative version
  recorded_root=$(decode_path "${PRIOR[install_root_b64]}") || fail "install manifest paths are malformed"
  recorded_data=$(decode_path "${PRIOR[data_home_b64]}") || fail "install manifest paths are malformed"
  recorded_config=$(decode_path "${PRIOR[config_home_b64]}") || fail "install manifest paths are malformed"
  recorded_bin=$(decode_path "${PRIOR[bin_home_b64]}") || fail "install manifest paths are malformed"
  recorded_app=$(decode_path "${PRIOR[app_dir_b64]}") || fail "install manifest paths are malformed"
  recorded_launcher=$(decode_path "${PRIOR[launcher_path_b64]}") || fail "install manifest paths are malformed"
  recorded_desktop=$(decode_path "${PRIOR[desktop_path_b64]}") || fail "install manifest paths are malformed"
  recorded_autostart=$(decode_path "${PRIOR[autostart_path_b64]}") || fail "install manifest paths are malformed"
  recorded_current=$(decode_path "${PRIOR[current_path_b64]}") || fail "install manifest paths are malformed"
  recorded_target=$(decode_path "${PRIOR[current_target_b64]}") || fail "install manifest paths are malformed"
  recorded_release=$(decode_path "${PRIOR[release_file_b64]}") || fail "install manifest paths are malformed"
  [[ $recorded_root == "$INSTALL_ROOT" && $recorded_data == "$DATA_HOME" && $recorded_config == "$CONFIG_HOME" && $recorded_bin == "$BIN_HOME" && $recorded_app == "$APP_DATA_DIR" && $recorded_launcher == "$LAUNCHER" && $recorded_desktop == "$DESKTOP_FILE" && $recorded_autostart == "$AUTOSTART_FILE" && $recorded_current == "$CURRENT_LINK" ]] || fail "install paths differ from the recorded installation"
  [[ $recorded_target == "$APP_DATA_DIR/releases/"* && $recorded_release == "$recorded_target" ]] || fail "install manifest contains an unexpected release path"
  relative=${recorded_target#"$APP_DATA_DIR/releases/"}
  version=${relative%"/$IMAGE_NAME"}
  [[ $relative == "$version/$IMAGE_NAME" && $version =~ ^[A-Za-z0-9._-]{1,64}$ && $version != . && $version != .. ]] || fail "install manifest release version is malformed"
  [[ ${PRIOR[release_sha256]} =~ ^[0-9a-f]{64}$ && ${PRIOR[launcher_sha256]} =~ ^[0-9a-f]{64}$ && ${PRIOR[desktop_sha256]} =~ ^[0-9a-f]{64}$ ]] || fail "install manifest hashes are malformed"
  [[ ${PRIOR[autostart_sha256]} == - || ${PRIOR[autostart_sha256]} =~ ^[0-9a-f]{64}$ ]] || fail "install manifest autostart hash is malformed"
}

check_owned_regular_file() {
  local path=$1
  local hash_field=$2
  local recorded=${PRIOR[$hash_field]:--}
  if [[ -e $path || -L $path ]]; then
    [[ $HAVE_PRIOR == 1 && $recorded != - ]] || fail "refusing to replace an unowned file: $path"
    [[ -f $path && ! -L $path ]] || fail "refusing to replace a non-regular managed path: $path"
    [[ $(sha256_file "$path") == "$recorded" ]] || fail "refusing to replace a modified managed file: $path"
  fi
}

rollback() {
  set +e
  printf 'install-linux: installation failed; restoring the previous managed paths\n' >&2
  if ((OLD_LAUNCHER_PRESENT)); then
    atomic_restore_file "$STAGE_DIR/old-launcher" "$LAUNCHER"
  elif [[ -f $LAUNCHER && ! -L $LAUNCHER ]] && [[ $(sha256_file "$LAUNCHER") == "$NEW_LAUNCHER_SHA" ]]; then
    rm -f -- "$LAUNCHER"
  fi
  if ((OLD_DESKTOP_PRESENT)); then
    atomic_restore_file "$STAGE_DIR/old-desktop" "$DESKTOP_FILE"
  elif [[ -f $DESKTOP_FILE && ! -L $DESKTOP_FILE ]] && [[ $(sha256_file "$DESKTOP_FILE") == "$NEW_DESKTOP_SHA" ]]; then
    rm -f -- "$DESKTOP_FILE"
  fi
  if ((OLD_AUTOSTART_PRESENT)); then
    atomic_restore_file "$STAGE_DIR/old-autostart" "$AUTOSTART_FILE"
  elif [[ -f $AUTOSTART_FILE && ! -L $AUTOSTART_FILE ]] && [[ $(sha256_file "$AUTOSTART_FILE") == "$NEW_AUTOSTART_SHA" ]]; then
    rm -f -- "$AUTOSTART_FILE"
  fi
  if ((OLD_CURRENT_PRESENT)); then
    atomic_replace_link "$OLD_CURRENT_TARGET" "$CURRENT_LINK"
  elif [[ -L $CURRENT_LINK ]] && [[ $(readlink -- "$CURRENT_LINK") == "$NEW_CURRENT_TARGET" ]]; then
    rm -f -- "$CURRENT_LINK"
  fi
  if ((OLD_MANIFEST_PRESENT)); then
    atomic_restore_file "$STAGE_DIR/old-manifest" "$MANIFEST"
  elif [[ -f $MANIFEST && ! -L $MANIFEST ]] && [[ $(sha256_file "$MANIFEST") == "$NEW_MANIFEST_SHA" ]]; then
    rm -f -- "$MANIFEST"
  fi
}

cleanup() {
  local status=$?
  trap - EXIT
  if ((status != 0 && ROLLBACK_ACTIVE)); then
    rollback
  fi
  if [[ -n $STAGE_DIR && -d $STAGE_DIR ]]; then
    rm -rf -- "$STAGE_DIR"
  fi
  exit "$status"
}

ROLLBACK_ACTIVE=0
STAGE_DIR=''
trap cleanup EXIT

APPIMAGE=''
SIGNATURE=''
VERSION=''
ROOT_ARGUMENT=''
ROOT_PROVIDED=0
AUTOSTART=1
while (($#)); do
  case $1 in
    --appimage)
      (($# >= 2)) || usage
      [[ -z $APPIMAGE ]] || usage
      APPIMAGE=$2
      shift 2
      ;;
    --signature)
      (($# >= 2)) || usage
      [[ -z $SIGNATURE ]] || usage
      SIGNATURE=$2
      shift 2
      ;;
    --version)
      (($# >= 2)) || usage
      [[ -z $VERSION ]] || usage
      VERSION=$2
      shift 2
      ;;
    --no-autostart)
      AUTOSTART=0
      shift
      ;;
    --root)
      (($# >= 2)) || usage
      ((ROOT_PROVIDED == 0)) || usage
      ROOT_PROVIDED=1
      ROOT_ARGUMENT=$2
      shift 2
      ;;
    --help|-h)
      usage
      ;;
    *) usage ;;
  esac
done

[[ -n $APPIMAGE && -n $SIGNATURE && -n $VERSION ]] || usage
if ((ROOT_PROVIDED)); then
  [[ -n $ROOT_ARGUMENT ]] || fail '--root must not be empty'
fi
require_clean_path '--appimage' "$APPIMAGE"
[[ ! -L $APPIMAGE && -f $APPIMAGE ]] || fail '--appimage must be an absolute regular file, not a symlink'
require_clean_path '--signature' "$SIGNATURE"
[[ ! -L $SIGNATURE && -f $SIGNATURE ]] || fail '--signature must be an absolute regular file, not a symlink'
[[ $(stat -c '%s' -- "$SIGNATURE") == 64 ]] || fail '--signature must be a 64-byte Ed25519 signature'
[[ $VERSION =~ ^[A-Za-z0-9._-]{1,64}$ && $VERSION != . && $VERSION != .. ]] || fail '--version must be 1 to 64 safe characters'
if ((ROOT_PROVIDED)); then
  require_clean_path '--root' "$ROOT_ARGUMENT"
fi
command -v sha256sum >/dev/null || fail 'sha256sum is required'
command -v base64 >/dev/null || fail 'base64 is required'
command -v openssl >/dev/null || fail 'openssl is required'

RELEASE_PUBLIC_KEY="$SCRIPT_DIR/release-public-key.pem"
[[ -f $RELEASE_PUBLIC_KEY && ! -L $RELEASE_PUBLIC_KEY ]] || fail 'the pinned release public key is missing next to the installer'
RELEASE_PUBLIC_KEY_FINGERPRINT=$(openssl pkey -pubin -in "$RELEASE_PUBLIC_KEY" -outform DER 2>/dev/null | sha256sum) || fail 'could not read the pinned release public key next to the installer'
RELEASE_PUBLIC_KEY_FINGERPRINT=${RELEASE_PUBLIC_KEY_FINGERPRINT%% *}
[[ $RELEASE_PUBLIC_KEY_FINGERPRINT == "$RELEASE_PUBLIC_KEY_SHA256" ]] || fail 'the release public key next to the installer does not match the fingerprint pinned in the installer; take install-linux.sh and release-public-key.pem from the tagged source tree'
if ! openssl pkeyutl -verify -pubin -inkey "$RELEASE_PUBLIC_KEY" -rawin -in "$APPIMAGE" -sigfile "$SIGNATURE" >/dev/null 2>&1; then
  fail 'AppImage signature verification failed'
fi

SOURCE_SHA=$(sha256_file "$APPIMAGE") || fail 'could not hash the AppImage input'

if ((ROOT_PROVIDED)); then
  if [[ -e $ROOT_ARGUMENT || -L $ROOT_ARGUMENT ]]; then
    [[ -d $ROOT_ARGUMENT && ! -L $ROOT_ARGUMENT ]] || fail '--root must be a real directory, not a symlink'
  else
    mkdir -p -- "$ROOT_ARGUMENT" || fail 'could not create --root'
  fi
  INSTALL_ROOT=$(canonical_directory "$ROOT_ARGUMENT") || fail 'could not resolve --root'
  DATA_HOME="$INSTALL_ROOT/.local/share"
  CONFIG_HOME="$INSTALL_ROOT/.config"
  BIN_HOME="$INSTALL_ROOT/.local/bin"
else
  INSTALL_ROOT=''
  user_home=${HOME:-}
  [[ -n $user_home && $user_home == /* ]] || fail 'HOME must be an absolute path'
  ! has_control "$user_home" || fail 'HOME cannot contain control characters'
  DATA_HOME=${XDG_DATA_HOME:-$user_home/.local/share}
  CONFIG_HOME=${XDG_CONFIG_HOME:-$user_home/.config}
  BIN_HOME=${XDG_BIN_HOME:-$user_home/.local/bin}
  require_clean_path 'XDG_DATA_HOME' "$DATA_HOME"
  require_clean_path 'XDG_CONFIG_HOME' "$CONFIG_HOME"
  require_clean_path 'XDG_BIN_HOME' "$BIN_HOME"
fi

ensure_directory "$DATA_HOME"
ensure_directory "$CONFIG_HOME"
ensure_directory "$BIN_HOME"
if ((ROOT_PROVIDED)); then
  DATA_HOME=$(canonical_directory "$DATA_HOME") || fail 'could not resolve data directory'
  CONFIG_HOME=$(canonical_directory "$CONFIG_HOME") || fail 'could not resolve config directory'
  BIN_HOME=$(canonical_directory "$BIN_HOME") || fail 'could not resolve bin directory'
else
  DATA_HOME=$(canonical_directory "$DATA_HOME") || fail 'could not resolve data directory'
  CONFIG_HOME=$(canonical_directory "$CONFIG_HOME") || fail 'could not resolve config directory'
  BIN_HOME=$(canonical_directory "$BIN_HOME") || fail 'could not resolve bin directory'
fi

APP_DATA_DIR="$DATA_HOME/$APP_ID"
RELEASES_DIR="$APP_DATA_DIR/releases"
APPLICATIONS_DIR="$DATA_HOME/applications"
AUTOSTART_DIR="$CONFIG_HOME/autostart"
LAUNCHER="$BIN_HOME/pandatask-capture"
DESKTOP_FILE="$APPLICATIONS_DIR/$DESKTOP_NAME"
AUTOSTART_FILE="$AUTOSTART_DIR/$DESKTOP_NAME"
CURRENT_LINK="$APP_DATA_DIR/current"
MANIFEST="$APP_DATA_DIR/install.manifest"
RELEASE_DIR="$RELEASES_DIR/$VERSION"
RELEASE_FILE="$RELEASE_DIR/$IMAGE_NAME"

ensure_directory "$APP_DATA_DIR"
[[ ! -L $APP_DATA_DIR && -d $APP_DATA_DIR ]] || fail 'application data path is not a real directory'
LOCK_FD=''
acquire_install_lock "$APP_DATA_DIR/.install.lock"
ensure_directory "$RELEASES_DIR"
ensure_directory "$APPLICATIONS_DIR"
ensure_directory "$AUTOSTART_DIR"

HAVE_PRIOR=0
OLD_MANIFEST_PRESENT=0
if [[ -e $MANIFEST || -L $MANIFEST ]]; then
  [[ -f $MANIFEST && ! -L $MANIFEST ]] || fail 'refusing to replace an unowned install manifest path'
  load_manifest "$MANIFEST"
  validate_prior_manifest
  HAVE_PRIOR=1
  OLD_MANIFEST_PRESENT=1
fi

check_owned_regular_file "$LAUNCHER" launcher_sha256
check_owned_regular_file "$DESKTOP_FILE" desktop_sha256
check_owned_regular_file "$AUTOSTART_FILE" autostart_sha256
if [[ -e $CURRENT_LINK || -L $CURRENT_LINK ]]; then
  [[ $HAVE_PRIOR == 1 && -L $CURRENT_LINK ]] || fail 'refusing to replace an unowned current-link path'
  prior_target=$(decode_path "${PRIOR[current_target_b64]}") || fail 'install manifest current link is malformed'
  [[ $(readlink -- "$CURRENT_LINK") == "$prior_target" ]] || fail 'refusing to replace a modified current link'
fi

if [[ -e $RELEASE_DIR || -L $RELEASE_DIR ]]; then
  [[ -d $RELEASE_DIR && ! -L $RELEASE_DIR && -f $RELEASE_FILE && ! -L $RELEASE_FILE ]] || fail "version directory already exists but is not a compatible AppImage release: $VERSION"
  existing_sha=$(sha256_file "$RELEASE_FILE") || fail 'could not hash the existing release'
  [[ $existing_sha == "$SOURCE_SHA" ]] || fail "version $VERSION already exists with different bytes"
  chmod 700 -- "$RELEASE_FILE" || fail 'could not set AppImage permissions'
else
  release_stage=$(mktemp -d "$RELEASES_DIR/.install-${VERSION}.XXXXXXXX") || fail 'could not stage the AppImage release'
  if ! cp -- "$APPIMAGE" "$release_stage/$IMAGE_NAME"; then
    rm -rf -- "$release_stage"
    fail 'could not copy the AppImage'
  fi
  chmod 700 -- "$release_stage/$IMAGE_NAME" || { rm -rf -- "$release_stage"; fail 'could not set AppImage permissions'; }
  COPIED_SHA=$(sha256_file "$release_stage/$IMAGE_NAME") || { rm -rf -- "$release_stage"; fail 'could not verify the copied AppImage'; }
  if [[ $COPIED_SHA != "$SOURCE_SHA" ]]; then
    rm -rf -- "$release_stage"
    fail 'copied AppImage checksum changed'
  fi
  chmod 700 -- "$release_stage" || { rm -rf -- "$release_stage"; fail 'could not set release directory permissions'; }
  flush_path "$release_stage/$IMAGE_NAME"
  flush_path "$release_stage"
  if ! mv -Tn -- "$release_stage" "$RELEASE_DIR"; then
    rm -rf -- "$release_stage"
    fail 'could not publish the AppImage release'
  fi
  if [[ -e $release_stage || -L $release_stage ]]; then
    rm -rf -- "$release_stage"
    if [[ -d $RELEASE_DIR && ! -L $RELEASE_DIR && -f $RELEASE_FILE && ! -L $RELEASE_FILE ]] && [[ $(sha256_file "$RELEASE_FILE") == "$SOURCE_SHA" ]]; then
      chmod 700 -- "$RELEASE_FILE" || fail 'could not set AppImage permissions'
    else
      fail "version $VERSION was published concurrently with different bytes"
    fi
  fi
  flush_path "$RELEASES_DIR"
fi

STAGE_DIR=$(mktemp -d "$APP_DATA_DIR/.install-files.XXXXXXXX") || fail 'could not stage install metadata'
OLD_LAUNCHER_PRESENT=0
OLD_DESKTOP_PRESENT=0
OLD_AUTOSTART_PRESENT=0
OLD_CURRENT_PRESENT=0
if [[ -f $LAUNCHER && ! -L $LAUNCHER ]]; then cp -p -- "$LAUNCHER" "$STAGE_DIR/old-launcher"; OLD_LAUNCHER_PRESENT=1; fi
if [[ -f $DESKTOP_FILE && ! -L $DESKTOP_FILE ]]; then cp -p -- "$DESKTOP_FILE" "$STAGE_DIR/old-desktop"; OLD_DESKTOP_PRESENT=1; fi
if [[ -f $AUTOSTART_FILE && ! -L $AUTOSTART_FILE ]]; then cp -p -- "$AUTOSTART_FILE" "$STAGE_DIR/old-autostart"; OLD_AUTOSTART_PRESENT=1; fi
if [[ -L $CURRENT_LINK ]]; then OLD_CURRENT_PRESENT=1; OLD_CURRENT_TARGET=$(readlink -- "$CURRENT_LINK"); fi
if ((OLD_MANIFEST_PRESENT)); then cp -p -- "$MANIFEST" "$STAGE_DIR/old-manifest"; fi

NEW_CURRENT_TARGET=$RELEASE_FILE
printf '#!/bin/sh\nexec %s "$@"\n' "$(shell_single_quote "$CURRENT_LINK")" > "$STAGE_DIR/launcher"
chmod 700 -- "$STAGE_DIR/launcher"
printf '[Desktop Entry]\nType=Application\nName=%s\nExec=%s\nTerminal=false\nCategories=Utility;\n' "$APP_NAME" "$(desktop_quote "$LAUNCHER")" > "$STAGE_DIR/desktop"
chmod 644 -- "$STAGE_DIR/desktop"
if ((AUTOSTART)); then
  printf '[Desktop Entry]\nType=Application\nName=%s\nExec=%s --autostart\nTerminal=false\nX-GNOME-Autostart-enabled=true\nHidden=false\n' "$APP_NAME" "$(desktop_quote "$LAUNCHER")" > "$STAGE_DIR/autostart"
  chmod 644 -- "$STAGE_DIR/autostart"
  NEW_AUTOSTART_SHA=$(sha256_file "$STAGE_DIR/autostart")
else
  NEW_AUTOSTART_SHA='-'
fi
NEW_LAUNCHER_SHA=$(sha256_file "$STAGE_DIR/launcher")
NEW_DESKTOP_SHA=$(sha256_file "$STAGE_DIR/desktop")

{
  printf 'format=%s\n' "$MANIFEST_FORMAT"
  printf 'app_id=%s\n' "$APP_ID"
  printf 'install_root_b64=%s\n' "$(encode_path "$INSTALL_ROOT")"
  printf 'data_home_b64=%s\n' "$(encode_path "$DATA_HOME")"
  printf 'config_home_b64=%s\n' "$(encode_path "$CONFIG_HOME")"
  printf 'bin_home_b64=%s\n' "$(encode_path "$BIN_HOME")"
  printf 'app_dir_b64=%s\n' "$(encode_path "$APP_DATA_DIR")"
  printf 'launcher_path_b64=%s\n' "$(encode_path "$LAUNCHER")"
  printf 'desktop_path_b64=%s\n' "$(encode_path "$DESKTOP_FILE")"
  printf 'autostart_path_b64=%s\n' "$(encode_path "$AUTOSTART_FILE")"
  printf 'current_path_b64=%s\n' "$(encode_path "$CURRENT_LINK")"
  printf 'current_target_b64=%s\n' "$(encode_path "$NEW_CURRENT_TARGET")"
  printf 'release_file_b64=%s\n' "$(encode_path "$RELEASE_FILE")"
  printf 'release_sha256=%s\n' "$SOURCE_SHA"
  printf 'launcher_sha256=%s\n' "$NEW_LAUNCHER_SHA"
  printf 'desktop_sha256=%s\n' "$NEW_DESKTOP_SHA"
  printf 'autostart_sha256=%s\n' "$NEW_AUTOSTART_SHA"
} > "$STAGE_DIR/manifest"
chmod 600 -- "$STAGE_DIR/manifest"
NEW_MANIFEST_SHA=$(sha256_file "$STAGE_DIR/manifest")

ROLLBACK_ACTIVE=1
atomic_replace_file "$STAGE_DIR/launcher" "$LAUNCHER" 700 || fail 'could not install the launcher'
atomic_replace_file "$STAGE_DIR/desktop" "$DESKTOP_FILE" 644 || fail 'could not install the desktop entry'
if ((AUTOSTART)); then
  atomic_replace_file "$STAGE_DIR/autostart" "$AUTOSTART_FILE" 644 || fail 'could not install the autostart entry'
else
  rm -f -- "$AUTOSTART_FILE" || fail 'could not remove the owned autostart entry'
fi
atomic_replace_link "$NEW_CURRENT_TARGET" "$CURRENT_LINK" || fail 'could not switch the current release'
atomic_replace_file "$STAGE_DIR/manifest" "$MANIFEST" 600 || fail 'could not write the install manifest'
ROLLBACK_ACTIVE=0

printf 'Installed %s %s\n' "$APP_NAME" "$VERSION"
printf 'Launcher: %s\n' "$LAUNCHER"
if ((AUTOSTART)); then
  printf 'Autostart: enabled\n'
else
  printf 'Autostart: disabled\n'
fi
