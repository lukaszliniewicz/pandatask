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
    passage: null,
  });
  let connected = $state(false);
  let failed = $state(false);
  let menu = $state(false);
  let menuBusy = $state(false);
  let menuActions = $state<HTMLDivElement>();
  let menuTrigger = $state<HTMLButtonElement>();

  const idle = $derived(status.audioState === 'idle');
  const passage = $derived(idle ? status.passage : null);
  const passageShown = $derived(passage?.shown ?? 0);
  // A voice note or a passage saved elsewhere needs the row for its own controls.
  $effect(() => { if (menu && (!idle || passageShown)) void setMenu(false); });

  // Long enough to read three words and press one of two buttons. A pointer
  // moving over them starts the time again, as someone is about to choose.
  const PASSAGE_MS = 7_000;
  let passageTimer = 0;
  $effect(() => {
    if (!passageShown) return;
    waitForPassage();
    return () => window.clearTimeout(passageTimer);
  });

  function waitForPassage() {
    window.clearTimeout(passageTimer);
    const shown = passageShown;
    passageTimer = window.setTimeout(() => void send('passage-done', shown), PASSAGE_MS);
  }
  const writeBlocked = $derived(!connected || !status.ready || status.busy || status.selecting || status.screenshotBusy);
  const screenshotBlocked = $derived(!connected || !status.ready || status.screenshotBusy || status.audioBusy || !idle);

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
    status = next;
    connected = true;
    failed = false;
  }

  async function send(action: ToolbarAction, about?: number) {
    try {
      await api.requestPanelAction(action, about);
      failed = false;
    } catch {
      failed = true;
    }
  }

  function press(event: PointerEvent) {
    if (event.button !== 0 || menu) return;
    if (event.target instanceof Element && event.target.closest('button')) return;
    void api.startWidgetDrag().catch(() => undefined);
  }

  // The choices take the toolbar's own row. The window keeps its size, so it
  // never has to move to make room for them at a screen edge.
  async function setMenu(open: boolean, restoreFocus = false) {
    if (menuBusy || menu === open) return;
    menuBusy = true;
    try {
      // Only the keyboard is at stake here: without it the choices still take clicks.
      await api.setToolbarMenu(open).catch(() => undefined);
      menu = open;
      await tick();
      if (open) menuActions?.querySelector<HTMLButtonElement>('.snap-choice')?.focus();
      else if (restoreFocus) menuTrigger?.focus();
    } finally {
      menuBusy = false;
    }
  }

  async function screenshot(action: ToolbarAction) {
    await setMenu(false);
    await send(action);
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
    if (menuActions?.contains(event.target)) return;
    void setMenu(false);
  }
</script>

<svelte:window onkeydown={closeOnEscape} onpointerdown={dismiss} onblur={() => { if (menu) void setMenu(false); }} />

<main aria-label="Pandatask Capture">
  <div class="toolbar" aria-label="Capture toolbar" role="toolbar" tabindex="-1" onpointerdown={press} onpointermove={() => { if (passage) waitForPassage(); }}>
    {#if menu}
    <div class="snap-choices" role="toolbar" aria-label="Screenshot actions" tabindex="-1" bind:this={menuActions} onkeydown={moveInMenu}>
      <button class="toolbar-button toolbar-button--quiet" type="button" onclick={() => void setMenu(false, true)} aria-label="Back to the toolbar" title="Back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6" /></svg>
      </button>
      <button class="snap-choice" type="button" onclick={() => void screenshot('screenshot')} disabled={screenshotBlocked} aria-label="Screenshot only" title="Choose what to capture and save the screenshot">Save</button>
      <button class="snap-choice" type="button" onclick={() => void screenshot('screenshot-markup')} disabled={screenshotBlocked} aria-label="Screenshot to mark up" title="Choose what to capture, then add arrows, boxes, words or a blur">Mark up</button>
      <button class="snap-choice" type="button" onclick={() => void screenshot('screenshot-write')} disabled={screenshotBlocked} aria-label="Screenshot + text" title="Choose what to capture, then add a text note">+ Text</button>
      <button class="snap-choice" type="button" onclick={() => void screenshot('screenshot-speak')} disabled={screenshotBlocked} aria-label="Screenshot + audio" title="Choose what to capture, then record a voice note">+ Audio</button>
    </div>
    {:else}
    <div class="toolbar-start">
      {#if passage}
      <svg class="passage-mark" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
      <span class="passage-label" role="status" title={passage.label === 'No source' ? 'Saved. Nothing is known about where the text is from.' : undefined}>{passage.label}</span>
      {:else}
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
      {/if}
    </div>
    <div class="toolbar-actions" class:toolbar-actions--passage={passage?.comment} role="group" aria-label="Capture actions" inert={status.selecting}>
      <button class="toolbar-button" type="button" onclick={() => void send('write')} disabled={writeBlocked} aria-label="Open quick capture" title="Save selected text as a note, or write a quick note" aria-busy={status.selecting}>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
      </button>
      {#if passage?.comment}
      <!-- The pencil keeps its place, ready for the next passage. -->
      <button class="snap-choice" type="button" onclick={() => void send('passage-undo', passageShown)} title="Take the passage back; nothing is saved">Undo</button>
      <button class="snap-choice" type="button" onclick={() => void send('passage-comment', passageShown)} title="Open the passage and write about it">{passage.comment}</button>
      {:else}
      <button class="toolbar-button" type="button" onclick={() => void send('task')} disabled={writeBlocked} aria-label="Add a task" title="Add selected text to a task, or write a new task for your Inbox">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11v8H5V4h10M9 11l3 3 8-9" /></svg>
      </button>
      {#if idle}
        <button
          class:toolbar-button--error={status.screenshotFailed}
          class="toolbar-button"
          type="button"
          bind:this={menuTrigger}
          onclick={() => void setMenu(true)}
          disabled={screenshotBlocked}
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
      {/if}
    </div>
    {/if}
  </div>
</main>
