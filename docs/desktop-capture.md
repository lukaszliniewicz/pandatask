# Pandatask Capture

Pandatask Capture is the independent Linux desktop companion for private Notes.
Its toolbar, a small floating circle, offers writing, explicit selection capture, screenshots
and voice notes without opening the task board. Pandatask's WordPress plugin is
the backend. No separate Python backend or browser extension is needed.

**Capture 0.5.0 with Pandatask 1.7.5+** uses ingest protocol 1 and database
schema 1.0.34. Account pairing and native workstation acceptance remain
separate from the source checks and the bounded native focus/selection tests.
The capture service also accepts optional capture titles, client names and task
destinations; clients that do not send them see no change. A task capture goes
to the actor's Inbox as an untriaged task, and a capture with a computer name
shows it as "Computer" in the Note's Capture context.

Before rolling back to the previous plugin version, expire every pending capture
that uses `title`, `destination`, `client_name` or `content_format`: in the `capture_ingest` table
its `state` must be `expired` and its `manifest_json` null, because the previous
manifest parser rejects those stored fields and cannot read the row. The desktop
client keeps the original capture and does not change its request, so such a
capture waits on the device and is accepted once the plugin is upgraded again.
An accepted capture whose `manifest_json` is still there has not been cleaned up
yet. Let the current version's hourly maintenance finish it before the rollback,
and leave its `state` alone.
The previous version ignores the new nullable `task_id` and `destination`
columns, and it will mark accepted text-task rows as `purged` during
reconciliation, which removes no Note, task or media.

## Capture and connection

The toolbar rests as a **circle with a pencil**. Hold the pointer over it for a
moment and the other buttons unfold beside it: task, screenshot, voice note,
settings and hide. They unfold to the right, or to the left where the screen
ends, and fold up when the pointer has gone. The circle itself never
moves, so it can be pressed at once. While a voice note is recorded, it is red,
shows the time and stops the recording. A dot on it means that something needs
attention; the unfolded row says what.

Drag the circle, or the title bar of the panel, to move Capture. The window
around the circle is larger than what is visible, but its empty part takes no
clicks: they reach whatever is underneath. The **cog** opens Settings directly
without reading selected text.

Writing works offline and without an account. Drafts and accepted captures are
encrypted locally with a key kept in the system vault. Enter saves; Shift+Enter
adds a line. Close, hide and quit protect the draft first. A failed protection
operation keeps the window open. **Discard**, beside Save, throws away what was
started, with its title and image, after asking once. Stop/save or explicitly
discard an active voice note before hiding or quitting.

The editor makes a **Note** or a **Task**. A Note goes to your private Notes and
may have a title. A Task goes to your own Pandatask Inbox, where you choose its
board, project and date later. It needs a name, or details whose first line
becomes the name, and can carry one screenshot: the screenshot is kept in a
private Note that the task links to. Voice notes are always saved on their own.
Titles and tasks need Pandatask 1.9.13 on the server; with an older plugin they
wait on this device until it is updated.

The **Aa button** under the text turns on formatting and shows its tools. Bold is
Ctrl+B, italic Ctrl+I, a link Ctrl+K, a bulleted list Ctrl+Shift+8, a numbered
list Ctrl+Shift+7 and a quote Ctrl+Shift+B, as in Pandatask's own editor. Using
any of them turns formatting on. The text box shows Markdown signs, such as
`**bold**`, and the Note or Task shows the result. Shift+Enter goes on with a
list or a quote, and on an empty item ends it. With formatting off, signs are
sent as ordinary characters. Pandatask formats captures since 1.9.14; an older
plugin gets the same text with its signs. Annotations are always plain text.
Ctrl+Z takes back typing and formatting, and Ctrl+Shift+Z brings it back.

The **task button** on the toolbar works like the pencil: it adds highlighted
text and opens the editor as a Task. If a note is already started there, it
becomes a task, and one click on Note turns it back.

Settings has a **name of this computer**, by default the name the system uses.
It travels with each new capture and is shown as "Computer" with the Note, so
that captures from several computers can be told apart.

Select text anywhere and click the **pencil** on the toolbar,
or press the selection shortcut, to **save the passage as a note of its own**.
The panel stays closed, and on KDE/Wayland the keyboard goes back to the source
application. For seven seconds the toolbar unfolds and shows "Saved" with two buttons, and
longer while the pointer moves over it. The pencil keeps its place, so the next
passage can be saved at once:

- **Undo** deletes the note from this device. Capture holds a passage back until
  the seven seconds are over, so it has not been sent yet.
- **Comment** moves the passage into the panel, where you can write about it and
  save. If something is already started there, the button reads **Add to draft**
  and appends the passage after a blank line.

"No source" with a tick means that the passage is saved and nothing is known
about where it is from. Notes from the same page or document are kept together in
Recent, and in Pandatask since 1.10.0.

Clicking the pencil again while the same passage is still selected opens an empty
note and says why. With nothing selected it opens an empty note too. The
shortcut answers "Already saved" instead, with Undo and Comment for as long as they are still possible, or saves
the passage again if it was undone or moved into a draft. Capture knows the last
passage only by a hash of its text and address, until it is closed. If Capture
is closed or crashes during the seven seconds, the passage stays saved and is
sent after two minutes.

Capture tries the focused application's AT-SPI selection first. The compact
toolbar asks the compositor to leave the source application focused; if it has
already been activated, Capture avoids treating its own editor as the source.

When accessibility is unavailable, the explicit button action can read Linux's
**PRIMARY selection** buffer once, after activating Capture as Wayland requires.
For a passage of its own that is the toolbar, which needs nothing opened; for the
task button it is the panel.
This is the highlight/middle-click buffer, separate from the normal Ctrl+C
clipboard. Its source cannot be verified and some apps can retain older
selections, so the passage is marked **source unverified**. On KDE/Wayland, Capture observes
the foreground app/window before activating its own editor and separately queries
that exact window's accessible Document metadata when available. This is observed
foreground context rather than proof of which
application owns the PRIMARY offer. No URL is inferred from a window title. Known secure, changed, oversized or empty
accessibility selections do not trigger it. If neither mechanism exposes text,
the ordinary editor opens and copy/paste remains available. This cannot extract
text from every app, protected control or image-only PDF.

In the panel, passages appear as `“selected text”`, followed by `--- source` and an exposed
web URL when available. The caret starts on a new line for comments. Editing the
note preserves the original captured passage and structured source independently
of the editable content, through restart and Save. Removing all draft text clears
its text-source metadata. A second selection appends another quoted passage with
its own visible citation; the first structured source remains attached to the
note. Later citations remain editable content rather than additional structured
source rows. The editor also shows the private app/window and exposed document
URL or file locator. Automatic footers include app names and exposed web URLs,
but omit local file names and paths. Those remain in private source details.

Chromium browsers tell other programs about their pages only when started with
`--force-renderer-accessibility`. Without it a passage is read from PRIMARY and
has the window's title as its source. With it, the address and title are those of
the page. For a PDF, whose viewer is a page of its own inside, Capture takes the
address of the PDF around it.

The ordinary Ctrl+C clipboard is never read or changed by the note button; there
is no selection watcher or synthetic copy gesture. Source details depend on what
the app exposes. The quoted-source capability is checked before freezing or
sending a new capture; an older backend leaves it locally available for retry
after upgrading Pandatask.

Note opening requests activation of the native window and embedded webview,
then focuses the writing input with the caret at the end. An own-window focus acknowledgement
can complete that handoff without a click; it is bounded to the explicit open
action and does not pull focus away from Settings. The compositor can still
decline activation. On KDE/Wayland, 0.1.6 uses a transient KWin script scoped to
Capture's own process, application ID and main-window title. It supplies explicit
activation when the portal omits an activation token, applies the pinning
preference and excludes the widget from the taskbar. It does not install a
desktop rule or change desktop focus settings. Hiding/collapsing cancels pending
activation, and screenshot capture suspends the adapter. Screenshot overlays are
excluded from the main-window policy. Other compositors still need separate
acceptance.
In 0.1.8, expanding the editor also keeps it within the current display's usable
area, allowing for panels. Native resize requests are ordered together so a
delayed toolbar resize cannot conceal the opened note.

The accessibility reader remains a single bounded lookup: 96 visited/queued
nodes for focus discovery, sixteen levels down and 32 up to the window, and a 650 ms deadline, with up to 64 children per container
and 64 applications. An optional server-side Collection lookup finds focused
text within the active window; Capture verifies its parent path, focus, ranges
and text before accepting it. The fallback traversal skips menu trees and searches
later content branches first. This reaches Firefox's content panel and nested
Qt editors within those discovery limits. Up to 32 explicitly selected embedded
objects can be resolved through Hypertext links; every child must belong to the
same source subtree, expose its own selected range and pass repeated range/text
checks. Unresolved U+FFFC placeholders are never imported as note content. Ambiguous focus
does not fall back to an older PRIMARY selection. The explicit PRIMARY fallback
waits for native focus within its 600 ms deadline and lets GTK negotiate the
producer's text format.

The pencil may activate Capture before AT-SPI can see the original active
window. When the pointer enters the compact toolbar, Capture therefore remembers
which window was in front: its UUID and PID, and an opaque routing identity of
the focused text. It reads no names, URL, selection ranges or text. On the
explicit click, Capture revalidates that source subtree, reads the selection and
metadata, then requires an exact match with PRIMARY. A stale/mismatched source is
not attributed. The routing identity is valid for three seconds; without it,
PRIMARY remains an unverified fallback. The window is remembered until the click
or until the pointer leaves, and its context is queried only on the click. Both
pointer events come from the toolbar's GTK window, because the web view inside
can miss that the pointer left. There is no background text monitor.

On KDE/Wayland, accessibility is asked only about the application whose window
KWin has in front. Other programs can report an active window at the same time.
If KWin does not answer, the shortcut asks accessibility about every application,
as on other desktops, and the toolbar remembers no source. A check that finishes
and finds the selection empty, changed or in a password field ends there. One that
runs out of time counts as unavailable, so PRIMARY is used.

The requested defaults are **Ctrl+Shift+Space** to open Capture and
**Ctrl+Alt+Shift+Space** to save selected text. If the toolbar is hidden, it
comes up to show "Saved" and hides again. A shortcut pressed while something is
being saved waits for it. Pressing it again in the meantime does not read another
source or create another Note. The PRIMARY fallback and source-attribution rules
above apply to both actions.

Capture 0.1.3 reads older composing drafts. A pending draft containing the new
optional selection-source metadata requires 0.1.3 or later; older clients reject
that JSON shape without changing the draft. Save/clear the source-bearing draft
before choosing an older retained image, or return to the newer client. Backup
sets retain the optional source metadata and validate it on restore.

After a local replacement, **Quit Capture completely and reopen it**. Closing
the widget normally hides it and leaves its old binary running. Settings shows
the running and installed versions and flags a mismatch; opening Settings
refreshes that status.

Use **Settings → System shortcuts** to review the portal's actual granted
bindings. On Wayland, desktop permission and shortcut assignment belong to the
portal; a denied binding is not presented as working. The X11 shortcut backend is
loaded only in an X11 session. Windows support is deferred.

For delivery, install the Capture-enabled plugin and configure private media
storage on the server. In **Settings → Pandatask delivery**, enter the canonical
HTTPS REST address, such as `https://example.org/wp-json/pandatask/v1/`, the
WordPress username and a dedicated WordPress Application Password. Capture
verifies the account and capabilities before selecting it. The password is
stored in the system vault and cleared from the form. Redirects are refused.

No network plugin or companion theme is required for a standalone WordPress
site. If your host applies its own REST route policy, ask its integrator to
classify the Note and Capture routes in that policy before delivery. The
complete surface is 25 route records and 26 method/path pairs, including
audio content GET/HEAD and the five ingest routes.

After installing the accepted plugin, reconnect long-lived MCP clients and
inspect fresh HTTP discovery. The existing 18 Note tool
names remain; cached schemas may still reject the new audio/source fields.

The destination selector affects **new captures**. Existing captures remain bound
to their own site and actor. Choosing **Keep on this device** does not cancel
older queued deliveries. Restored material starts unassigned; review a capture
in Recent and explicitly confirm its destination. Reconnecting the same account
renews its credential without retargeting its captures. Do not reuse a personal
WordPress account password in place of an Application Password.

Recent shows protected-local, queued, uploading, accepted and needs-attention
states. Open an entry to inspect text, exposed context, media and its destination.
An accepted Note can be opened using the server's verified, same-origin HTTPS
link. Network failures retry with the same capture identity and frozen request;
changing accounts does not change that identity. A purged server Note is not
silently recreated. A conflicting annotation remains local for review.

## Voice and screenshots

Voice notes preserve the original mono PCM16 WAV, up to five minutes and 120 MiB.
Original audio is playable in Capture and in authorized Pandatask Notes. No
transcription service is required. Authenticated, bounded Range requests support
server playback; audio is not embedded into ordinary MCP or Note JSON responses.

Recording is encrypted while it is being captured. After interruption, verified
complete chunks can be recovered as a visibly interrupted recording; a truncated
or unauthenticated tail is not invented as audio. Recovered/finalized recordings
remain available for explicit Save or Discard. Several recovered recordings are
presented in turn. Keep a backup of material you need before clearing local data.

The camera button shows its choices in the same row: **Save**, **Mark up**,
**+ Text** and **+ Audio**. It does not open the editor until a saved screenshot needs an
annotation. Use Left/Right, Home/End and Enter to choose; Escape closes the
palette and returns focus to the camera. Clicking elsewhere or leaving Capture
dismisses it. The expanded editor has camera and microphone controls next to
Save, with visible Enter/Shift+Enter hints.

Capture 0.1.2 hides the widget, asks the XDG ScreenCast portal for monitor
access, takes one native PipeWire frame per granted display, and stops every
stream before showing its own frozen-screen selection overlay. It does not
launch Spectacle. The first capture normally shows the system screen-sharing
chooser; select the display(s) you need. When the portal grants persistent
permission, a single-use restore token is kept in a separate OS keyring entry
and replaced after use. If the vault or permission reuse is unavailable, the
normal chooser appears again. Permission can be revoked through the desktop's
screen-sharing/privacy controls. No continuous recording or background capture
is started by login autostart.

Drag and release to capture a rectangle. Escape, right-click, the Cancel button
or closing the overlay cancels without saving. Keyboard users can move the
crosshair with arrows, press Space to start, arrows to extend, and Enter to
capture; Shift moves ten logical pixels, and R resets the rectangle. A click
alone does not save a full-screen image. The widget returns after saving or
cancellation. The overlay also cancels after five minutes or a display topology
change. Screenshots with text/audio use the same overlay and durable annotation
flow.

A rectangle stays within the display where it starts. Selection across multiple
displays is not stitched. Independent displays and scaled image coordinates are
handled separately; ambiguous or changed display mappings fail safely. The first
version supports mapped packed BGRA/BGRx/RGBA/RGBx PipeWire buffers, up to eight
granted monitors and a combined 256 MiB native frame budget. Unmapped DMA-BUF-only
sources and frames requiring crop/rotation metadata interpretation are unsupported.
Native buffers stay outside the webview; the cropped
PNG passes through sealed anonymous memory directly into encrypted storage,
without a plaintext temporary file. Output PNGs remain bounded to 64 MiB.
In 0.1.8, the GTK selector accepts the actual fullscreen size and checks it
against the logical monitor dimensions. A compositor that leaves a small preview
window produces an unavailable result instead of accepting misleading coordinates.
Actual compositor placement, portal grant reuse and drag behavior still need
attended checks.
The permission/lifecycle contract follows the
[ScreenCast specification](https://flatpak.github.io/xdg-desktop-portal/docs/doc-org.freedesktop.portal.ScreenCast.html).

Screenshot + text and Screenshot + audio keep the screenshot and its annotation in one logical Note. A late
annotation is a versioned addition; a changed server revision needs review.

Pandatask images remain limited to 5 MiB, 8,192 pixels per edge and 32 million
pixels. Larger desktop originals stay protected locally. Recent offers an
explicit **Create smaller upload copy** for supported PNG originals: a new PNG
of at most 2,048 pixels per edge and one million pixels, with new capture/asset
identities. Completed text/voice annotations are included in that new capture;
the original group is retained. Finish or discard an unfinished annotation first.
The copy starts local-only and needs deliberate assignment. A flattened group
that cannot fit one bounded backup part is rejected while its originals remain
exportable as separate records. Interlaced/animated
PNG repair is unsupported; backup export still retains the original.

## Backup and local retention

Settings → Recovery creates a password-protected **backup folder** containing
`manifest.pcrs` and numbered `.ccra` parts. Keep the entire folder and password.
The manifest includes a snapshot of all local captures and the protected ordinary
draft. Each part is bounded; collections may exceed 128 MiB in total. Backup
passwords are not stored. Do not edit, rename or omit numbered parts.

To restore, select `manifest.pcrs` inside the backup folder, or explicitly choose
a legacy `.ccra` archive. Authentication, hashes and topology are checked before
the first mutation. An interrupted storage import reports partial progress;
re-import the same set to resume without changing stable capture identities.
An existing draft wins over an incoming different draft. The backup draft stays
in the backup for a restore into a fresh empty profile. A backup excludes account
passwords and the OS vault key; imported captures require destination assignment.

If the original vault key is missing or mismatched, the original files stay intact.
Quit any running Capture instance, then use the supplied recovery launcher:

```sh
/path/to/desktop/scripts/recover-linux.sh $HOME/.local/bin/pandatask-capture
```

It records a separate recovery profile ID and starts a separate data/config/key
namespace. Import the backup there. Use the same recovery launcher to reopen it;
the normal launcher continues to select the original profile. Advanced use is
`pandatask-capture --recovery-profile UUID`. This cannot decrypt an old spool
without its key or recover material absent from a verified backup.

Settings reports database, encrypted-media and recoverable-recording disk use.
Only captures with a verified Pandatask acceptance receipt offer **Free local
space**. Removal requires confirmation and respects related annotation guards.
It changes only this device's copy. Note JSON export contains metadata, not media
originals; server backups must include both the database and protected media root.

## Screenshots in a composing note

In the expanded Write view, the camera attaches one screenshot to the current
draft. Click it again to replace the image, or use the attachment row's remove
button to keep only your text. Save note (or Enter) submits one capture with both
text and screenshot; image-only drafts are also valid. Cancellation keeps the
existing draft. The smallest widget size can scroll; larger remembered sizes
leave more writing space.

The unfinished image is encrypted and local-only. It is hidden from Recent and
cannot be assigned or delivered separately. Save authenticates the image, writes
the final capture and rotates the composing slot in one transaction. A lost
response is retried with the same capture ID. Recovery Sets include the image;
restoring into a nonempty draft reports a conflict and keeps the incoming image
as a visible protected-local capture. The compact screenshot palette retains its
standalone screenshot/text/audio behavior. Voice notes remain separate captures.

The local database is at version 14 since Capture 0.4.0, which added formatting;
0.3.0 brought version 13 with tasks as a destination. Older versions refuse to
open a newer database, so going back to 0.3.0 or earlier takes the copy of the
data and configuration folders made before the update as well as the older
version: installing an old version alone does not change the data back. Keep the
newer folders until you have what you need from them. Keyring credentials are
unchanged.

## Marking up a screenshot

**Mark up** on the camera's row takes a screenshot into the current draft and
opens it for marking. **Mark up** beside an attached image does the same for one
that is already there. The panel grows for as long as the picture is open, as far
as the screen allows, and then returns to its own size.

There are five marks: an arrow, a box, words, a highlight and a blur. Undo, or
Ctrl+Z, takes back the last one. Closing the panel keeps the marks; any toolbar
button brings them back. They exist only in the open editor, so quitting Capture
loses them and leaves the draft with its plain screenshot.

Without a pointer: Tab to the picture, move the cross with the arrow keys (with
Shift for one pixel at a time), press Enter to start a mark and Enter again to
finish it. Escape starts it over.

**Done** draws the marks into the picture and puts it in the place of the plain
one, which is deleted from the device. A blur keeps one mean colour of what it
covers and draws a frosted patch in that colour. It is part of the picture from
then on, and neither Capture nor Pandatask holds what was there. The marked
picture is encrypted and sent like any other screenshot. It is never written to
disk unencrypted.

## Linux installation and removal

Build separately from the WordPress plugin:

```sh
cd desktop
npm ci
npm run bundle:appimage
```

The bundle step writes the AppImage under
`desktop/src-tauri/target/release/bundle/appimage/`. A self-built AppImage
is unsigned, so the installer refuses it until you sign your own build with
your own key as described in [RELEASING.md](../desktop/RELEASING.md):
replace the pinned public key, run `npm run sync:identity` so the
installer's embedded fingerprint follows it, and sign the AppImage.

For a signed release, take `install-linux.sh` and
`release-public-key.pem` from the tagged source tree
(`desktop/scripts/` at the release tag), not only from the download
folder. The installer refuses a public key whose fingerprint differs from
the one embedded in the installer, verifies the detached Ed25519
signature, and only then copies anything. A downloaded installer may
have lost its execute bit; run `chmod +x install-linux.sh` on the
downloaded copy, or invoke it with `bash install-linux.sh`. Verify the
download against the release `SHA256SUMS` first, then install:

```sh
./scripts/install-linux.sh --appimage /absolute/path/Pandatask-Capture.AppImage \
  --signature /absolute/path/Pandatask-Capture.AppImage.sig --version 0.4.1
```

The installer stores immutable version directories under
`~/.local/share/<appId>/releases` (the app ID from `desktop/identity.json`), a current pointer, a launcher
under `~/.local/bin`, and a desktop entry. Autostart is enabled by default and
shows the widget after login. Pass `--no-autostart` to opt out. Starting hidden is
a separate opt-in preference; launcher and granted shortcuts remain recovery
routes when a tray is unavailable. XDG directory overrides are respected.

The installer checks ownership hashes, rejects replacement of unrelated or
modified launch files, and serializes install/uninstall. Reinstalling an older
verified version selects that retained release. It does not remove captures,
preferences, credentials or old releases. `uninstall-linux.sh` removes only its
unchanged managed launcher entries and pointer. `--root /absolute/test-prefix`
provides an isolated installation fixture without changing the real home.

On KDE Wayland, the built-in KWin adapter normally handles pinning and widget
window hints. If KWin scripting is unavailable, import the supplied exact-app
KWin rule (`desktop/linux/<appId>.kwinrule`, named after the app ID in
`desktop/identity.json`) through Window
Rules if needed. The matcher covers the application ID and the observed GTK
class `pandatask-capture` (including its X11 capitalization). Detect the
candidate's class before accepting the rule. It
requests keep-above/all-desktops initially, without forcing dimensions or focus;
remove that named rule to undo it. Fullscreen behavior and system dialogs are
separate acceptance cases. Other Wayland compositors may decline stacking.

The packaged client selects native Wayland on KDE/Wayland before GTK starts,
overriding linuxdeploy's forced-X11 hook. Other desktops retain their existing
packaging default. For compatibility, launch with
`PANDATASK_CAPTURE_GDK_BACKEND=x11 pandatask-capture`; `wayland` explicitly selects
native Wayland, and `auto` follows the session with an X11 display fallback.
This per-app environment choice changes no desktop-wide setting. GTK AppImage
compatibility across other distributions remains a separate acceptance case.

Automatic desktop updating remains disabled until a separate Pandatask Capture
signing key and published update channel are accepted. The client does not
use any other product's update authority. The existing Firefox add-on and its signed automatic
updates remain independent. Capture's entire source/build tree is excluded from
WordPress plugin ZIPs.

See the [API contract](desktop-capture-api.md) and
[recovery format](../desktop/RECOVERY_FORMAT.md).
