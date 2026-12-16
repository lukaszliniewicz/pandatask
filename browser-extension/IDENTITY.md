# Add-on identity ownership

The canonical add-on identity lives in `identity.json` in this directory: the extension ID, the Firefox update URL and the base URL that serves signed updates. `manifest.json` repeats the ID and update URL because a manifest cannot read another file. The packaging script, the shared-file check and the add-on tests fail if the two disagree. Update both files together.

The ID can never change for existing installs: Firefox refuses an update with a different ID, and the update feed is keyed by it. The update URL can change. Firefox reads it from the installed version's manifest, so one signed release, published through the old feed, whose manifest names the new URL moves every install that takes it to the new feed. The old feed must keep offering that release for as long as old installs may still check (dormant installs have no deadline; keep it for at least a year).

Signing is tied to the add-on's record on addons.mozilla.org, whose ownership can be transferred between Mozilla accounts there. Whoever holds that record and whoever serves the update feed control updates for every existing install, so both must stay under deliberate, recoverable ownership.

- Owner of the Mozilla account that holds this add-on's signing identity: the maintainer's Mozilla account, which holds the add-on record that signed every release so far.
- Owner of the host named by the update URL in `identity.json`: the maintainer. The feed moves from today's host to a protected `firefox-updates` branch of the maintainer's public GitHub repository, with the signed files as release assets and their SHA-256 hashes in the feed, through one transitional release as described above.
- Who may request a new signing or publish an update: the maintainer. The maintainer keeps the recovery codes offline.

Change `identity.json` only as part of that transitional release, and keep the old feed offering it for at least a year.

## The maintainer's build keeps its identity

The `identity.json` in the maintainer's own build holds the identity every existing install depends on. Keep it unchanged there outside the transitional release above: existing installs update only while the ID stays the same and the update URL they hold still answers, so an accidental edit silently breaks updates (and stored settings) for everyone who already has the add-on. The transitional release updates the expected values in the same change.

## Forking: set your own identity

A fork needs its own identity, never the maintainer's:

1. Register your own Mozilla signing identity and choose your own add-on ID.
2. Serve signed updates from a host you control over HTTPS, and note its updates feed.
3. Set `id`, `updateUrl` and `xpiBaseUrl` in `identity.json`, keeping `updateUrl` equal to `xpiBaseUrl` plus `/updates.json`, and repeat the ID and update URL in `manifest.json`. Run `node scripts/sync-addon-shared.mjs --check` to confirm the pair agrees.
4. Fill in the ownership entries above for your account and host before publishing anything.

## The public tree placeholder

The public source export (`scripts/public-tree/export.mjs`) replaces `identity.json` and the manifest identity with placeholders: the ID becomes `pandatask-quick-capture@example.invalid`, `updateUrl` and `xpiBaseUrl` become empty, and the manifest loses its `update_url` entirely, so a build from the public tree never contacts an update host. An unsigned local package still builds with the placeholder, but signed-release preparation (`scripts/firefox-addon-release.mjs`) refuses to run while it is in place and names `browser-extension/identity.json` as the file to edit.
