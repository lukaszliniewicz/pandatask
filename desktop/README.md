# Pandatask Capture

Pandatask Capture is a small floating capture toolbar for Linux. It saves
text, selected passages, voice recordings and screenshots as private
Pandatask notes. Captures are encrypted on the device first and delivered
to a paired Pandatask account when one is connected. It can also be used
without pairing, with captures kept on the device.

This client was adopted from Carlina Compass. The imported code keeps its
MIT notice in [LICENSES/carlina-compass-MIT.txt](LICENSES/carlina-compass-MIT.txt).
Third-party software is listed in
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

## What it does

- Select text and press the pencil or a shortcut to save it as a note of its
  own, with its source. For a few seconds you can undo that or add a comment.
- Type a note or a task in the panel.
- Record audio with the default microphone, or take a screenshot of a
  screen area and add written or spoken annotation. An image on the
  clipboard can be pasted into the panel.
- Nothing you write is delivered before you save it.
- Deliver saved captures to Pandatask over its REST interface, in bounded
  chunks, with automatic retry for temporary failures. A response lost in
  transit is reconciled by capture ID instead of creating a second note.
- Work offline or unpaired. Captures stay protected on the device until
  they are assigned to a connected account.
- Export and import encrypted recovery sets protected by a password you
  choose, so captures can be moved to a new device or restored from a
  backup.

The first target platform is KDE on Wayland. X11 and XWayland are recorded
separately. No Windows or macOS support is claimed.

## Install

Use Node 24.19.0 and npm 11.17.0 from an exact Node installation, the
Rust toolchain pinned in `rust-toolchain.toml`, and the Linux development
packages listed under Development below.

Install a signed release with the supplied installer. A release provides
the AppImage, a detached Ed25519 signature for it, this installer and the
pinned release public key (`release-public-key.pem`, next to the
installer). Take the installer and that public key from the tagged
source tree (`desktop/scripts/` at the release tag), not only from the
download folder: the installer embeds the SHA-256 fingerprint of the
pinned public key and refuses a different adjacent key, then verifies
the signature against the pinned key before it copies anything, so a
caller supplied checksum is never trusted on its own. A downloaded
installer may also have lost its execute bit; run
`chmod +x install-linux.sh` on the downloaded copy, or invoke it with
`bash install-linux.sh`:

```sh
./scripts/install-linux.sh \
  --appimage /absolute/path/Pandatask-Capture.AppImage \
  --signature /absolute/path/Pandatask-Capture.AppImage.sig \
  --version 0.4.1
```

Add `--no-autostart` to keep the login autostart entry out. The installer
keeps earlier versions on the device, and up to 0.2.0 reinstalling one of
them is the rollback path. Versions 0.3.0 and 0.4.0 each change the local
database, and an older build refuses to open it. Before updating to either,
quit Capture and copy both the data folder and the configuration folder
named by the app ID in `identity.json`. To go back, quit Capture, put that
copy in place and reinstall the older version. Captures made after the
update exist only in the newer profile, so let them reach Pandatask first. A
recovery export does not carry them back once a capture or the pending draft
has something the older version does not know: a title, a task or a computer
name before 0.3.0, and formatting before 0.4.0. Such an export is refused.
`scripts/uninstall-linux.sh` removes the launcher and desktop entries and
keeps release files and application data.

The installer fails closed when the pinned release public key is missing
or does not match its embedded fingerprint. A self-built AppImage is
unsigned until you sign it with your own key as described in
[RELEASING.md](RELEASING.md): replace the pinned public key, run
`npm run sync:identity` so the installer fingerprint follows it, and
sign your build. Otherwise run a source build only against a separate
XDG profile with disposable data, never against personal storage.

## First run and pairing

1. Launch Pandatask Capture. A small circle with a pencil appears. The
   pencil opens the panel to write a note. Hold the pointer over the circle,
   and buttons to add a task, take a screenshot, record audio, open the
   settings and hide Capture unfold beside it. Drag the circle to move it.
   The panel is a window of its own that opens next to the circle, with the Write, Recent and Settings
   views. Closing it keeps your draft.
2. Pairing is optional. To connect an account, open Settings and use
   "Connect or renew an account". Enter:
   - the Pandatask REST address of your site, ending in
     `/wp-json/pandatask/v1/`;
   - your WordPress username;
   - a WordPress application password, created in your WordPress profile
     under application passwords.

   Capture verifies the account against the site, stores the application
   password in the system vault (the operating system keyring), and makes
   the connection the active destination. The password is not stored in
   Capture data files.
3. After connecting, queued captures for that destination deliver
   automatically. Several connections can be kept. Use the destination
   controls in the queue to choose the active account or to assign an
   individual capture to a specific account before it is sent.
4. Unpaired and unassigned captures remain encrypted on the device. They
   are never silently sent to a different account.

App identity matters for installs: the identifier in
[identity.json](identity.json) (see [IDENTITY.md](IDENTITY.md)) is used
as the application ID, the data and config directory name, the keyring
service and account names, and the window rule identity. A build
published under a different identifier would be a separate install with
separate data and vault entries. The public tree carries the placeholder
identity described in IDENTITY.md, so a build from this tree installs as
a separate app; the maintainer's build keeps its existing identifier.

An optional KDE window rule ships in `linux/<appId>.kwinrule` (the file
name follows `identity.json`). Import it through KDE Window Rules
settings only if the built in window handling is unavailable. Removing
that named rule undoes it.

## Data and privacy

Captures are stored in an encrypted local spool. The spool key lives in
the system vault, and there is no plaintext spool or key fallback.
Delivery states are visible in the queue: protected on this device,
queued, uploading, accepted by Pandatask, or needing attention. Captures
that need attention stay protected on the device for review, recovery
export, or deletion.

## Development

On Fedora, AppImage bundling needs `libayatana-appindicator-gtk3-devel`,
including its pkg-config metadata; the runtime-only library does not
satisfy the bundler detection. Verify that the expected AppImage exists
after bundling. At runtime, PipeWire client libraries must be available
(Fedora: `pipewire-libs`). A Fedora built image is not certification of
other distributions.

Required Linux packages include GTK 3, WebKitGTK 4.1, ALSA, PipeWire
(at least 0.3.65), AppIndicator, clang and patchelf development packages.

```sh
cd desktop
npm ci
npm run check
npm run check:isolation
npm run check:ipc
npm run check:notices
npm test
npm run lint
npm run check:cycles
npm run check:dead-code
bash scripts/test-install-linux.sh
bash scripts/test-release-signing.sh
npm run build
cd src-tauri
cargo fmt --check
cargo clippy --locked --no-default-features --all-targets -- -D warnings
cargo test --locked --no-default-features
cargo clippy --locked --features desktop --all-targets -- -D warnings
cargo test --locked --features desktop,native-fixture --lib
npm run bundle:appimage
```

`npm run bundle:appimage` writes the AppImage under
`src-tauri/target/release/bundle/appimage/`. A self-built AppImage is
unsigned; sign it with your own key before using the installer, as
described under Install above.

Keep npm and Cargo dependencies locked and the Rust toolchain pinned.
Regenerate `THIRD_PARTY_NOTICES.md` with `npm run notices:generate`
whenever the lockfiles change.

For native fixture runs, use a separate XDG data and config profile and
disposable documents:

```sh
npm run build:fixture
npm run native:fixture
```

The fixture build is debug only, uses a fixed test key, and stays local
to the development machine. It must never be included in a release build,
and no test may reset or replace the installed application vault key.

For a geometry investigation of an installed build, quit the existing
instance first and check that the display is awake. Launching with
`PANDATASK_CAPTURE_WINDOW_DIAGNOSTICS=1` logs only requested and current
window dimensions. It does not log note text, source locations or
credentials, and it is off by default.

## Platform notes

Selection reading is explicit. Capture tries accessibility text first,
then a reviewable primary selection fallback where the desktop supports
it. Unsupported applications keep the ordinary paste path. Capture does
not monitor the clipboard and does not synthesise a copy shortcut. It
reads an image from the clipboard only when you paste into the panel.

While the pointer rests on the toolbar, Capture remembers one
foreground window reference (window ID and process ID only) so an explicit
click can still ask KWin for its application and window names after the
toolbar takes focus. Leaving or dragging the toolbar, a newer observation or the click
discards it, and the lookup never falls back to another window. When a
selection carries no application, window, title or address, the draft
says that Capture could not tell which app it came from and stays
editable.

Use `PANDATASK_CAPTURE_GDK_BACKEND=x11` when launching Capture to select
the XWayland compatibility backend. `wayland` and `auto` are also
accepted. Device recordings, focus and stacking, portal permissions and
app specific selection need real workstation verification in addition to
automated tests.

## Licence

Pandatask Capture is distributed under GPL-3.0-or-later (see
[LICENSE](LICENSE)), matching the rest of the public repository. Code
adopted from Carlina Compass keeps its original MIT notice in
[LICENSES/carlina-compass-MIT.txt](LICENSES/carlina-compass-MIT.txt), and
third-party components keep their own licences as listed in
[THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

Releases made before the relicensing commit remain available under MIT,
copyright Lukasz Liniewicz, 2024.
