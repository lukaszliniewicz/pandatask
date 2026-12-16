# Static analysis and code quality

This policy applies to the maintained Pandatask plugin, its React frontend,
browser extension and native HTTP MCP endpoint. The independent native client
under `desktop/` has its own locked toolchain and checks below. Use the committed Composer and
npm lockfiles. Install with `composer install` and `npm ci`; do not refresh dependencies as part of an unrelated
formatting or feature change.

## Required checks

| Check | Command | Required result |
| --- | --- | --- |
| PHP syntax | `composer syntax` | No failures in the plugin entry point, source, templates, tests, stubs or pinned provider PHP |
| WordPress standards | `composer phpcs` | No new findings against the reviewed baseline |
| Current PHP security rules | `composer phpcs:security` | Zero errors; this separate gate has no debt baseline |
| PHP types and control flow | `composer phpstan` | Zero findings at level 5 in the configured scope |
| Frontend types | `npm run typecheck` | Strict TypeScript checks pass |
| JavaScript, hooks, SCSS and add-on CSS | `npm run lint` | Existing strict checks pass |
| JSX correctness | `npm run check:jsx` | No new errors or warnings against the reviewed baseline |
| JS/TS circular imports | `npm run check:cycles` | Zero static import cycles |
| Unused JS/TS code | `npm run check:dead-code` | Zero Knip findings; the reviewed inventory is empty |
| Static accessibility | `npm run check:a11y` | Complete analysis with zero findings |
| Baseline gate behavior | `npm run test:static-policy` | Tests pass |
| Browser add-on behavior | `npm run test:addon` | API, draft/retry, permission-denial and popup/settings behavior tests pass |
| Notes browser behavior | `npm run test:notes-ui` | Parent-owned real-component Chromium checks cover recovery, metadata, conflicts, task actions, export, purge, mobile containment and keyboard focus |
| Shared capture parity | `npm run shared:check` | Generated addon runtime modules match canonical `shared/notes/` modules byte-for-byte |
| Application behavior | `npm test` | All included domain/model/contract tests pass |
| Native PHP MCP behavior and discovery | `npm run test:native-mcp` | PHP-only contract tests, catalog validation and fresh SDK discovery pass for every profile |
| Build and size budgets | `npm run build && npm run check:build-size` | Build passes within the recorded budgets |
| PHP dependency advisories | `composer audit` | No unresolved advisories |
| Frontend dependency advisories | `npm run audit:production` | No high or critical production advisories; assess lower severities individually |
| Dependency declarations | `npm run review:dependencies` | No unexplained findings |

`npm run check:static` runs the frontend static gates without rebuilding assets.
`lint:js` checks JavaScript through the WordPress wrapper; JSX/TSX is covered by
`check:jsx`, whose explicit ESLint configuration checks recommended correctness,
unused variables, JSX bindings and Hooks. Its report command fails on any current
warning or error. Do not treat a direct WordPress-wrapper invocation that reports
an ignored JSX file as completed JSX analysis.
`npm run check` also runs the application tests, build, size check and frontend
production audit. The PHP and MCP gates remain separate commands; passing the
root command alone does not establish their acceptance.

The Quality workflow runs the enforced checks on pushes and pull requests.
The minimum supported PHP version is 8.2. PHP syntax/security checks run on PHP
8.2 and 8.3. A local pass on a newer PHP
version does not replace that compatibility matrix. When CI cannot start, record
the reason and the local evidence separately; do not describe CI as passing.

## WordPress PHP coding standards

`phpcs.xml.dist` enables the complete `WordPress` standard, including Core,
Extra and Docs checks, over `pandatask.php`, `src/` and `templates/`. The text
domain is `pandatask`. Warnings are included in the baseline gate.

There is one deliberate naming exception: `WordPress.Files.FileName` is excluded
under `src/`, where Composer's PSR-4 loader requires class names and paths to
match. Keep that loader contract. This exception does not disable method naming,
documentation, SQL, escaping, input validation or other WordPress rules.

Existing camelCase APIs and formatting debt are recorded in the baseline.
New PHP code must follow the applicable WordPress rules. Preserve existing public
interfaces during cleanup; changing method names requires updating every caller,
callback and integration contract. Use tabs and WordPress spacing/documentation
conventions in new code. Avoid broad `phpcbf` runs across runtime behavior changes.

Review database findings by tracing identifiers and bound values. Custom-table
access and uncached transactional reads can be intentional. Any suppression must
be local, identify the exact sniff and explain the invariant. Do not silence all
prepared-SQL or direct-query checks, and do not adopt APIs newer than the declared
WordPress minimum without updating the compatibility contract.

Distinguish a diagnostic from a demonstrated defect before changing behavior.
Dynamic placeholder lists can confuse static argument counting; verify the
normalized list and every bound value, including the empty-list case. Keep
stored legacy board names in repair scopes so affected task/user caches are
invalidated even when the board name is empty. The WordPress 6.6 minimum
(see `pandatask.php`) permits the `%i` placeholder for identifiers, so do
not reject it on compatibility grounds; verify its argument as carefully
as a value placeholder.

Use explicit null/empty checks when zero is a valid persisted value. Task effort
estimates must distinguish zero from unknown, and sanitized work-entry titles
such as `"0"` must survive fallback handling.

Board access has one deliberate fallback that static review should not
"fix": `BoardAccessPolicy` treats a board name that is neither `group_<id>`
nor `user_<id>` as a standalone board gated by `edit_posts` (management by
`edit_others_posts`). That is the intended behaviour on installs without
BuddyPress boards, documented in `API_REFERENCE.md`; the MCP create tools
additionally require an explicit `allow_custom_board: true` before creating
such a board (while it has no tasks). The public bug-submission counter in
`PublicBugSubmissionPolicy` increments its transient row with one
prepared `UPDATE ... LAST_INSERT_ID(option_value + 1)` statement: the
direct-query suppressions there are narrow and name the invariant (the
increment and its read-back must stay in that one statement or the
read-modify-write race returns).

Protected attachment storage uses the native filesystem for local private files.
Check directory restrictions before copying bytes and file restrictions before
publishing a registry. Ownership changes and postcommit cleanup can be best-effort;
failed protection must return an error without replacing a previous registry.
Any suppression of native filesystem warnings must be narrow and explain whether
the failure is checked or intentionally best-effort. Never remove public Media
Library originals as part of protected-storage error recovery.

Vendored packages and generated build assets are outside the coding-standard
scope. Do not format vendored or generated copies locally.

## Existing debt and baseline changes

`quality-baselines/` contains reviewed inventories for WordPress PHPCS, JSX
correctness and Knip unused code. A baseline pass means **no new recorded
findings**, not zero defects or complete standards compliance.

Inventories bind each finding to its file, rule, message, severity and source
line, retaining duplicate counts. Line numbers are omitted so moving unchanged
code does not create debt. Changing a reported source line or adding another
occurrence is checked against the inventory. PHPCS configuration and Composer
lock changes, JSX rule-script changes and Knip configuration changes require
explicit baseline review.

Get readable current findings with:

```sh
composer phpcs:report -- -s
node scripts/check-jsx.mjs --report
npm run review:dead-code
npm run review:dependencies
```

Raw review commands can exit nonzero for accepted existing debt. Keep that result
visible. After fixing findings, reduce the matching baseline in the same change:

```sh
node scripts/check-wpcs.mjs --write-baseline
node scripts/check-jsx.mjs --write-baseline
node scripts/check-dead-code.mjs --write-baseline
```

These commands refuse baseline growth or a configuration mismatch. A deliberate
tool/configuration migration can use `--accept-debt` together with
`--write-baseline` only after reviewing the raw diagnostics. Explain the scope,
reason, counts and remaining remediation in the change description. Never run
baseline regeneration automatically in CI, or accept a vulnerability through a
style/dead-code baseline. Reduce inventories promptly so fixed debt cannot be
silently reintroduced under an old allowance.

## Coverage limits and best practices

- Frontend TypeScript covers the API/query/type modules, the appearance
  boundary and the six Gantt model `.mjs` modules through strict JSDoc/checkJs.
  The Notes API/query/type modules and compile-only contracts also check required
  optimistic versions, audience unions and permanent-delete confirmation.
  Compile-only contract tests check schedule narrowing and preservation of extra
  task fields. Remaining JSX and model modules are linted/tested, not type-checked.
  Expand typing by explicitly included feature areas; retain the strict options
  rather than adding permissive declarations or calling the whole UI typed.
- PHPStan covers all of `src/`, including BuddyPress integration, at level 5.
  Framework symbols come from the pinned WordPress and BuddyPress development
  stub packages; the BuddyPress 14.4 declarations cover the consumed APIs verified
  against 14.5. Keep those symbols in sync when changing the integration's API
  requirements. Avoid a blanket error baseline for missing framework types.
  `stubs/wordpress-runtime.stub` models two verified core behaviors: integer
  inputs to attribute escaping and null settings-section callbacks. It is
  analysis-only and rejects array/object escaping inputs and invalid callbacks;
  `tests/phpstan-wordpress-contract.php` checks those positive and negative cases.
  Verify runtime contracts before altering stubs; never use `mixed` or ignored
  errors to bypass an incompatible API. The disposable WordPress fixture checks
  escaping/filter inputs and null callback rendering against real core functions.
- Knip entries include the WordPress mount, PHP-enqueued scripts, extension
  pages, tests/fixtures and tooling scripts. Some
  tooling dependencies are supplied through the WordPress build configuration;
  those exceptions are explicit in `knip.json`. Direct imports in project scripts
  must have direct, locked development dependencies.
- The generated `browser-extension/note-capture.js` and `pending-captures.js`
  expose the canonical modules' entire public API, including functions used only
  by the application. Their unused-export exceptions are limited to those two
  generated mirrors; canonical modules remain fully checked. `shared:check`
  rejects drift. This configuration migration retains a zero-finding Knip
  inventory; it does not add unused-code debt.
- Knip's cycle check covers static JS/TS imports. Dynamic imports are deferred
  and excluded from that initialization check. PHP service dependencies require
  an explicit import/constructor review; do not infer their absence from Knip.
- Knip flags unused exports as well as unused files. An unused export may still
  have internal callers. PHP hooks, scheduled callbacks, shortcodes, route
  registrars and MCP catalogs also defeat naive reference counting. Verify entry
  points and contract/behavior tests before removing code.
- Static accessibility checks complement browser checks. They do not establish
  keyboard behavior, focus restoration, contrast or responsive layout acceptance.
- Live WordPress/database integration tests and server smoke scripts are separate
  environment checks. Run relevant ones in an isolated fixture/development site;
  do not substitute mock tests for that evidence or execute mutation fixtures on
  production.
- Installing a changed HTTP MCP plugin requires reconnecting affected clients
  before runtime verification. Native contracts use
  independent synthetic fixtures, not a live retired Node implementation. Profile
  tests also inspect fresh discovery from the real PHP SDK for each profile.

## Decomposition review

Review a file around 600 lines, a function around 100 lines, or a component with
several independent effect/state lifecycles. These are review triggers, not
automatic splitting rules. Generated catalogs, linear schema history and a
cohesive rendering tree can be large for good reasons.

Choose an extraction only when responsibilities, mutation boundaries or tests
support it. Keep authorization, dependency-lock release, optimistic versions,
transaction ordering, notification timing and transport shapes explicit.
Prefer existing domain/model/query boundaries over another generic abstraction.

Before changing a large service or UI component, record the exact extraction,
owned files, interfaces and invariants. First characterize its relevant behavior,
then extract one responsibility while preserving the public entry point. Validate
the focused tests and affected integration/browser workflows. Keep formatting,
decomposition and behavior changes separately reviewable. Production promotion
must use the accepted artifact and the repository deployment checks.

References: [WordPress Coding Standards](https://github.com/WordPress/WordPress-Coding-Standards),
[PHPStan configuration](https://phpstan.org/config-reference),
and [Knip project configuration](https://knip.dev/reference/configuration).

## Browser add-on acceptance

`lint:addon` runs ESLint on browser-extension modules and Stylelint on its CSS.
`test:addon` uses synthetic API responses and jsdom; it does not establish real
WebExtension runtime behavior. The HTTP fixture (`preview:addon`) also uses
simulated browser APIs, with no production writes or real credentials.
Run the pinned Mozilla validator command in `browser-extension/README.md` before
packaging. Before an installed add-on release, test host grants, restricted-page
selection, reload/restart storage, and capture/receipt behavior in actual Chromium
and Firefox profiles. Record those results separately from preview acceptance.

### Notes decomposition (1.6.0)

`shared/notes/` owns capture/retry and draft persistence across both clients.
The Notes dialog delegates complete snapshot rendering, history loading, links,
publication, task creation and image metadata to feature components; the capture
form keeps its coupled editor/intent fields, while `useNoteDraft` owns serialized
autosave and close-time persistence. Reader projections and paged SQL are separate
from mutation/asset storage services. These boundaries preserve CAS, immutable
uncertain intents and accepted capture identities; line-count thresholds did not
justify splitting each field into a separate component.

## Desktop capture boundary

The root plugin/frontend/extension checks retain their explicit scopes. They do
not analyze or bundle `desktop/`; independent desktop CI runs its own lockfiles,
Svelte/TypeScript, ESLint, cycle/dead-code checks, frontend tests and build, and
Cargo formatting, Clippy (`-D warnings`) and feature-matrix tests. Review imported
large Rust modules before changing them; preserve ciphertext/archive compatibility
and characterize the exact storage/transaction seam being changed.

`npm run check:plugin-package` verifies that the built plugin ZIP excludes every
`desktop/` and browser-extension entry. A Git source archive also excludes the
desktop tree. Desktop checks do not imply real microphone, AT-SPI, portal,
compositor, signed update or installed plugin acceptance.

### Desktop dependency advisories

Run fresh desktop audits for every release, on the exact lockfiles being
released: `npm audit` for the desktop npm lockfile and `cargo audit`
against a current RustSec database for the Rust lockfile. Record the
dated results in the release record, not in this policy, so the rule
does not rot with every release.

Warnings stay visible. Do not add advisory ignores, and do not describe
an upstream warning as remediated merely because no current caller uses
the flagged API: record the observed exposure instead. The GTK 3 and
WebKit dependency chain requires the GLib 0.18 crate line; re-evaluate
an upstream-compatible Tauri and GTK upgrade when one is available or
when a new call path appears.
