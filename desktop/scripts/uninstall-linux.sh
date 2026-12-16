#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

readonly APP_ID='invalid.example.pandatask.capture'
readonly IMAGE_NAME='Pandatask-Capture.AppImage'
readonly DESKTOP_NAME='invalid.example.pandatask.capture.desktop'
readonly MANIFEST_FORMAT='pandatask-capture-install-v1'

fail() {
  printf 'uninstall-linux: %s\n' "$*" >&2
  exit 1
}

usage() {
  cat >&2 <<'USAGE'
Usage: uninstall-linux.sh [--root ABSOLUTE_PATH]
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

decode_path() {
  printf '%s' "$1" | base64 --decode
}

canonical_directory() {
  (cd -- "$1" && pwd -P)
}

normalize_path() {
  local path=$1
  if [[ -d $path ]]; then
    canonical_directory "$path"
  else
    realpath -m -- "$path"
  fi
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

check_no_symlink_under_root() {
  local path=$1
  local allow_final_symlink=${2:-0}
  local relative component current index=0 total
  [[ $path == "$INSTALL_ROOT"/* ]] || fail "recorded path escapes --root"
  relative=${path#"$INSTALL_ROOT"/}
  current=$INSTALL_ROOT
  local -a components=()
  IFS='/' read -r -a components <<< "$relative"
  total=${#components[@]}
  for component in "${components[@]}"; do
    ((index += 1))
    [[ -n $component && $component != . && $component != .. ]] || fail 'recorded path is unsafe'
    current="$current/$component"
    if [[ -L $current ]] && ! ((allow_final_symlink && index == total)); then
      fail "refusing a symlink inside --root: $current"
    fi
  done
}

declare -A RECORDED=()
load_manifest() {
  local file=$1
  local line key value
  local -a required=(format app_id install_root_b64 data_home_b64 config_home_b64 bin_home_b64 app_dir_b64 launcher_path_b64 desktop_path_b64 autostart_path_b64 current_path_b64 current_target_b64 release_file_b64 release_sha256 launcher_sha256 desktop_sha256 autostart_sha256)
  [[ -f $file && ! -L $file ]] || fail 'install manifest is not a regular file'
  RECORDED=()
  while IFS= read -r line || [[ -n $line ]]; do
    [[ $line == *=* ]] || fail 'install manifest is malformed'
    key=${line%%=*}
    value=${line#*=}
    case "$key" in
      format|app_id|install_root_b64|data_home_b64|config_home_b64|bin_home_b64|app_dir_b64|launcher_path_b64|desktop_path_b64|autostart_path_b64|current_path_b64|current_target_b64|release_file_b64|release_sha256|launcher_sha256|desktop_sha256|autostart_sha256) ;;
      *) fail 'install manifest contains an unsupported field' ;;
    esac
    [[ -z ${RECORDED[$key]+x} ]] || fail 'install manifest contains a duplicate field'
    RECORDED[$key]=$value
  done < "$file"
  for key in "${required[@]}"; do
    [[ -n ${RECORDED[$key]+x} ]] || fail 'install manifest is incomplete'
  done
  [[ ${RECORDED[format]} == "$MANIFEST_FORMAT" && ${RECORDED[app_id]} == "$APP_ID" ]] || fail 'install manifest belongs to a different application'
}

remove_owned_file() {
  local path=$1
  local expected=$2
  local label=$3
  if [[ ! -e $path && ! -L $path ]]; then
    return 0
  fi
  if [[ $expected != - && -f $path && ! -L $path ]] && [[ $(sha256_file "$path") == "$expected" ]]; then
    rm -- "$path" || fail "could not remove the owned $label"
    printf 'Removed %s\n' "$label"
  else
    printf 'Preserved changed or unowned %s\n' "$label" >&2
    LEFTOVERS=1
  fi
}

ROOT_ARGUMENT=''
ROOT_PROVIDED=0
while (($#)); do
  case $1 in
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

if ((ROOT_PROVIDED)); then
  [[ -n $ROOT_ARGUMENT ]] || fail '--root must not be empty'
  require_clean_path '--root' "$ROOT_ARGUMENT"
  if [[ ! -e $ROOT_ARGUMENT && ! -L $ROOT_ARGUMENT ]]; then
    printf 'Pandatask Capture is not installed under this prefix.\n'
    exit 0
  fi
  [[ -d $ROOT_ARGUMENT && ! -L $ROOT_ARGUMENT ]] || fail '--root must be a real directory, not a symlink'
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
  require_clean_path 'XDG_DATA_HOME' "$DATA_HOME"
  DATA_HOME=$(normalize_path "$DATA_HOME") || fail 'could not resolve data directory'
  CONFIG_HOME=''
  BIN_HOME=''
fi

APP_DATA_DIR="$DATA_HOME/$APP_ID"
MANIFEST="$APP_DATA_DIR/install.manifest"
if [[ ! -e $APP_DATA_DIR && ! -L $APP_DATA_DIR ]]; then
  printf 'Pandatask Capture is not installed under this prefix.\n'
  exit 0
fi
[[ -d $APP_DATA_DIR && ! -L $APP_DATA_DIR ]] || fail 'application data path is not a real directory'
if ((ROOT_PROVIDED)); then
  for protected_path in "$DATA_HOME" "$APP_DATA_DIR"; do
    check_no_symlink_under_root "$protected_path"
  done
fi
LOCK_FD=''
acquire_install_lock "$APP_DATA_DIR/.install.lock"
if [[ ! -e $MANIFEST && ! -L $MANIFEST ]]; then
  printf 'Pandatask Capture is not installed under this prefix.\n'
  exit 0
fi
if ((ROOT_PROVIDED)); then
  for protected_path in "$CONFIG_HOME" "$BIN_HOME" "$MANIFEST"; do
    check_no_symlink_under_root "$protected_path"
  done
fi
load_manifest "$MANIFEST"

recorded_root=$(decode_path "${RECORDED[install_root_b64]}") || fail 'install manifest paths are malformed'
recorded_data=$(decode_path "${RECORDED[data_home_b64]}") || fail 'install manifest paths are malformed'
recorded_config=$(decode_path "${RECORDED[config_home_b64]}") || fail 'install manifest paths are malformed'
recorded_bin=$(decode_path "${RECORDED[bin_home_b64]}") || fail 'install manifest paths are malformed'
recorded_app=$(decode_path "${RECORDED[app_dir_b64]}") || fail 'install manifest paths are malformed'
LAUNCHER=$(decode_path "${RECORDED[launcher_path_b64]}") || fail 'install manifest paths are malformed'
DESKTOP_FILE=$(decode_path "${RECORDED[desktop_path_b64]}") || fail 'install manifest paths are malformed'
AUTOSTART_FILE=$(decode_path "${RECORDED[autostart_path_b64]}") || fail 'install manifest paths are malformed'
CURRENT_LINK=$(decode_path "${RECORDED[current_path_b64]}") || fail 'install manifest paths are malformed'
CURRENT_TARGET=$(decode_path "${RECORDED[current_target_b64]}") || fail 'install manifest paths are malformed'
RELEASE_FILE=$(decode_path "${RECORDED[release_file_b64]}") || fail 'install manifest paths are malformed'
if ((ROOT_PROVIDED)); then
  [[ $recorded_root == "$INSTALL_ROOT" && $recorded_data == "$DATA_HOME" && $recorded_config == "$CONFIG_HOME" && $recorded_bin == "$BIN_HOME" && $recorded_app == "$APP_DATA_DIR" ]] || fail 'install paths differ from the recorded installation'
else
  [[ -z $recorded_root && $recorded_data == "$DATA_HOME" && $recorded_app == "$APP_DATA_DIR" ]] || fail 'install paths differ from the recorded installation'
  require_clean_path 'recorded config home' "$recorded_config"
  require_clean_path 'recorded bin home' "$recorded_bin"
  [[ $(normalize_path "$recorded_config") == "$recorded_config" && $(normalize_path "$recorded_bin") == "$recorded_bin" ]] || fail 'install manifest contains non-canonical paths'
  CONFIG_HOME=$recorded_config
  BIN_HOME=$recorded_bin
fi
[[ $LAUNCHER == "$BIN_HOME/pandatask-capture" && $DESKTOP_FILE == "$DATA_HOME/applications/$DESKTOP_NAME" && $AUTOSTART_FILE == "$CONFIG_HOME/autostart/$DESKTOP_NAME" && $CURRENT_LINK == "$APP_DATA_DIR/current" ]] || fail 'install manifest contains unexpected managed paths'
[[ $RELEASE_FILE == "$CURRENT_TARGET" && $CURRENT_TARGET == "$APP_DATA_DIR/releases/"* ]] || fail 'install manifest contains an unexpected release path'
relative=${CURRENT_TARGET#"$APP_DATA_DIR/releases/"}
version=${relative%"/$IMAGE_NAME"}
[[ $relative == "$version/$IMAGE_NAME" && $version =~ ^[A-Za-z0-9._-]{1,64}$ && $version != . && $version != .. ]] || fail 'install manifest release version is malformed'
[[ ${RECORDED[release_sha256]} =~ ^[0-9a-f]{64}$ && ${RECORDED[launcher_sha256]} =~ ^[0-9a-f]{64}$ && ${RECORDED[desktop_sha256]} =~ ^[0-9a-f]{64}$ ]] || fail 'install manifest hashes are malformed'
[[ ${RECORDED[autostart_sha256]} == - || ${RECORDED[autostart_sha256]} =~ ^[0-9a-f]{64}$ ]] || fail 'install manifest autostart hash is malformed'
if ((ROOT_PROVIDED)); then
  check_no_symlink_under_root "$LAUNCHER" 1
  check_no_symlink_under_root "$DESKTOP_FILE" 1
  check_no_symlink_under_root "$AUTOSTART_FILE" 1
  check_no_symlink_under_root "$CURRENT_LINK" 1
  check_no_symlink_under_root "$CURRENT_TARGET" 1
fi

LEFTOVERS=0
remove_owned_file "$LAUNCHER" "${RECORDED[launcher_sha256]}" 'launcher'
remove_owned_file "$DESKTOP_FILE" "${RECORDED[desktop_sha256]}" 'desktop entry'
remove_owned_file "$AUTOSTART_FILE" "${RECORDED[autostart_sha256]}" 'autostart entry'
if [[ ! -e $CURRENT_LINK && ! -L $CURRENT_LINK ]]; then
  :
elif [[ -L $CURRENT_LINK ]] && [[ $(readlink -- "$CURRENT_LINK") == "$CURRENT_TARGET" ]]; then
  rm -- "$CURRENT_LINK" || fail 'could not remove the owned current link'
  printf 'Removed current release link\n'
else
  printf 'Preserved changed or unowned current release link\n' >&2
  LEFTOVERS=1
fi

if ((LEFTOVERS == 0)); then
  rm -- "$MANIFEST" || fail 'could not remove the install manifest'
  printf 'Removed install manifest; release files and application data were preserved.\n'
  exit 0
fi
printf 'Some changed or unowned paths were preserved; the manifest remains for a later retry.\n' >&2
exit 1
