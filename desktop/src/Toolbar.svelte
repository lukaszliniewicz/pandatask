<script lang="ts">
  import { onMount, tick } from 'svelte';

  import { tauriToolbarApi } from './lib/toolbar';
  import type { ToolbarAction, ToolbarApi, ToolbarState } from './lib/types';

  // The toolbar holds no capture, draft or setting. The panel tells it what to
  // show, and it passes every click back, so only one place decides anything.
  let { api = tauriToolbarApi }: { api?: ToolbarApi } = $props();

  let status = $state<ToolbarState>({
    ready: false,
    busy: false,
    selecting: false,
    screenshotBusy: false,
    screenshotFailed: false,
    audioBusy: false,
    audioState: 'idle',
    audioElapsed: '',
    audioLabel: 'Start voice note',
    hideLabel: 'Hide Capture',
    canHide: true,
    canOpenSettings: false,
    problem: null,
  });
  let connected = $state(false);
  let failed = $state(false);
  let menu = $state(false);
  let menuBusy = $state(false);
  let menuActions = $state<HTMLDivElement>();
  let menuTrigger = $state<HTMLButtonElement>();

  // Which window the pointer came from is remembered on entry and dropped when
  // it leaves, except while a click on the pencil is using it.
  let pressed = false;
  let leavePending = false;
  let claimed = false;

  const idle = $derived(status.audioState === 'idle');
  const writeBlocked = $derived(!connected || !status.ready || status.busy || status.selecting || status.screenshotBusy);
  const screenshotBlocked = $derived(!connected || status.screenshotBusy || status.audioBusy || !idle);

  onMount(() => {
    let disposed = false;
    let stop: (() => void) | undefined;
    // Clicks before the panel listens would be lost, so the buttons wait for it.
    const overdue = window.setTimeout(() => { if (!connected) failed = true; }, 10_000);
    void (async () => {
      try {
        const unlisten = await api.onToolbarState(show);
        if (disposed) unlisten(); else stop = unlisten;
        const current = await api.getToolbarState();
        // An update that arrived first is newer than this answer.
        if (current && !disposed && !connected) show(current);
      } catch {
        failed = true;
      }
    })();
    return () => { disposed = true; window.clearTimeout(overdue); stop?.(); };
  });

  function show(next: ToolbarState) {
    if (status.selecting && !next.selecting) claimed = false;
    status = next;
    connected = true;
    failed = false;
  }

  async function send(action: ToolbarAction) {
    try {
      await api.requestPanelAction(action);
      failed = false;
    } catch {
      failed = true;
    }
  }

  function remember() {
    claimed = false;
    leavePending = false;
    void api.primeSelectionSource().catch(() => undefined);
  }

  function forget() {
    leavePending = false;
    void api.forgetSelectionSource().catch(() => undefined);
  }

  function press(event: PointerEvent) {
    if (event.button !== 0) return;
    if (event.target instanceof Element && event.target.closest('button')) {
      pressed = true;
      return;
    }
    // Moving the toolbar is not the start of a selection.
    forget();
    void api.startWidgetDrag().catch(() => undefined);
  }

  function leave(event: PointerEvent) {
    if (claimed) return;
    if (pressed || event.buttons !== 0) leavePending = true;
    else forget();
  }

  function release() {
    pressed = false;
    // The click raised by this release comes first and may claim the source.
    window.setTimeout(() => { if (leavePending && !claimed) forget(); }, 0);
  }

  function write() {
    claimed = true;
    leavePending = false;
    void send('write');
  }

  async function setMenu(open: boolean, restoreFocus = false): Promise<boolean> {
    if (menuBusy) return false;
    if (menu === open) return true;
    menuBusy = true;
    try {
      await api.setToolbarMenu(open);
      menu = open;
      await tick();
      if (open) menuActions?.querySelector<HTMLButtonElement>('button')?.focus();
      else if (restoreFocus) menuTrigger?.focus();
      return true;
    } catch {
      failed = true;
      return false;
    } finally {
      menuBusy = false;
    }
  }

  async function screenshot(action: ToolbarAction) {
    // The menu must be gone before the picture is taken.
    if (await setMenu(false)) await send(action);
  }

  function moveInMenu(event: KeyboardEvent) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    const buttons = Array.from(menuActions?.querySelectorAll<HTMLButtonElement>('button') ?? []);
    const index = buttons.indexOf(document.activeElement as HTMLButtonElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
      : (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
    event.preventDefault();
    buttons[next]?.focus();
  }

  function closeOnEscape(event: KeyboardEvent) {
    if (event.key !== 'Escape' || !menu) return;
    event.preventDefault();
    void setMenu(false, true);
  }

  function dismiss(event: PointerEvent) {
    if (!menu || !(event.target instanceof Node)) return;
    if (menuActions?.contains(event.target) || menuTrigger?.contains(event.target)) return;
    void setMenu(false);
  }
</script>

<svelte:window onkeydown={closeOnEscape} onpointerdown={dismiss} onpointerup={release} onpointercancel={release} onblur={() => { if (menu) void setMenu(false); }} />

<main aria-label="Pandatask Capture">
  <div class="toolbar" aria-label="Capture toolbar" role="toolbar" tabindex="-1" onpointerenter={remember} onpointerleave={leave} onpointerdown={press}>
    <div class="toolbar-start">
      <button class="toolbar-button toolbar-button--quiet" type="button" onclick={() => void send('settings')} disabled={!connected || !status.canOpenSettings} aria-label="Open Capture settings" title="Settings">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 3-.5 2.8-2.4 1.4-2.7-1-3 5.2 2.2 1.8v2.8l-2.2 1.8 3 5.2 2.7-1 2.4 1.4L9 26h6l.5-2.8 2.4-1.4 2.7 1 3-5.2-2.2-1.8V13l2.2-1.8-3-5.2-2.7 1-2.4-1.4L15 3Z" transform="translate(2 0) scale(.83)"/><circle cx="12" cy="12" r="3"/></svg>
      </button>
      {#if !idle}
        <span class="compact-time" role="timer">{status.audioElapsed}</span>
      {:else if failed}
        <span class="compact-attention" role="alert" title="Capture isn’t responding. Quit it from the tray and open it again.">!<span class="sr-only">Capture isn’t responding. Quit it from the tray and open it again.</span></span>
      {:else if status.problem}
        <button type="button" class="compact-attention" title={status.problem} aria-label={`Capture problem: ${status.problem}`} onclick={() => void send('problem')}>!</button>
      {/if}
    </div>
    <div class="toolbar-actions" role="group" aria-label="Capture actions" inert={status.selecting}>
      <button class="toolbar-button" type="button" onclick={write} disabled={writeBlocked} aria-label="Open quick capture" title="Add selected text to a note, or write a quick note" aria-busy={status.selecting}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
      </button>
      {#if idle}
        <button
          class:toolbar-button--error={status.screenshotFailed}
          class:toolbar-button--active={menu}
          class="toolbar-button"
          type="button"
          bind:this={menuTrigger}
          onclick={() => void setMenu(!menu, true)}
          disabled={screenshotBlocked}
          aria-expanded={menu}
          aria-controls={menu ? 'screenshot-actions' : undefined}
          aria-busy={status.screenshotBusy}
          aria-label={status.screenshotBusy ? 'Screenshot picker open' : 'Choose screenshot action'}
          title={status.screenshotBusy ? 'Screenshot picker open' : 'Screenshot actions'}
        >
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
        </button>
      {:else}
        <button type="button" class="toolbar-button" onclick={() => void send('discard-audio')} disabled={status.audioBusy} aria-label="Discard current voice note" title="Discard current voice note">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13M10 11v5m4-5v5" /></svg>
        </button>
      {/if}
      <button
        class:toolbar-button--recording={status.audioState === 'recording'}
        class:toolbar-button--attention={!idle && status.audioState !== 'recording'}
        class="toolbar-button"
        type="button"
        onclick={() => void send('audio')}
        disabled={!connected || status.audioBusy || status.screenshotBusy}
        aria-pressed={!idle}
        aria-label={status.audioLabel}
        title={status.audioLabel}
      >
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
      </button>
      <button class="toolbar-button toolbar-button--quiet" type="button" onclick={() => void send('hide')} disabled={!connected || !status.canHide} aria-label={status.hideLabel} title={status.hideLabel}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17" /></svg>
      </button>
    </div>
  </div>
  {#if menu}
    <div id="screenshot-actions" class="snap-menu" role="toolbar" aria-label="Screenshot actions" tabindex="-1" bind:this={menuActions} onkeydown={moveInMenu}>
      <button type="button" onclick={() => void screenshot('screenshot')} disabled={screenshotBlocked} aria-label="Screenshot only" title="Choose what to capture and save the screenshot">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
        <span>Screenshot</span>
      </button>
      <button type="button" onclick={() => void screenshot('screenshot-write')} disabled={screenshotBlocked} aria-label="Screenshot + text" title="Choose what to capture, then add a text note">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
        <span>+ Text</span>
      </button>
      <button type="button" onclick={() => void screenshot('screenshot-speak')} disabled={screenshotBlocked} aria-label="Screenshot + audio" title="Choose what to capture, then record a voice note">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
        <span>+ Audio</span>
      </button>
    </div>
  {/if}
</main>
