# UI testing

The checks that guard Pandatask's appearance: token contrast, style debt, class usage, screenshots and axe. They run in the Quality workflow and locally through the scripts below.

Baselines are ratchets. Each one records today's debt, a check fails only when something gets worse, and a baseline may only shrink. Fixing a finding and running the update command removes its entry. Adding an entry needs `--allow-increase` and a review note in the change description.

| Script | Measures | Baseline |
|---|---|---|
| `npm run check:contrast` | WCAG contrast of appearance token pairs, light and dark | `scripts/baselines/contrast.json` |
| `npm run check:style-ratchet` | Raw colours, px font sizes, literal z-index values and `!important` per SCSS file | `scripts/baselines/style-ratchet.json` |
| `npm run check:classes` | `pandat69-*` classes used in `src/` but not defined in `assets/scss` | `scripts/baselines/classes.json` |
| `npm run test:visual` | Playwright screenshots of the quality fixture pages | `tests/visual/baseline/*.png` |
| `npm run test:axe` | axe-core WCAG 2.2 AA violations on the same pages | `tests/visual/axe-baseline.json` |

## Running and updating

```sh
npm run check:contrast
npm run check:style-ratchet
npm run check:classes
npx playwright install chromium   # once
npm run test:visual
npm run test:axe
```

Add `--` and `--update` to refresh a baseline, for example `npm run check:style-ratchet -- --update`. Every updater refuses to grow a baseline unless `--allow-increase` is also passed. `npm run test:visual -- --update` rewrites the images; review the image diff before committing them.

## What each check does

**Contrast** reads the light and dark values of the `--pandatask-color-*` roles from `assets/scss/base/_tokens.scss` and measures the pairs listed in `scripts/contrast-pairs.json`. Text pairs need 4.5:1 and interface pairs 3:1. A later packet adds a pair by adding an entry to that file. Failing pairs are printed with both colours and the ratio.

**Style ratchet** counts, per SCSS file under `assets/scss`, raw colours (hex, `rgb()`, `rgba()`, `hsl()`; custom-property definitions in `_appearance.scss` and `_tokens.scss` are excluded because they are the token definitions), pixel font sizes, literal `z-index` numbers and `!important`. It fails when any count in any file rises above the baseline.

**Classes** collects `pandat69-*` class names from string and template literals in JSX/JS under `src/` and compares them with the selectors defined in `assets/scss`. When a class string names exactly one `pandat69-*` base class, other tokens in it are checked as modifiers (`pandat69-button secondary` becomes `pandat69-button.secondary`). Template fragments that cannot be resolved are reported and skipped. Classes defined but never used are reported without failing.

**Visual** takes viewport screenshots (not full page) of the fixtures listed in `tests/visual/pages.json` (the source of truth for fixture names, queries and variants), served by `scripts/serve-quality-fixture.mjs`, in light and dark at 360, 768, 1280 and 1440 px. The page gets the global stylesheet, the host canvas background, `data-pandatask-mode` on `<html>`, a fixed clock (12 December 2026, 12:00 UTC), reduced motion, disabled animations and a hidden caret; capture waits until two consecutive frames are identical. Comparison uses a perceptual YIQ threshold of 0.1, which ignores anti-aliasing noise but not layout or state changes. A failure writes `<name>.actual.png` and `<name>.diff.png` to the ignored `tests/visual/output/` and prints their paths. The committed set must stay under 8 MB; check the current total in `tests/visual/baseline/` rather than quoting a size here. Baselines belong to headless Chromium on Linux; regenerate them on the CI platform if the set moves.

**Axe** runs axe-core with the WCAG 2.2 AA tags (`wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, `wcag22aa`) on the same fixtures, widths and modes, and prints violation counts by rule. Each violation is keyed by rule id and a normalised selector (`:nth-child` and `:nth-of-type` are removed so ordinary DOM changes do not churn the baseline). axe-core is a direct dev dependency, pinned to the version `@wordpress/scripts` already installs.

## Standalone lane

`npm run test:standalone` proves that Pandatask works on a plain WordPress site with no sibling repositories. It exports a committed ref with `scripts/public-tree/export.mjs` into a temp directory, runs `npm ci`, `composer install` and `npm run zip` inside the export (the zip build also runs the SA-13 package check), then installs that zip through WP-CLI on a fresh WordPress in Docker. Images are pinned by digest in `scripts/standalone/docker-compose.yml`; the project is named `pandatask-standalone-<random>`, publishes one free port on 127.0.0.1 only, and is removed (containers, networks and volumes of that project only) on any exit.

The passes run with `WP_DEBUG` and `WP_DEBUG_LOG` on and `WP_DEBUG_DISPLAY` off:

1. WordPress alone.
2. WordPress with BuddyPress, pinned by version with its zip sha256 checked before install, in each of three install orders, each in a fresh WordPress: BuddyPress then group then Pandatask (`bp-group-pandatask`), BuddyPress then Pandatask then group (`bp-pandatask-group`), and Pandatask then BuddyPress then group (`pandatask-bp-group`). Each order completes BuddyPress's own first-install updater before activating components, because the first admin request would otherwise reset active components to BuddyPress's defaults (which omit groups).

A Playwright smoke (`scripts/standalone/smoke.mjs`) covers each pass as an administrator and an ordinary member created by the lane: activate, a `[task_board]` page, create a task, open it, comment, complete it, capture a note, log a work entry, and, with BuddyPress, a group Tasks tab that must answer HTTP 200 for the group administrator and the member, plus a group task assigned to the member (which must notify them). A signed-out board visit must show no board toolbar and cause no 401 or 403 requests; a signed-out group Tasks visit must redirect to `wp-login.php` with `action=bpnoaccess`. After each pass, `debug.log` must have no PHP notice, warning or error from `wp-content/plugins/pandatask/`; core and BuddyPress lines are named in the output and do not fail the lane.

The lane ends with the uninstall checks (after the last BuddyPress order): delete with data removal off (tables and options stay), install again, then delete with data removal on and require no `pandat69_` table, no `pandat69_`/`pandatask_` option, no Pandatask cron event, and no Pandatask BuddyPress activity or notification rows.

```sh
npm run test:standalone                 # the one command; CI runs the same
PANDATASK_STANDALONE_REF=<ref> npm run test:standalone   # export a different committed ref
PANDATASK_STANDALONE_KEEP=1 npm run test:standalone      # keep the temp directory for debugging
PANDATASK_STANDALONE_BP_ORDERS=bp-group-pandatask npm run test:standalone  # one BuddyPress install order (comma-separated, or all)
```

Requirements: Docker with Compose, Node, npm, Composer, curl and openssl. The lane downloads only the pinned WordPress, MySQL and WP-CLI images, the pinned BuddyPress zip from wordpress.org (sha256 checked), and the npm and Composer packages needed to prove the public tree builds. The export uses a committed ref, so commit before running. `.github/workflows/standalone.yml` runs the same command on push to `main` and on demand; the public-tree export places that workflow in the exported tree.

## Limits

Screenshots prove appearance, not behaviour, and are tied to one rendering platform. Axe finds rule-based accessibility defects only: it does not prove keyboard operation, focus order or contrast that it cannot compute. The contrast check covers declared token pairs, not every colour combination a component may produce. Browser checks complement, and do not replace, `npm run check:a11y` and the interaction tests in `tests/*-ui.mjs`.
