# Running the board inside another platform

A host application (a network, an intranet portal, a native webview, or
another WordPress plugin) can mount a Pandatask board in its own page
instead of using the `[task_board]` shortcode. This is the integration
the plugin's own shortcode and full-screen route use internally: the
server renders a mount element, the bundle is enqueued, and the board
bootstraps from `data-*` attributes. A host that mounts the board itself
does the same two steps by hand.

## 1. Load the bundle

Enqueue the plugin's `build/main.js` and `build/main.css` (WordPress
registers them as the `pandat69-bundle` script and its stylesheet, with
the React dependencies from `build/main.asset.php`). After the bundle
loads, `window.Pandatask` is available. Existing host integrations on the
same page are merged into that namespace rather than replaced.

## 2. Provide the API settings

The board talks to `/wp-json/pandatask/v1/` and needs a REST nonce. On a
normal WordPress page the plugin supplies these by localising a settings
object as `window.pandatask_api_settings`. A host page outside WordPress
must pass the same shape itself through `props.apiSettings`:

| Field | Meaning |
|---|---|
| `root` | REST root URL, for example `https://example.test/wp-json/pandatask/v1/` |
| `nonce` | a current `wp_rest` nonce for the signed-in user |
| `home_url` | the site home URL |
| `current_user_id` | the signed-in WordPress user ID |
| `current_user_display_name` | that user's display name |
| `timezone` | the site timezone string |
| `start_of_week` | first day of the week, `0` (Sunday) to `6` (Saturday) |
| `features.workLog` | whether the work log is enabled |
| `features.workAreas` | whether work areas are enabled |
| `features.workAreaLabel` | label for work areas (personal boards) |
| `text` | the small set of localised confirmation and error strings |

If `apiSettings` is omitted, the global `pandatask_api_settings` is used
when present. A host whose pages never enqueue the plugin's
localisation must always pass `apiSettings` explicitly, and must keep
`root` and `nonce` valid for the session that signed in.

## 3. Mount the board

```js
const container = document.getElementById('tasks-mount');
const unmount = window.Pandatask.mountBoard(container, {
  boardName: 'project_alpha',
  apiSettings: window.pandatask_api_settings,
  currentUser: { id: 42, name: 'A Member' },
  embedded: true,
});

// Later, when the host discards the page region:
unmount();
```

`mountBoard(container, props)`:

- `props.boardName` is required unless the container carries
  `data-board-name`. Group boards use `group_{ID}`; private boards use
  `user_{ID}`.
- `props.currentUser` falls back to `current_user_id` and
  `current_user_display_name` from the settings.
- `props.isStandalone` defaults to `true`; `props.embedded` marks the
  mount as embedded in a host page and changes the surrounding chrome.
- Mounting into a container that already hosts a board re-renders that
  board in place. The returned `unmount` function removes the React
  root, restores the appearance binding and clears the mount marker; an
  unmount from an earlier mount is a no-op once a newer mount owns the
  container.
- The container gets the board's boundary classes and appearance
  attributes, and `data-react-mounted="true"` while mounted. Boards
  render their own dialogs and portals, scoped to the mount, so a host
  does not need to restyle them.

Two sibling mounts exist for host pages:

- `window.Pandatask.mountGroupWorkLogs(container, { groupId, ... })` for
  the shared group work-logs view (`groupId` also defaults to
  `data-group-id`).
- `window.Pandatask.mountFloatingBugReporter(container, { boardName,
  defaultAssigneeId, initialOpen, ... })` for the floating bug reporter
  widget.

## 4. Letting the plugin find the mount itself

A server-rendered page can skip the call above: render an empty element
with `data-pandatask-board-root` and `data-board-name`, enqueue the
bundle, and Pandatask mounts each such element itself on page load
(`data-group-work-logs-root` with `data-group-id` does the same for
shared work logs, and the element with ID
`pandat69-floating-bug-reporter-root` for the reporter). This is what
the `[task_board]` shortcode and the legacy
`/pandatask-fullscreen/?board_name=...` route emit.

## Notes for host platforms

- Focus mode: a board page opened with `pandatask_focus_mode=1` starts
  in Focus mode. The legacy `/pandatask-fullscreen/` route redirects to
  the board's host page with that parameter (keeping any view or
  open-task parameter) only when access was granted and a distinct host
  page resolves; otherwise it serves the standalone full-screen board
  itself. A host route that forwards to the board page must keep the
  parameter, or the board opens in its normal layout.

- Route policy: hosts that gate REST routes through an allow-list must
  classify the `pandatask/v1` routes the board calls; an unclassified
  route will be refused before Pandatask permissions run. Ask the
  integrator of your platform for its route-policy inventory entry for
  `pandatask/v1`.
- The board needs a signed-in WordPress user whose capabilities match
  the board type (see "Boards" in the README). Anonymous embedding shows
  the board's access message, not the tasks.
- Appearance: the mount participates in the shared appearance contract
  when the host provides one; otherwise System, Light and Dark work from
  the bundle alone.
