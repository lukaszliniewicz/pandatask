# Pandatask Quick Capture

Manifest V3 add-on, version 0.8.1, for Chromium 127+ and Firefox desktop 140+.
Connect any WordPress site running Pandatask 1.6.0 or later. Its REST API must be
available at `/wp-json/pandatask/v1/` below the site root. The add-on is distributed
separately from the WordPress plugin ZIP. The local ZIP is unsigned. Permanent
Firefox installation uses a Mozilla-signed, self-distributed XPI. Firefox checks
the update URL declared in `manifest.json` for newer signed versions.
Ownership of the signing account and update host is recorded in `IDENTITY.md` in
the source tree. See `PRIVACY.md` for what the add-on stores and sends.

## Notes

Choose **Note** in the toolbar popup, or **Keep a Pandatask note…** in the right-click
menu, to keep text, a passage, sources or images. The main text field starts empty
for your context, ideas or instructions. Selected text appears in a separate visible
preview; **Show full passage** expands a read-only field containing the complete
captured passage. **Keep selected text** saves it as a source excerpt, independently
of your own text. You can save a passage without adding context. A page without a
selection opens an empty field; its URL and title are kept as source metadata.
The saved note's title comes from its text or source. Notes start **Only me**. Linking a
project or task preserves that audience. Choosing a board deliberately makes the
new note readable by that board's members. A saved note's audience cannot be changed;
publish a separate board snapshot from Pandatask when you want to share it.

In the main field, `/sb`, `/sp`, `/st`, `/c` and `/i` (or `/ai`) open keyboard
selectors for board, project, task, category and agent instructions. **Add details /**
opens the same command menu; the audience button opens board choices. Confirmed
details appear as removable chips. Instructions are stored separately from your
note text; saving does not start a model. Enter confirms a choice and returns to
the text. **Ctrl/Cmd+Enter** saves.
Notes have no deadline or priority; use Task mode for actions.

**Sources** shows the page and any clicked reference. You can omit those links.
The selected-passage section says explicitly whether that passage will be saved;
uncheck **Keep selected text** to omit it. Editing the main field changes your own
text without altering the captured passage. Paste an image, choose a PNG/JPEG/WebP file with
**Add image**, or explicitly capture the original page's
visible viewport. Images are limited to 5 MiB each and 20 per note. A clicked link
or image can be kept as a separate source. Screenshot capture requires the original
page to remain active and may be unavailable on browser-protected pages.
Staged images show a preview and an editable alternative-text field before saving.
Saved alternative text can also be edited in Pandatask without replacing image bytes.

Note drafts and pending saves are kept in this profile's IndexedDB, separated by
site and account. After 30 days a draft is flagged in the popup's unfinished notes
list with its age and a **Delete** action; nothing is deleted silently because of
its age. Reopening resumes a matching draft. **New note**
keeps the previous unfinished capture; **Unfinished notes** offers Resume and an
explicit Discard action. After an uncertain response, **Retry note capture** sends
the unchanged request. Confirmed images are checkpointed so retry can finish a
partial upload. A receipt identifies the saved note and version. Browser storage
can still be lost through profile deletion, extension removal or browser cleanup;
local drafts are not a backup of saved notes.

A definitive rejection offers **Repair remaining request**. If the note was already
saved, its ID stays visible and repair continues with only its unfinished images;
**Continue without remaining images** deliberately discards that local remainder.
Network failures and lost receipts remain frozen for an unchanged retry. Repair
replaces the local intent atomically, so a failed local write keeps the previous
recovery record. Opening an accepted note uses the server's returned link.

The popup requests 500 pixels of width and the browser's available height up to
600 pixels, the toolbar-popup limit in both Chromium and Firefox. The entire form,
including its save buttons, scrolls together. **Ctrl/Cmd+Enter** saves from any field
when a command menu is closed.

## Tasks

Open the toolbar popup on a page. Its title comes from the selection, or the page
title. Add a note, choose **My Inbox** for later triage or a writable board, and
choose whether to include the page link and selection. Preview the selected text
before capturing. **Save to** supports typing to filter boards; choose a result
with a click or the arrow keys and Enter. **Task details** stays collapsed unless
restoring a draft that uses it. It contains a due date, Low/Normal/High/Urgent
priority and an optional searchable project. Projects belong to the chosen board;
parent/child paths distinguish nested projects. Changing boards clears the project.

Priority works for Inbox captures too. The current Inbox API does not accept due
dates or projects, so choose a board for those details. An entered due date is kept
when switching to Inbox, and capture asks you to choose a board or clear the date
rather than silently dropping it. If a saved project is unavailable, explicitly
choose a replacement or **No project**. Browser-protected pages may block selection access; you can
still write a task or capture an available web link.

Notes and quotes become escaped HTML compatible with Pandatask's rich editor.
Selections and notes are limited to 20,000 characters each; selection truncation
is displayed. The popup follows the browser's light/dark appearance.

One edited toolbar draft is saved locally. Reopening on the same page with the same site
and account restores it; editing a different page replaces the previous draft.
Drafts are not restored after 24 hours, and expired stored drafts are cleared on
the next successful connection. **Reset draft** clears the local draft. A capture
confirmation is kept with its draft, so reopening shows the receipt. **Capture
another** explicitly starts a new capture.

Unchanged retries reuse a saved idempotency key for 24 hours, matching the server's
replay window. After an uncertain result, retry without editing the request.
Editing it, resetting the draft or retrying beyond 24 hours starts a new request;
check Pandatask first if the previous capture may have succeeded.

## Keyboard commands

In the Task title, task's Your note, or main Note field, type `/` at the start or after a space.
A small command menu opens with keyboard focus. Type a command, press Enter,
then type or use the arrow keys to choose a value and press Enter again.

| Command | Opens |
| --- | --- |
| `/p` | Low, Normal, High or Urgent priority |
| `/sb` | Board search, including My Inbox |
| `/sp` | Project search with parent/child paths |
| `/d` | Today, Tomorrow, In one week, No due date, or a typed `YYYY-MM-DD` date |

Those four commands apply to tasks. Notes offer `/sb`, `/sp`, `/st` (task search),
`/c` (category) and `/i` or `/ai` (instructions). Linking a project in a private
note does not require choosing a shared board.

You can include a search term: `/p high`, `/sb Events`, `/sp Spring` or
`/d tomorrow`. Enter opens the matching editor, then Enter confirms the value.
For a project in Inbox, the menu first asks for a board. Choosing a due date
in Inbox also asks for a board before saving that date; clearing a due date
does not require one. Choosing a different board clears the old project.
Reconfirming the current board keeps its project. Relative dates use the
browser's local calendar, and invalid or out-of-range dates cannot be selected.

After confirming, focus returns to the original text and cursor position.
Escape cancels a value editor without changing that field. In the initial
command menu, Escape inserts the command text literally, so paths and ordinary
slash text remain possible. Pasted text, URLs and input-method composition do
not open commands. Tab leaves the menu and continues through the form.

**Ctrl+Enter** (or **Cmd+Enter**) captures the finished task with normal form
validation. Enter or Ctrl/Cmd+Enter inside an open command menu cannot capture
a task. The menu's unfinished input is temporary; confirmed values use the
existing local draft and retry behavior.

## Right-click capture

The context menu has two actions: **Create a Pandatask task…** and
**Keep a Pandatask note…**. Both work on pages, selected text, links and images.
The add-on opens its native toolbar popup over the current page directly in the
chosen mode, without asking you to choose Task or Note again. Selection comes from the menu click, so
switching tabs or changing the selection afterwards cannot change the capture.
This also avoids reinjecting a script to retrieve text from the clicked frame.

| Entry point | Initial content and sources |
| --- | --- |
| Toolbar on a page | Task/Note choice; page URL and current selection are available |
| Right-click with selected text | Chosen mode; Note keeps the passage separately as a source excerpt, Task can include it as a quote |
| Right-click on a link or image | Chosen mode; clicked reference and original page are kept separately |
| Right-click on a page without selection | Chosen mode; empty Note text with the page as a source |
| Toolbar on a browser-protected page | Manual text entry and any available web link; selection/screenshot access may be unavailable |

Choose a destination, add a note and press **Capture task** to save. Opening the
popup does not create a server-side task or navigate away from the original page. Each right-click capture has its own
local draft and retry key and does not overwrite the toolbar draft. Reopening the toolbar popup on that tab and page
resumes an unfinished menu capture. A confirmed capture no longer overrides a
fresh toolbar opening. Reopening its existing capture window shows its saved
receipt. Task menu capture data expires after
24 hours without edits; expired records are removed when another right-click
capture is opened or an expired capture is reopened. Forgetting the connection
removes staged right-click data; Notes already kept in their composer remain
available. The selection limit remains 20,000 characters.

Selections and source titles are clipped at Unicode code-point boundaries; emoji
cannot become invalid JSON at the limit. Frame selections retain both the parent
page and the frame URL when they differ. Expired context records are cleaned
before writing a new capture, including when storage is near its quota.

Once a Note is kept in its composer, its draft is kept until saved or discarded and
is flagged after 30 days as described above. The main text,
source snapshot and confirmed command choices survive reopening; an uncertain
save stays unchanged until it is retried or an explicit new note is started.

The `contextMenus` permission enables these actions. No additional access to
all browsing tabs is requested. Browser-owned pages may not offer these menus.
The background uses [the documented Chrome/Firefox MV3 fallback](https://developer.mozilla.org/en-US/docs/Mozilla/Add-ons/WebExtensions/manifest.json/background):
a Chrome module service worker and Firefox module event page. Listeners register
synchronously, and only user clicks prepare captures. The popup is opened before
any asynchronous work loses Firefox's user gesture; its private extension message
handshake waits for the source snapshot to be saved. The website cannot request
that snapshot. No form or extension credentials are injected into the website.
If the browser declines automatic popup opening, a **1** badge and a “Capture
ready” tooltip tell you to click the toolbar icon; the source is still saved.
See [Firefox popup opening](https://developer.mozilla.org/en-US/docs/Mozilla/Add-ons/WebExtensions/API/action/openPopup)
and [Chromium popup support](https://developer.chrome.com/docs/extensions/reference/api/action#method-openPopup).

## Install for development

**Firefox:** In the intended browser profile, open
`about:debugging#/runtime/this-firefox`, choose **Load Temporary Add-on**, and
select `manifest.json`. Temporary installation is a development workflow; it does
not replace signing or testing the normal install consent prompt. Firefox removes
temporary add-ons at restart; do not rely on that installation for durable drafts.
This manifest
has a stable Firefox ID and declares the data transmitted to your configured site.

**Chromium:** Open the browser's extension manager, enable **Developer mode**,
choose **Load unpacked**, and select this directory. An embedded Chromium browser
must explicitly support extensions; Chromium rendering alone is insufficient.

## Connect and disconnect

Open **Settings** and enter the WordPress site root URL, your username, and a
dedicated, revocable WordPress Application Password. Include a WordPress
subdirectory if applicable. Use HTTPS; HTTP is allowed only for localhost and
127.0.0.1 development. Use the canonical URL, since redirects are rejected.

**Save and test** requests access to that site's protocol and hostname and verifies the writable
board response before saving. A failed replacement leaves the old connection
intact. Credentials are kept in extension-local storage, not sync storage. They
are sent only to your configured site through HTTP Basic authentication, without
browser cookies. No credential encryption or password-manager integration is
claimed. Do not use your ordinary login password. The settings page never shows the
saved password back to you: leaving the password field blank keeps the saved
password, and typing a new one replaces it.

Saving sends your task or note text and the selected sources, passages or images
you choose to include to that site. There is no telemetry or automatic background capture.
**Forget connection** removes credentials and task drafts, revokes host access for
that site where your browser allows it, and keeps unfinished notes. If revocation
fails, the settings page says so and you can remove the access in your browser's
add-on settings. Select **Also discard unfinished notes for this account** to
remove those notes from this device after confirmation. Reconnect the same site
and account to resume retained notes. Revoke the Application Password in
WordPress when you no longer need it.

Firefox's consent declaration covers authentication information, browsing activity
(the page URL) and website content (the page title and selected text), per
[Mozilla's data taxonomy](https://extensionworkshop.com/documentation/develop/firefox-builtin-data-consent/).
Host access covers all paths and ports for that protocol and hostname, not just a
WordPress subdirectory. The add-on sends API requests only to the configured URL.
See [Firefox match-pattern limitations](https://developer.mozilla.org/en-US/docs/Mozilla/Add-ons/WebExtensions/Match_patterns).

## Development checks and packaging

From the repository root:

```sh
npm run lint:addon
npm run test:addon
npm run shared:check
npx --yes web-ext@10.7.0 lint --self-hosted --source-dir browser-extension --ignore-files eslint.config.mjs README.md PRIVACY.md IDENTITY.md identity.json
npm run package:addon
npm run preview:addon
```

The ZIP in `dist/browser-extension/` contains only the allowlisted runtime files,
icons, this guide and `PRIVACY.md`. It is unsigned. The HTTP preview at
`http://127.0.0.1:43189/popup.html` uses **simulated extension APIs, tasks and notes** and
synthetic credentials; it cannot prove installed-extension permissions, scripting,
storage lifecycle or Firefox runtime behavior. Never enter real credentials into
the fixture. `?mode=restricted` simulates blocked selection access; `?mode=context` shows a
simulated right-click capture form. `?mode=note-context` opens a note capture;
`note-page`, `note-link` and `note-image` cover the other source contexts.
`/preview.html?mode=note-context` displays an unchanged 500 × 600 popup inside a
labeled preview frame, so the simulation banner does not consume popup space.
`?mode=lost` simulates one lost save reply and `?mode=offline` rejects writes.
These fixtures supply no real native context menu or toolbar popover.

`shared/notes/` owns the capture protocol and IndexedDB store used by the app and
add-on. Run `node scripts/sync-addon-shared.mjs` after changing those modules;
the checked copies in this directory are generated runtime files. Build and
tests reject drift. Do not hand-edit the generated copies.

The add-on is licensed GPL-3.0-or-later, like Pandatask. See `LICENSE`.
