#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

# Sign one AppImage with the detached Ed25519 release signature the
# installer verifies. The private key arrives only through the
# PANDATASK_RELEASE_SIGNING_KEY environment variable (the Actions secret
# in CI, a throwaway test key in scripts/test-release-signing.sh); it is
# written to a private temporary file, never printed, and deleted on exit.
# Every missing or mismatched input fails closed before anything is signed.

fail() {
  printf 'sign-release: %s\n' "$*" >&2
  exit 1
}

usage() {
  cat >&2 <<'USAGE'
Usage: PANDATASK_RELEASE_SIGNING_KEY=... sign-release.sh --appimage ABSOLUTE_PATH --public-key ABSOLUTE_PATH --signature ABSOLUTE_OUTPUT_PATH
USAGE
  exit 2
}

APPIMAGE=''
PUBLIC_KEY=''
SIGNATURE=''
while (($#)); do
  case $1 in
    --appimage)
      (($# >= 2)) || usage
      [[ -z $APPIMAGE ]] || usage
      APPIMAGE=$2
      shift 2
      ;;
    --public-key)
      (($# >= 2)) || usage
      [[ -z $PUBLIC_KEY ]] || usage
      PUBLIC_KEY=$2
      shift 2
      ;;
    --signature)
      (($# >= 2)) || usage
      [[ -z $SIGNATURE ]] || usage
      SIGNATURE=$2
      shift 2
      ;;
    --help|-h)
      usage
      ;;
    *) usage ;;
  esac
done

[[ -n $APPIMAGE && -n $PUBLIC_KEY && -n $SIGNATURE ]] || usage

# Fail closed on any placeholder identity field before signing anything:
# a signed release must carry a real identity from desktop/identity.json
# (see desktop/IDENTITY.md). The node check parses the JSON and covers
# every field; node is present in the release workflow. Without node the
# identity cannot be verified, so signing refuses rather than guessing.
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P) || fail 'could not resolve the script directory'
command -v node >/dev/null 2>&1 || fail 'node is required to verify the release identity in desktop/identity.json; refusing to sign without it (see desktop/IDENTITY.md)'
node "$SCRIPT_DIR/check-release-identity.mjs" || fail 'refusing to sign a release whose identity in desktop/identity.json still carries a placeholder value (see desktop/IDENTITY.md)'

[[ $APPIMAGE == /* ]] || fail '--appimage must be an absolute path'
[[ $PUBLIC_KEY == /* ]] || fail '--public-key must be an absolute path'
[[ $SIGNATURE == /* ]] || fail '--signature must be an absolute path'
[[ ! -L $APPIMAGE && -f $APPIMAGE ]] || fail '--appimage must be a regular file, not a symlink'
[[ -f $PUBLIC_KEY && ! -L $PUBLIC_KEY ]] || fail 'the pinned release public key is missing (expected scripts/release-public-key.pem, committed from the offline public half; see RELEASING.md)'
[[ -n ${SIGNATURE%/*} && -d ${SIGNATURE%/*} ]] || fail '--signature parent directory does not exist'

[[ -n ${PANDATASK_RELEASE_SIGNING_KEY:-} ]] || fail 'PANDATASK_RELEASE_SIGNING_KEY is not set; refusing to sign without the release key (in CI store it as the Actions secret of that name; see RELEASING.md)'
command -v openssl >/dev/null || fail 'openssl is required'

PUBLIC_TEXT=$(openssl pkey -pubin -in "$PUBLIC_KEY" -text -noout 2>/dev/null) || fail 'the pinned release public key cannot be read as a public key'
[[ $PUBLIC_TEXT == *'ED25519 Public-Key:'* ]] || fail 'the pinned release public key is not an Ed25519 public key'

KEY_TMP=$(mktemp "${TMPDIR:-/tmp}/pandatask-release-key.XXXXXXXX") || fail 'could not create a private temporary file for the signing key'
cleanup() {
  rm -f -- "$KEY_TMP"
}
trap cleanup EXIT
printf '%s' "$PANDATASK_RELEASE_SIGNING_KEY" > "$KEY_TMP" || fail 'could not write the signing key to its temporary file'
chmod 600 -- "$KEY_TMP" || fail 'could not secure the temporary signing key file'

# Check the key type with -text_pub, which prints only the public
# components, so no private key material is held in a shell variable.
KEY_PUBLIC_TEXT=$(openssl pkey -in "$KEY_TMP" -text_pub -noout 2>/dev/null) || fail 'the signing key in PANDATASK_RELEASE_SIGNING_KEY cannot be read as a private key'
[[ $KEY_PUBLIC_TEXT == *'ED25519 Public-Key:'* ]] || fail 'the signing key in PANDATASK_RELEASE_SIGNING_KEY is not an Ed25519 private key'

DERIVED_PUBLIC=$(openssl pkey -in "$KEY_TMP" -pubout -outform PEM 2>/dev/null) || fail 'could not derive the public half of the signing key'
PINNED_PUBLIC=$(openssl pkey -pubin -in "$PUBLIC_KEY" -outform PEM 2>/dev/null) || fail 'could not normalise the pinned release public key'
[[ $DERIVED_PUBLIC == "$PINNED_PUBLIC" ]] || fail 'the signing key does not match the pinned release public key; refusing to produce an unverifiable signature'

SIGNATURE_TMP="${SIGNATURE}.tmp.$$"
cleanup_signature() {
  rm -f -- "$SIGNATURE_TMP"
}
trap 'cleanup; cleanup_signature' EXIT
openssl pkeyutl -sign -inkey "$KEY_TMP" -rawin -in "$APPIMAGE" -out "$SIGNATURE_TMP" >/dev/null 2>&1 || fail 'signing the AppImage with openssl pkeyutl failed'
[[ ! -L $SIGNATURE_TMP && $(stat -c '%s' -- "$SIGNATURE_TMP") == 64 ]] || fail 'the produced signature is not a 64-byte Ed25519 signature'
mv -f -- "$SIGNATURE_TMP" "$SIGNATURE" || fail 'could not publish the signature file'

openssl pkeyutl -verify -pubin -inkey "$PUBLIC_KEY" -rawin -in "$APPIMAGE" -sigfile "$SIGNATURE" >/dev/null 2>&1 || fail 'the produced signature does not verify against the pinned release public key'

printf 'Signed %s (64-byte Ed25519 signature, verified against the pinned public key).\n' "${APPIMAGE##*/}"
