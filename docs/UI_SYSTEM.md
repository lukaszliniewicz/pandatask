# Pandatask UI system

This is the reference for how Pandatask looks and behaves on screen, and every
change to the interface follows it. When a screen and this document disagree, the
screen is wrong, or this document is changed first, in the same branch, with the
reason.

## Principles

1. **Calm and dense enough to work in.** Pandatask is used for hours at a time. Flat
   surfaces separated by borders, one accent colour, no decoration that carries no
   meaning: no gradients, glows, decorative shadows, coloured side stripes or eyebrows.
2. **One way to do each thing.** One button set, one field, one menu, one dialog, one
   empty state. A component that needs a new variant gets it here first.
3. **Legible in both appearances.** Every text pair meets 4.5:1 and every interface
   boundary 3:1, in light and in dark, checked by `check:contrast`.
4. **The container decides, not the window.** The board looks the same inside the
   Network, a theme page or Focus mode at the same width.
5. **Plain words.** Sentence case, British English, verbs on buttons, no internal codes.

## Tokens

Components use tokens only. Raw colours, pixel font sizes and literal `z-index` values
are refused by `check:style-ratchet`. SCSS variables may alias tokens; they do not hold
values of their own.

### Colour roles

Colours come from Pandatask's own appearance tokens (`--pandatask-color-*`, light and
dark values in `assets/scss/base/_tokens.scss`, keyed on `data-pandatask-mode` on the
mount with System following `prefers-color-scheme`). Each role has one job.

| Token | Use it for | Never for |
|---|---|---|
| `canvas` | the page behind the board | cards, menus, inputs |
| `surface` | cards, rows, inputs, dialogs, menus | the page background |
| `elevated` | popovers and menus in dark mode, where `surface` would not separate | text |
| `sunken` | wells: hover and pressed rows, code, quiet chips, segmented track | large areas of text |
| `text` | body text, labels, menu items | text on an action fill |
| `muted` | hints, metadata, placeholder, icons beside text | the only cue for state |
| `border` | dividers and card edges (decorative) | control boundaries |
| `control-border` | the edge of inputs, selects, checkboxes, switches (3:1) | dividers |
| `focus` | the focus ring, nothing else | borders at rest |
| `action`, `action-hover`, `action-active` | primary button fills, selected segments, progress | text on surface (use `link`) |
| `on-action` | text and icons **on an action fill only** | anything on `surface`, `canvas` or `sunken` |
| `link`, `link-hover` | links and quiet buttons | fills |
| `selection`, `selection-text` | selected rows, mentions, the current day | hover |
| `disabled`, `disabled-text` | disabled controls | read-only values (they stay `text`) |
| `danger`, `success`, `warning`, `info` (+ `-surface`) | status text and icons on their surface or on `surface` | decoration |

The dialog backdrop uses `--pandatask-scrim`. Product-specific colours (status palette,
Gantt bars, flow lanes) are `--pandatask-*` tokens with a light and a dark value each,
declared beside the appearance tokens and listed in the contrast check.

### Status palette

Status is shown by a `StatusDot` and its label, never by colour alone. The palette has
six roles: `neutral`, `info`, `progress`, `success`, `warning`, `danger`. Each has a dot
colour at 3:1 against `surface` and a tint for pills at 4.5:1 for the label, in both
appearances. A custom state chooses a role or a hue; the hue is adjusted to meet the
same ratios in each appearance before it is drawn.

### Scales

| Scale | Token | Values |
|---|---|---|
| Spacing | `--pandatask-space-1` to `-6` | 4, 8, 12, 16, 24, 32 px |
| Radius | `--pandatask-radius-control`, `-surface`, `-pill` | 4, 8, 999 px |
| Shadow | `--pandatask-shadow-raised`, `-overlay`, `-dialog` | drag and sticky, menus and popovers, dialogs |
| Type size | `--pandatask-text-xs`, `-sm`, `-md`, `-lg`, `-xl` | 12, 14, 16, 20, 24 px (in rem) |
| Weight | `--pandatask-weight-regular`, `-strong`, `-heading` | 400, 600, 700 |
| Line height | `--pandatask-leading-body`, `-tight` | 1.5, 1.25 |
| Control height | `--pandatask-control-sm`, `-md`, `-touch` | 32, 40, 44 px |
| Layer | `--pandatask-layer-*` | `base` 0, `sticky` 10, `dropdown` 100, `popover` 200, `overlay` 300, `dialog` 400, `toast` 500 |

Cards and rows are flat with a `border`; shadow is for things that float (menus,
popovers, dialogs, a card being dragged). A sticky header gets `raised` only while
content scrolls beneath it.

Layers are relative to the board root, which creates its own stacking context. Modal
dialogs use the native top layer; menus and popovers opened inside a dialog render
inside that dialog, not in the document body.

## Typography

- Font: `--pandatask-ui-font-family`, the host body font when the host offers one, else
  the system stack. Everything inside Pandatask uses it, including portalled dialogs,
  popovers and the Mermaid stage. Monospace only for code and IDs in exports.
- Roles: task title in a dialog 24/700; page heading 20/700; section heading 16/600;
  body and controls 14/400; metadata and hints 12 or 14/400 in `muted`.
- Sentence case everywhere: headings, buttons, tabs, column titles, labels. No
  uppercase labels, no letter-spacing, no eyebrow above a heading. A heading that
  needs a qualifier gets a plain subtitle under it or a breadcrumb above it.
- Long text wraps; a single-line title truncates with an ellipsis on the text element
  itself and carries the full text in `title`. Never cut a word without an ellipsis.
- Numbers that line up (time, counts in tables) use `font-variant-numeric: tabular-nums`.

## Components

All live in `src/components/ui/`. Each is shown with every state, in both appearances,
on a fixture page that `test:visual` captures.

Style a button through its own class, never through the element (`.x button`). The board
shell resets buttons with `div.pandat69-container button` (0,1,2) so host themes cannot
restyle them, and that reset outranks any `.x button` (0,1,1) rule. `.x .x-action` (0,2,0)
wins.

**Button.** Variants: `primary` (action fill, `on-action` text), `secondary` (surface,
`control-border`, `text`), `quiet` (no border, `link` text), `danger` (danger text on
surface; filled only inside a confirmation, via the `filled` prop added for the
discard and delete confirmations, which already used a filled danger button). Sizes
`sm` 32 and `md` 40; 44 in narrow containers, driven by V-07 through a
`data-pandatask-touch` attribute on the board root or a touch class, using the
`--pandatask-control-touch` token; the container query itself is V-07's. States: hover, active, focus-visible ring, disabled (`disabled` fill, never
opacity alone), busy (label kept, spinner beside it, no width change). Icon-only buttons
require an accessible name and show it as a tooltip. One primary button per surface.

**Field.** Label above, hint under the label, control, error under the control in
`danger` with an icon. `aria-describedby` links hint and error. Mark whichever is the
minority, "Optional" or "Required", in the label in `muted`.

**TextInput, Textarea, Select, SearchInput, DateField.** Height `md`; 16 px text in
narrow containers so phones do not zoom on focus. Border `control-border`, radius
`control`, focus ring 2 px `focus` with 2 px offset. Placeholders are examples, never
labels. A textarea grows with its content up to a maximum, then scrolls. Inputs keep
their size whatever the host sets on `input` or `textarea` (the comment-box overlap of
December 2026 came from a host `min-height`).

**Checkbox, Radio, Switch.** 16 px boxes in a 24 px target (44 in narrow containers).
Switch is `role="switch"` with a track at 3:1 against its background and a label that
names the on state ("Show done tasks").

**SegmentedControl.** For two to five exclusive choices that change a view: board
views, report periods, Log and Report. Track `sunken`; the selected segment is `elevated`
with a `border` hairline and the `raised` shadow, so it reads in both appearances. With
five choices, labels show only in wide containers and segments are icon-only (still
named) in medium ones. In narrow containers, and for more than five choices, use a Select.

**Tabs.** For sections of one object (task form, board settings, board sections). Roving
focus with arrow keys; the selected tab has a 2 px `action` underline. In narrow
containers the strip scrolls; it never collapses into a menu.

**Disclosure.** One pattern: a full-width row with the section name at 16/600 and a
chevron that rotates; the row is the button. Used for every collapsible section in task
detail. A nested disclosure inside another disclosure's body uses the inline variant
(no border, 14 px row), added for the history and time-breakdown lists inside task
detail sections.

**Menu and Popover.** Surface `surface` (`elevated` in dark), border `border`, radius
`surface`, shadow `overlay`, 4 px inner padding. Items 36 px (44 narrow), `text` with a
`muted` icon, hover and keyboard focus `sunken`. A danger item sits last, after a
divider. Arrow keys move, Escape closes and returns focus to the trigger, ArrowDown
on the closed trigger opens the menu, and Tab closes it and moves on to the next
control after the trigger (Shift+Tab to the previous one).

The `Menu` component owns its trigger button and panel (`trigger` element, `label`,
`align`, optional controlled `open` and `onOpenChange` for callers that must keep the
menu open after a failed item action, and `defaultOpen`). `MenuItem` takes an `icon`
leading slot (an icon name or a node), an optional stacked `hint`, `danger`, `disabled`,
and `checked`: with `checked` set the item is a `menuitemradio` (a `toggle` item is a
`menuitemcheckbox` instead) and a checked radio shows a check at the end. Selecting an
item closes the menu and returns focus to the trigger unless `closeOnSelect` is false.
Type-ahead by first letter is supported. `MenuDivider` separates groups. A menu may
also contain a heading or a note using the `pandat69-ui-menu-heading` and
`pandat69-ui-menu-note` classes (used by the appearance menu), rendered inside the
menu panel without being items. The `Popover` component is the same surface for
non-menu content: it inherits the board font token and sets no font of its own, closes
on Escape and outside press, and portals into an owning dialog when opened inside one.

**Toast.** One region at the bottom of the board, announced through a persistent polite
live region. One line, an optional Undo, closes itself after 6 s (10 s with Undo) unless
hovered or focused. Every destructive action that can be reversed confirms with a toast
and Undo rather than a dialog. Mount `ToastProvider` once at the board root;
`useToast()` returns a function called as `toast(message)` or
`toast(message, { onUndo })` (an object with `message` and `onUndo` works too). At most
three toasts show at once; a fourth replaces the oldest. `duration: 0` keeps a toast
until it is dismissed, for review surfaces. Without a provider the hook is a no-op so
isolated components and fixtures do not crash.

Undo by keyboard: focus stays on the row or control that was changed, so the toast is
far away in the tab order. While a toast with Undo is showing, Ctrl+Z (Cmd+Z on macOS
and iOS) runs the newest Undo, unless focus is in an editable field (input, textarea,
select or contenteditable), where the key keeps its text undo. The toast shows "Undo
with Ctrl+Z" (the key name follows the platform), the Undo button carries
`aria-keyshortcuts`, and the announcement ends "Undo with Ctrl+Z." A shortcut Undo
leaves focus where it is; the button returns focus to the control that was focused
when the toast appeared, else to its board.

The announcer and the toast stack are portalled to `<body>` with
`data-pandatask-live-layer`, outside the board: board Focus mode, Kanban focus mode
and the phone project drawer make the rest of the page inert, and every such loop skips
that layer (`isLiveLayer` in `src/utils/liveLayer.js`), so toasts stay announced and
Undo stays usable there.

**ConfirmDialog.** For actions that cannot be undone. Title is the question ("Delete
this task?"), one sentence of consequence, buttons "Cancel" and the verb ("Delete").
Never `window.confirm` or `alert`. It is built on `Modal` without restyling it; the
primary button takes initial focus, and `tone="danger"` gives it the danger treatment
and starts focus on Cancel instead, so a permanent action is never one Enter away.
Call sites that run inside hooks cannot render a dialog, so `ConfirmProvider` (mounted
once beside `ToastProvider`) exposes `useConfirm()`: `await askConfirm({ title,
description, confirmLabel, tone })` resolves true or false and keeps the old
confirm-then-act flow. Without a provider it resolves false, so nothing destructive
happens by accident in an isolated mount.

**StatusPill, StatusDot, Chip.** Pill: dot plus label, 28 px high (32 interactive), 12 px
text at 600, radius `pill`, never breaks a word. Chip: `sunken` fill, 12 px, for project,
category and IDs; a chip is not a button unless it has a visible remove or menu icon.
Chips also take the six status tones (added because the dependency warning is a chip
that must stay distinct from a project chip); the default tone is the plain `sunken`
chip above.

**EmptyState.** Inside the area it describes, not a page of its own: one sentence that
says what will appear here, one action if there is a useful next step. No illustrations,
no jokes.

**DateNavigator.** Previous, "Today", next, and the current range as a button that opens
the date picker. Used by Calendar, Overview and Gantt. The range label has a compact
form for narrow containers (a short range string, or the `compact` prop); the work log
keeps its preset ranges, which the previous/next/jump model does not fit.

**Combobox.** People, tasks and mentions. Input plus listbox, `aria-activedescendant`,
results as you type with a 200 ms debounce, Escape closes the list only.

**Card.** `surface`, border `border`, radius `surface`, padding 12 or 16. Status on a
card is a StatusDot and label, not a coloured edge.

## Dialogs

- Sizes 480 (confirmations, short forms), 720 (task and project forms), 960 (task
  detail with side panel). Header with title and close button, scrolling body, sticky
  footer with the actions.
- Desktop dialogs have a fixed height for their size, so switching tabs does not resize
  them. Below 600 px they are full-height sheets with the close button always visible.
- Focus starts on the first field (forms) or the primary button (confirmations), but on
  Cancel in a danger confirmation or any dialog whose choices remove or stop something
  (the repeating-task delete dialog marks Cancel with `data-confirm-cancel`); it returns
  to the trigger on close. A view with no field starts on its first control ("Edit note"
  in the note view). Controls inside a closed disclosure do not count, and focus waits on
  the dialog frame only until content that can take it has arrived.
- A dirty form asks before it closes (Escape, Close, backdrop): "Discard your changes?"
  with "Keep editing" focused and "Discard".
- Escape closes the innermost thing first: a list, then a menu, then the dialog.
- Images open in `ImageViewer`, a wide dialog showing one image at a time, never enlarged
  past its own size. Left and right arrow keys move between images. A thumbnail is a
  button named after what it opens, and its open icon shows on hover and focus, or always
  where there is no hover.

## Form layout

- Label above the field, hint under the label, error under the field. Use the `Field`
  component; do not hand-roll labels, hints or errors in a form.
- 16 px between fields, 24 px between groups, from the spacing tokens. One column.
  Two columns only for paired fields (start and deadline, two dates), stacking in
  narrow containers (the container query on `pandatask-board`, the 600 px step).
- Each group of related fields is a `fieldset` with a `legend`, never a bare heading
  plus fields.
- Mark whichever is the minority: if most fields are required, mark the optional ones
  ("Optional"); otherwise mark the required ones. One rule per form, through
  `Field`'s `marker` prop.
- Choices of two to four options are a `SegmentedControl`; longer ones are radios, or a
  `Select` for long lists. A single yes/no is a `Checkbox` (with its `description` prop
  for helper text under it) or a `Switch` for an immediate setting.
- Buttons are right-aligned in the form footer: "Cancel" (secondary) first, the primary
  action last. A destructive action sits on the left of the footer, away from the
  primary. One label per verb ("Create task", "Save changes", "Move task", "Add entry");
  never "Submit", "OK" or "Save" alone on a button whose result is something specific.
  No two primary buttons in one footer.
- Verbs by what happens to the thing: "Create" makes a new top-level item, "Add" puts
  an item into an existing list, "Save changes" confirms edits, "Remove" takes something
  out of a list or detaches it, "Delete" destroys a stored item for good, and "Discard"
  throws away unsaved or local work (an unsaved note change, an unfinished capture
  held in the browser). "Discard" never names a stored item; "Delete" never names
  unsaved work.
- A form never has a different font size, control height or radius from its neighbours:
  the `ui/` components carry those; remove local overrides.
- The footer is the existing `.pandat69-form-actions`; inside a dialog the dialog makes
  it sticky. Do not add another footer mechanism.
- Filter rows (report, work log, notes) follow the same label and control rules, in a
  single wrapping row, with controls at the `md` height, nothing 16 px tall.
- Validate on submit and on blur after the first submit; focus moves to the first error,
  and a summary above the footer lists errors when there is more than one.

## Containers and responsiveness

- Container queries on the board root: narrow under 600 px, medium 600 to 1023, wide
  from 1024. No viewport breakpoints inside components.
- Narrow: touch targets 44 px, controls 16 px text, dialogs as sheets, rows on two lines
  (title first; status, deadline and waiting-on chip on the second).
- Everywhere: targets at least 24 px; no horizontal scroll except Kanban and Gantt,
  which scroll inside their own area.
- `prefers-reduced-motion`: no hover lifts, transitions or animated scrolling.

## Writing on screen

- British English, sentence case, no exclamation marks, no "Please".
- Buttons are verbs with their object when it helps: "Add task", "Log time", "Move".
- Status and confirmation text says what happened: "Task moved to Done." with Undo.
- Errors say what to do: "Enter a date as 12 Dec 2026." not "Invalid input".
- Never show slugs, IDs or internal names (`group_19`, `in-progress`); show the display
  name.
- Dates and times follow the site language through `Intl` (L-03): "12 Dec 2026",
  "Mon 14 Dec", "09:30".
- Terms follow the glossary in the improvement plan (D3).

## Checks

`check:contrast`, `check:style-ratchet`, `check:classes`, `test:visual` and `test:axe`
(see `docs/ui-testing.md`) measure this document. Baselines only shrink. A new component
or variant arrives with its fixture state, its contrast pairs and its screenshots.
