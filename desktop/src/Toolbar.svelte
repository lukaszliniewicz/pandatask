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
  let root = $state<HTMLDivElement>();
  let row = $state<HTMLDivElement>();
  let over = $state(false);
  let keyed = $state(false);
  let open = $state(false);
  let left = $state(false);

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

  // The buttons unfold from the circle while the pointer rests on it or the
  // keyboard is among them, and fold up once it has clearly gone. Choices and a
  // saved passage stay until done.
  const OPEN_AFTER_MS = 120;
  const CLOSE_AFTER_MS = 450;
  const held = $derived(menu || passageShown > 0 || keyed);
  $effect(() => {
    if ((over || held) === open) return;
    const timer = window.setTimeout(() => { open = !open; }, open ? CLOSE_AFTER_MS : held ? 0 : OPEN_AFTER_MS);
    return () => window.clearTimeout(timer);
  });

  // Only the visible part takes clicks; the native side has to know how far it goes.
  let reach = '';
  $effect(() => {
    void [status, menu, failed];
    const [unfolded, side] = [open, left];
    void tick().then(() => {
      // A button that goes away with the keyboard on it says nothing about it.
      followKeyboard();
      void tellReach(unfolded ? Math.ceil(row?.offsetWidth ?? 0) : 0, side);
    });
  });

  // Without it a saved passage could not be undone, or an empty part would keep
  // taking clicks, so a failure is not left until the next change.
  async function tellReach(width: number, side: boolean) {
    const next = `${width} ${side}`;
    if (reach === next) return;
    reach = next;
    for (let tries = 0; tries < 4 && reach === next; tries += 1) {
      try {
        await api.setToolbarReach(width, side);
        return;
      } catch {
        await new Promise((resolve) => window.setTimeout(resolve, 200));
      }
    }
    if (reach === next) reach = '';
  }

  function followKeyboard() {
    keyed = document.hasFocus() && !!root?.querySelector(':focus-visible');
  }

  function waitForPassage() {
    window.clearTimeout(passageTimer);
    const shown = passageShown;
    passageTimer = window.setTimeout(() => void send('passage-done', shown), PASSAGE_MS);
  }
  const writeBlocked = $derived(!connected || !status.ready || status.busy || status.selecting || status.screenshotBusy);
  const audioBlocked = $derived(!connected || status.audioBusy || status.screenshotBusy);
  const screenshotBlocked = $derived(!connected || !status.ready || status.screenshotBusy || status.audioBusy || !idle);

  onMount(() => {
    let disposed = false;
    const stops: (() => void)[] = [];
    const listen = async (listening: Promise<() => void>) => {
      const stop = await listening;
      if (disposed) stop(); else stops.push(stop);
    };
    // Clicks before the panel listens would be lost, so the buttons wait for it.
    const overdue = window.setTimeout(() => { if (!connected) failed = true; }, 10_000);
    void (async () => {
      try {
        await listen(api.onToolbarState(show));
        const current = await api.getToolbarState();
        // An update that arrived first is newer than this answer.
        if (current && !disposed && !connected) show(current);
      } catch {
        failed = true;
      }
    })();
    void listen(api.onToolbarPointer((next) => { over = next; })).catch(() => undefined);
    void listen(api.onToolbarSide((next) => { left = next; })).catch(() => undefined);
    return () => { disposed = true; window.clearTimeout(overdue); for (const stop of stops) stop(); };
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

  // The circle is a button and the handle at once: it is dragged once the
  // pointer has clearly moved, and that is then no click. These are mouse events
  // because the compositor keeps the end of a drag to itself: WebKit then takes
  // the next press for a second button and sends no `pointerdown`.
  const DRAG_FROM_PX = 5;
  let pressed: { x: number; y: number } | null = null;
  let dragged = false;

  function press(event: MouseEvent) {
    dragged = false;
    keyed = false;
    pressed = event.button === 0 ? { x: event.clientX, y: event.clientY } : null;
  }

  function move(event: MouseEvent) {
    if (!pressed || Math.hypot(event.clientX - pressed.x, event.clientY - pressed.y) < DRAG_FROM_PX) return;
    // The button may have been let go elsewhere.
    const holding = (event.buttons & 1) === 1;
    pressed = null;
    if (!holding) return;
    dragged = true;
    if (!held) { over = false; open = false; }
    void api.startWidgetDrag().catch(() => undefined);
  }

  function useCircle() {
    if (dragged) { dragged = false; return; }
    if (idle ? !writeBlocked : !audioBlocked) void send(idle ? 'write' : 'audio');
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

  function dismiss(event: MouseEvent) {
    if (!menu || !(event.target instanceof Node)) return;
    if (menuActions?.contains(event.target)) return;
    void setMenu(false);
  }
</script>

<!-- A quick pull leaves the circle before it has moved far enough to be a drag. -->
<svelte:window onkeydown={closeOnEscape} onmousedown={dismiss} onmousemove={move} onmouseup={() => { pressed = null; }} onblur={() => { keyed = false; if (menu) void setMenu(false); }} />

{#snippet pencil()}
  <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
{/snippet}

<main aria-label="Pandatask Capture">
  <div class="toolbar" class:toolbar--open={open} class:toolbar--left={left} aria-label="Capture toolbar" role="toolbar" tabindex="-1" bind:this={root} onfocusin={followKeyboard} onfocusout={followKeyboard} onkeydown={() => { dragged = false; }} onpointermove={() => { if (passage) waitForPassage(); }}>
    <div class="toolbar-row" bind:this={row}>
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
      {#if passage}
      <div class="toolbar-passage">
        <svg class="passage-mark" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>
        <span class="passage-label" role="status" title={passage.label === 'No source' ? 'Saved. Nothing is known about where the text is from.' : undefined}>{passage.label}</span>
      </div>
      {/if}
      <div class="toolbar-actions" class:toolbar-actions--mirrored={left && !passage} role="group" aria-label="Capture actions" inert={status.selecting}>
        {#if passage?.comment}
        <button class="snap-choice" type="button" onclick={() => void send('passage-undo', passageShown)} title="Take the passage back; nothing is saved">Undo</button>
        <button class="snap-choice" type="button" onclick={() => void send('passage-comment', passageShown)} title="Open the passage and write about it">{passage.comment}</button>
        {:else}
        {#if !idle}
        <button class="toolbar-button" type="button" onclick={() => void send('write')} disabled={writeBlocked} aria-label="Open quick capture" title="Save selected text as a note, or write a quick note">{@render pencil()}</button>
        {/if}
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
        <button class="toolbar-button" type="button" onclick={() => void send('audio')} disabled={audioBlocked} aria-pressed="false" aria-label={status.audioLabel} title={status.audioLabel}>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
        </button>
        {:else}
        <button type="button" class="toolbar-button" onclick={() => void send('discard-audio')} disabled={status.audioBusy} aria-label="Discard current voice note" title="Discard current voice note">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 7V4h4v3M7 7l1 13h8l1-13M10 11v5m4-5v5" /></svg>
        </button>
        {/if}
        {#if !passage}
        <button class="toolbar-button toolbar-button--quiet toolbar-button--apart" type="button" onclick={() => void send('settings')} disabled={!connected || !status.canOpenSettings} aria-label="Open Capture settings" title="Settings">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 3-.5 2.8-2.4 1.4-2.7-1-3 5.2 2.2 1.8v2.8l-2.2 1.8 3 5.2 2.7-1 2.4 1.4L9 26h6l.5-2.8 2.4-1.4 2.7 1 3-5.2-2.2-1.8V13l2.2-1.8-3-5.2-2.7 1-2.4-1.4L15 3Z" transform="translate(2 0) scale(.83)"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
        {/if}
        <button class="toolbar-button toolbar-button--quiet" type="button" onclick={() => void send('hide')} disabled={!connected || !status.canHide} aria-label={status.hideLabel} title={status.hideLabel}>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17" /></svg>
        </button>
        {#if failed}
        <span class="compact-attention" role="alert" title="Capture isn’t responding. Quit it from the tray and open it again.">!<span class="sr-only">Capture isn’t responding. Quit it from the tray and open it again.</span></span>
        {:else if status.problem}
        <button type="button" class="compact-attention" title={status.problem} aria-label={`Capture problem: ${status.problem}`} onclick={() => void send('problem')}>!</button>
        {/if}
        {/if}
      </div>
      {/if}
    </div>
    <!-- Always in the same place: the pencil, or the way to end a recording. -->
    <button
      class="toolbar-circle"
      class:toolbar-circle--recording={status.audioState === 'recording'}
      class:toolbar-circle--attention={!idle && status.audioState !== 'recording'}
      class:toolbar-circle--problem={failed || status.problem !== null}
      type="button"
      onmousedown={press}
      onclick={useCircle}
      aria-disabled={idle ? writeBlocked : audioBlocked}
      aria-busy={idle && status.selecting}
      aria-pressed={idle ? undefined : true}
      aria-label={idle ? 'Open quick capture' : status.audioLabel}
      title={idle ? 'Save selected text, or write a note. Drag to move.' : status.audioLabel}
    >
      {#if idle}
      {@render pencil()}
      {:else}
      <span class="circle-stop" aria-hidden="true"></span>
      <span class="compact-time" role="timer">{status.audioElapsed}</span>
      {/if}
    </button>
  </div>
</main>
