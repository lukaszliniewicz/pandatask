# Standalone lane

One command:

```sh
npm run test:standalone
```

`run.sh` exports a committed ref (default `HEAD`, override with
`PANDATASK_STANDALONE_REF`) using `scripts/public-tree/export.mjs` into a
temp directory outside the repository, then runs `npm ci`,
`composer install` and `npm run zip` inside the export, so the public tree
proves it builds with no sibling repositories reachable. The zip is checked
again by name with `check:plugin-package` (no tests, SCSS sources or
development Composer packages, SA-13).

It then starts WordPress and MySQL from `docker-compose.yml` (images pinned
by digest there) under a Compose project named
`pandatask-standalone-<random>` on a free 127.0.0.1 port, installs the zip
through WP-CLI with `WP_DEBUG_LOG` on, and runs `smoke.mjs` (Playwright)
for WordPress alone and then with BuddyPress 14.5.7 (pinned version, zip
sha256 checked against the pin in `run.sh`) in each static install order.
Each pass creates an administrator and an ordinary member, exercises
create, open, comment, complete, note capture and work logging through the
interface, checks a signed-out visit (no board toolbar, no 401/403
requests), and fails on Pandatask PHP messages from
`wp-content/plugins/pandatask/` in `debug.log` while merely naming core or
BuddyPress lines. The BuddyPress pass also creates a group, assigns its
task to the member through the group's Tasks tab, and checks the
notification. The group Tasks tab must answer HTTP 200 for the group
administrator and the member, and a signed-out visit must redirect to the
BuddyPress no-access login (`wp-login.php` with `action=bpnoaccess`). It
finishes with the uninstall checks: delete with data removal off (data
stays), reinstall, delete with data removal on (no `pandat69_` tables or
Pandatask options, cron events, or BuddyPress rows).

## BuddyPress install orders

The BuddyPress pass proves the group Tasks tab on a fresh install (WordPress
7.1.3, BuddyPress 14.5.7) for three install orders, each in its own fresh
WordPress:

| Order | Sequence |
| --- | --- |
| `bp-group-pandatask` | BuddyPress, then the group, then Pandatask (the default order) |
| `bp-pandatask-group` | BuddyPress, then Pandatask, then the group |
| `pandatask-bp-group` | Pandatask, then BuddyPress, then the group |

`PANDATASK_STANDALONE_BP_ORDERS` selects a comma-separated subset, or `all`
for the default three orders:

```sh
PANDATASK_STANDALONE_BP_ORDERS=bp-group-pandatask npm run test:standalone
PANDATASK_STANDALONE_BP_ORDERS=all npm run test:standalone
```

Activating BuddyPress and its components through WP-CLI before any
`wp-admin` request leaves BuddyPress's first-install updater pending. Its
first admin request would then overwrite `bp-active-components` with
BuddyPress's default components, which do not include `groups`, switching
the Groups component off. The lane completes BuddyPress's own updater
(`bp_version_updater()`) before activating components, as the first
`wp-admin` visit would, so every order keeps the Groups component active
for the smoke.

Cleanup is a trap on exit: only this project's Compose containers, networks
and volumes are removed, plus the temp directory unless
`PANDATASK_STANDALONE_KEEP=1`. Nothing else on the Docker host is touched
and nothing is pruned.

`.github/workflows/standalone.yml` runs this same command in CI on push to
`main` and on demand. The developer summary is the "Standalone lane" section
of `docs/ui-testing.md`.
