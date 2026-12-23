# Pandatask Capture changelog

## Unreleased

- Writing, recent captures and settings now open in a panel of their own
  next to the toolbar. The toolbar keeps its size and place, stays usable
  while the panel is open, and the panel opens above or beside it where
  there is no room below. A screenshot hides both windows and brings back
  the ones that were open.
- The toolbar's window can only pass on clicks and show status. It has no
  access to captures, drafts, settings or the vault.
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
