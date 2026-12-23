# Public-tree export

`export.mjs` builds the public source tree from a committed ref into a
directory you name. It never reads content from the working tree, so run
it on a commit, not on work in progress:

```sh
node scripts/public-tree/export.mjs /path/outside/the/repo/pandatask-public HEAD
```

The destination must be empty and outside the repository. Re-running the
checks against an exported tree works too:

```sh
node scripts/public-tree/export.mjs --check /path/to/an/exported/tree
```

## Rules

- `exclude.txt` is the public tree's own exclusion list, separate from
  the plugin zip rules in `package.json`. Internal documents, deployment
  scripts and server configuration, release and acceptance records, audit
  evidence and screenshots, built artifacts and the lanes that need a
  sibling private checkout stay in the private repository.
- The desktop client and the browser extension are part of the public
  tree (decision D10). This script enumerates the tree itself rather
  than using `git archive`, and `.gitattributes` no longer
  export-ignores `desktop/` (X03-02), so source downloads from the
  hosting site include the desktop source too. The desktop release
  workflow staged at `desktop/.github-workflows/release.yml` in the
  private tree is installed by the export at
  `.github/workflows/desktop-capture-release.yml`, the path GitHub
  runs; the staged copy itself is not exported (D09-03). In the public
  tree the installed workflow already sits in the ref and is kept.
- `workflows/release.yml` is a template. The export places a copy at
  `.github/workflows/release.yml` in the public tree, where it builds
  the plugin zip on a tag and attaches it to the release. The template
  is not enabled in the private repository.
- `workflows/standalone.yml` is a template for the standalone lane
  workflow (O-06). The export places a copy at
  `.github/workflows/standalone.yml`, where it runs
  `npm run test:standalone` on push to `main` and on demand. The private
  repository carries the same file at that path; keep the two in step
  (the standalone lane contract test checks they match). In the private
  tree a missing or unreadable template fails the export (X04-14). In
  the public tree the template directory is absent and the workflows
  already live at `.github/workflows/` in the ref; the export keeps them
  and says so on one line.
- Only this tooling (`export.mjs`, `exclude.txt`, `allowlist.txt`, the
  optional `private-patterns.json` and the workflow templates) is read
  from disk beside the script; exported content always comes from the
  ref. `private-patterns.json` holds the private content checks and is
  itself excluded from the export.
- The exported `package.json` is rewritten: script arguments naming
  excluded `tests/` or `scripts/` paths are dropped, and a script left
  with nothing to run (or one that only calls a removed script through
  `npm run`) is removed. The export and `--check` then fail if any
  remaining script names a source path missing from the exported tree,
  so `npm test` in the public tree cannot reference private files.

## Checks

The export fails when an excluded path is present, when a text file
contains a `/home/` path, a personal email address or an absolute or
escaping symlink, when a `package.json` script names a source path missing
from the exported tree, or when a file over 1 MiB is not a known asset
(the npm lockfile, and the coding-standards baseline, which names
relative paths only). In the private tree, where `private-patterns.json`
sits beside the script, it also fails on the maintainer name or a real
group name in a fixture, client identities, `iarf.net` hosts outside
allow-listed paths, SSH aliases and server accounts, private repository
names, and host appearance names or files. In the exported tree that file
is absent: the script prints one notice line and runs only the generic
checks above. It then prints `iarf` / `IARF` occurrence counts per path as
a report only, marking the allow-listed paths in `allowlist.txt`.

## Updating the public repository

Changes are made in the public repository, on branches with pull
requests, and carried into the private tree afterwards. The public
history is never rewritten or force-pushed on `main`.

1. Work on a branch of the public repository, open a pull request, and
   merge it when its checks pass.
2. In the private tree, carry the merged range over with
   `ops/import-public.sh <public clone> <from> <to>`. It leaves the files
   that only the private tree has alone and stops at a conflict.
3. Run `npm run i18n:pot`: the private tree has more translatable text, so
   its template is its own. Commit.
4. Prove the two agree with `ops/import-public.sh --check <public clone>
   <ref>`, which exports the private commit as described above and
   compares it with that public commit.

A workflow file changed in the public repository is copied by hand to its
place under `workflows/`, because the export writes it from there.

A change that has to start in the private tree goes the other way: export
the commit to a new, empty directory, run `--check` on it, apply it to a
branch of the public repository and open a pull request.
