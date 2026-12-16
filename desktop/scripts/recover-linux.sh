#!/usr/bin/env bash
# Explicit separate-vault startup. This never reads or changes an existing key.
set -euo pipefail
umask 077
binary=${1:-pandatask-capture}
profile_root=${XDG_CONFIG_HOME:-${HOME:?}/.config}/invalid.example.pandatask.capture
profile_file=$profile_root/recovery-launcher-profile
[[ $profile_root == /* && ! -L $profile_root ]] || { printf 'Unsafe recovery configuration path.\n' >&2; exit 1; }
mkdir -p -- "$profile_root"
if [[ ! -e $profile_file && ! -L $profile_file ]]; then
  recovery_id=$(cat /proc/sys/kernel/random/uuid)
  temporary=$(mktemp "$profile_root/.recovery-profile.XXXXXXXX")
  trap 'if [[ -n ${temporary:-} ]]; then rm -- "$temporary"; fi' EXIT
  printf '%s\n' "$recovery_id" > "$temporary"
  chmod 600 -- "$temporary"
  # Another recovery launcher can win without replacing its chosen profile.
  if ! ln -- "$temporary" "$profile_file" 2>/dev/null; then
    [[ -f $profile_file && ! -L $profile_file ]] || exit 1
  fi
fi
[[ -f $profile_file && ! -L $profile_file && $(stat -c %u -- "$profile_file") == "$(id -u)" && $(stat -c %a -- "$profile_file") == 600 && $(stat -c %s -- "$profile_file") == 37 ]] || { printf 'Unsafe recovery profile file.\n' >&2; exit 1; }
recovery_id=$(cat -- "$profile_file")
[[ $recovery_id =~ ^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$ ]] || exit 1
if [[ -n ${temporary:-} ]]; then rm -- "$temporary"; temporary=''; fi
trap - EXIT
exec "$binary" --recovery-profile "$recovery_id"
