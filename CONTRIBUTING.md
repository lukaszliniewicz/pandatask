# Contributing to Pandatask

Pandatask is free software under the GNU General Public License version 3
or later (see [LICENSE](LICENSE)). Contributions are accepted under the
same licence.

## Getting set up

You need Node.js 22.13 or later, npm 10 or later, PHP 8.2 or later and
Composer.

```sh
npm ci
composer install
```

`npm test` and `npm run test:static-policy` run `scripts/i18n-pot.mjs`,
which needs WP-CLI 2.12.0. It uses `--wp-cli <path>` when given, otherwise
`PANDATASK_WP_CLI`, otherwise `$XDG_DATA_HOME/iarf-tools/wp-cli-2.12.0.phar`
(`~/.local/share/iarf-tools/wp-cli-2.12.0.phar` when `XDG_DATA_HOME` is
unset). CI installs the pinned phar and sets `PANDATASK_WP_CLI`.

## Building and testing

```sh
npm run build            # production assets into build/
npm test                 # the JavaScript and PHP unit and contract suites
npm run typecheck
npm run lint:js
npm run check:jsx
npm run check:cycles
npm run check:dead-code
npm run check:style-ratchet
npm run check:classes
composer phpcs
composer phpstan
composer syntax
npm run zip              # the installable plugin zip (pandatask.zip)
```

`npm run zip` runs the build, stages the plugin with
`composer install --no-dev`, and checks the archive contents. The browser
extension packages with `npm run package:addon`; the desktop client in
`desktop/` has its own setup in [desktop/README.md](desktop/README.md).

Please add a test on each side of a behaviour change (server and client)
in the exact shape the other side sends, and run the browser tests for
every surface you touch (`npm run test:visual`, `npm run test:axe` and
the per-surface UI suites named in `package.json`).

## Changing dependencies and licences

When `composer.lock` or `package-lock.json` change, regenerate the
third-party notices and commit the result:

```sh
npm run notices:generate
npm run check:notices
```

Do not edit `THIRD-PARTY-NOTICES.md` by hand. New dependencies must carry
a licence that can ship in a GPL-3.0-or-later package, and the notices
check in CI will fail until the file matches the lockfiles. The generator
reads the licence texts from the installed copies, so run it after
`npm ci` and `composer install`; it fails when a production package has
no licence or no licence text. `npm run check:licence-drift` additionally
verifies the build licence banners and the desktop notices against the
lockfiles.

## Style

- User-facing copy follows [docs/UI_SYSTEM.md](docs/UI_SYSTEM.md):
  sentence case, British English, one name per concept, and no internal
  codes (board slugs, status keys or plan codes) in what members see.
- Use the shared components in `src/components/ui/` and the design
  tokens; do not add raw colours. A running button uses its pending or
  busy state rather than the native `disabled` attribute.
- Keep PHP standards checks (`composer phpcs`) and PHPStan clean; the
  baselines in `quality-baselines/` and `scripts/baselines/` record
  existing debt and must not grow. See
  [docs/static-analysis-policy.md](docs/static-analysis-policy.md).
- Do not commit `build/` output or `pandatask.zip`; both are built from
  source.

## Sending changes

Open a pull request against the default branch with a short description
of what changed and why, the checks you ran, and screenshots for any
user-interface change. Keep each change to one concern where you can.
