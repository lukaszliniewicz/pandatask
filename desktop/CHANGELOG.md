# Pandatask Capture changelog

## 0.5.0 (25 December 2026)

- The toolbar is a small circle with the pencil. The other buttons unfold beside
  it while the pointer rests on it, to whichever side has room. While a voice
  note is recorded, the circle is red, shows the time and stops the recording.
  Drag the circle to move it, up to the very edge of the screen. The space around
  it takes no clicks.
- Selected text becomes a note at once: press the pencil or the selection
  shortcut, and the passage is saved with its source while the panel stays
  closed and the keyboard goes back to what you were reading. For seven
  seconds the toolbar says "Saved" and offers Undo and Comment. Comment moves the
  passage into the panel, where you can write about it. If a note is already
  started there, it reads "Add to draft". The pencil stays in its place for the
  next passage.
- Pressing the pencil again on the same passage opens an empty note. The
  shortcut does not save the same passage twice in a row.
- The task button still brings selected text into the panel.
- Recent shows how each capture begins, and keeps the ones from the same page
  or document together.
- A passage from a PDF in Chrome carries the address of the PDF. Chrome tells
  other programs about its pages only when it was started with
  `--force-renderer-accessibility`.
- The title of a source is that of the page, also when a part of the page with
  a name of its own had the focus.
- The local database is the one of 0.4.0, so going back to 0.4.1 needs no copy.
- The line under a note names its source once, without a sentence about what
  stays saved.

## 0.4.1 (23 December 2026)

- Selected text is added to the note every time again. Since 0.2.0 the pencil and
  the task button often opened an empty note after the first selection, because
  the toolbar did not notice that the pointer had left and come back.
- Added text is shown from its first line. A small panel used to show only the
  line with its source.
- On KDE/Wayland, accessibility is asked only about the application whose window
  is in front. Another program that wrongly reports an active window can no
  longer hide the selection or its source. Without an answer from accessibility,
  highlighted text is still added for review, marked as unverified.
- On a busy computer, a check that runs out of time no longer refuses the
  selection. The text is added for review, marked as unverified.
- A started note or task can be thrown away with Discard, beside Save. It asks
  first, and removes the title and the attached image too.
- Button labels stay on one line.
- The local database is the one of 0.4.0, so going back to 0.4.0 needs no copy.

## 0.4.0 (23 December 2026)

- Notes and tasks can be formatted: bold, italic, links, lists and quotes. The
  Aa button under the text shows the tools, and the usual keys work: Ctrl+B,
  Ctrl+I and Ctrl+K, Ctrl+Shift+8 and Ctrl+Shift+7 for lists, and Ctrl+Shift+B
  for a quote. The text box shows Markdown signs; Pandatask shows the result.
- Shift+Enter goes on with a list or a quote while formatting is on. On an
  empty item it ends the list.
- Ctrl+Z takes back typing and formatting in every text box, and Ctrl+Shift+Z or
  Ctrl+Y brings it back. These keys did nothing before.
- Formatting needs Pandatask 1.9.14. An older plugin gets the same text with
  its signs.
- The local database changes again, so 0.3.0 and earlier refuse to open it. The
  advice under "Install" in `README.md` is the same: copy the data and
  configuration folders before updating.

## 0.3.0 (23 December 2026)

- Screenshots can be marked up before they are saved: arrows, boxes, words,
  highlights and blurs. Choose Mark up after the camera button, or beside an
  attached image. The marks become part of the picture, and the plain one is
  deleted, so what is blurred cannot be brought back.
- Notes can have a title.
- Capture can add a task to your Pandatask Inbox. Choose Note or Task in the
  panel, or use the new task button on the toolbar, which also takes selected
  text. A name is enough; details and one screenshot can go with it.
- Recent shows which captures were tasks, and opens the task in Pandatask.
- Each new capture carries the name of the computer, so captures from several
  computers can be told apart. Settings can change the name.
- Titles and tasks need Pandatask 1.9.13. With an older plugin they wait on
  the device until it is updated; other captures are sent as before.
- On KDE Plasma the toolbar reliably stays on top, and out of the taskbar,
  when Capture starts at login. Before, a slow start could miss that.
- The local database changes. Earlier versions refuse to open it, so copy the
  data and configuration folders before updating: see "Install" in
  `README.md`. Recovery exports with a title, a task or a computer name can
  only be imported by this version or later.

## 0.2.0 (23 December 2026)

- Writing, recent captures and settings now open in a panel of their own
  next to the toolbar. The toolbar keeps its size and place, stays usable
  while the panel is open, and the panel opens above or beside it where
  there is no room below. A screenshot hides both windows and brings back
  the ones that were open.
- The toolbar's window can only pass on clicks and show status. It has no
  access to captures, drafts, settings or the vault.
- The camera button shows its three choices in the toolbar's own row. The
  toolbar no longer grows for them, so it no longer moves at the bottom of
  the screen.
- On KDE Plasma the toolbar returns to its place after a screenshot, or when
  it is shown again after being hidden, instead of to the middle of the
  screen.
- The text box uses the whole height of the panel when it first opens.
- Paste an image into the panel to attach it to the draft, for example one
  you have marked up in Spectacle. A draft holds one image, so Capture asks
  before replacing it. Only pixels are kept, without the metadata of the
  application it came from.
- When a screenshot is too large for Pandatask, Capture says so at once and
  offers the smaller copy, instead of leaving it to be found in Recent.
- A screenshot whose protected file could not be put in place is repaired
  at once, as voice notes already were. Before, a note with such an image
  could not be saved until Capture was started again.
- Clicking the pencil while Capture's own panel has the keyboard opens the
  editor without adding text that was selected earlier somewhere else.
- Dragging the toolbar, or opening and closing its screenshot choices, no
  longer loses the selected text you were about to add.
- One slow answer from a busy KDE desktop no longer stops Capture from
  placing its windows and staying on top until it is restarted.
- When the protected draft cannot be opened, Settings and recovery can still
  be reached, and the panel can be closed and Capture hidden or quit.
- Starting a voice note brings back a hidden toolbar, so that a live
  microphone is always visible.
- Relicensed from MIT to GPL-3.0-or-later, so the desktop client shares
  the one licence of the whole public repository. Releases made before
  this change remain available under MIT. See `LICENSE` and
  `LICENSES/carlina-compass-MIT.txt`.
- Added the tagged, signed desktop release workflow
  (`desktop-capture-release.yml`; see `RELEASING.md`), with
  `scripts/sign-release.sh` and the local dry run
  `scripts/test-release-signing.sh`.
- Kept the hovered window reference while the pointer rests on the
  selection toolbar, gave each KWin source query call up to 250 ms, filled
  missing accessibility application or window names only from the same
  process, and told you in the draft when a selection's source is unknown.
