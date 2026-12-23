<script lang="ts">
  import { onMount, tick } from 'svelte';
  import { drawMark, drawMarked, isDrawn, textSize, textStart, type AreaTool, type Mark, type MarkTool, type Point } from './lib/markup';

  /** Draws on the draft's screenshot. The picture leaves here as one flat image. */
  interface Props {
    png: ArrayBuffer;
    width: number;
    height: number;
    onsave: (png: Uint8Array) => Promise<void>;
    onback: () => void;
  }
  let { png, width, height, onsave, onback }: Props = $props();

  const tools: { tool: MarkTool; name: string; path: string }[] = [
    { tool: 'arrow', name: 'Arrow', path: 'M5 19 19 5M10 5h9v9' },
    { tool: 'box', name: 'Box', path: 'M4 6h16v12H4z' },
    { tool: 'text', name: 'Text', path: 'M5 7V5h14v2M12 5v14m-3 0h6' },
    { tool: 'highlight', name: 'Highlight', path: 'm9 13 7-8 4 4-8 7-4 1 1-4Zm-5 7h16' },
    { tool: 'blur', name: 'Blur', path: 'M5 5h5v5H5zm9 0h5v5h-5zM5 14h5v5H5zm9 0h5v5h-5z' },
  ];
  const hints: Record<MarkTool, string> = {
    arrow: 'Drag towards what the arrow should point at.',
    box: 'Drag a box around it.',
    text: 'Click where the words should start, type, and press Enter.',
    highlight: 'Drag over what should stand out.',
    blur: 'Drag over what nobody should read. Once you choose Done, it is gone for good.',
  };

  let picture: HTMLCanvasElement;
  let sheet: HTMLCanvasElement;
  let choices: HTMLDivElement;
  let words = $state<HTMLInputElement>();
  let image: ImageBitmap | null = null;
  let tool = $state<MarkTool>('arrow');
  let marks = $state.raw<Mark[]>([]);
  let stroke: { tool: AreaTool; from: Point; to: Point } | null = null;
  let typing = $state<{ at: Point; text: string } | null>(null);
  let ready = $state(false);
  let saving = $state(false);
  let problem = $state('');

  onMount(() => {
    let closed = false;
    void (async () => {
      try {
        const bitmap = await createImageBitmap(new Blob([png], { type: 'image/png' }));
        if (closed) { bitmap.close(); return; }
        image = bitmap;
        redraw();
        ready = true;
        await tick();
        choices.querySelector('button')?.focus();
      } catch {
        problem = 'Couldn’t show this screenshot. It is still attached to your draft.';
      }
    })();
    return () => { closed = true; image?.close(); };
  });

  function redraw() {
    const pen = picture.getContext('2d');
    if (!pen || !image) throw new Error('No drawing surface.');
    drawMarked(pen, image, marks, { width, height });
  }

  function add(mark: Mark) {
    marks = [...marks, mark];
    redraw();
  }

  function undo() {
    if (typing) { typing = null; return; }
    if (!marks.length || saving) return;
    marks = marks.slice(0, -1);
    redraw();
  }

  function pointAt(event: MouseEvent): Point {
    const box = sheet.getBoundingClientRect();
    return { x: (event.clientX - box.left) * width / box.width, y: (event.clientY - box.top) * height / box.height };
  }

  function preview() {
    const pen = sheet.getContext('2d');
    if (!pen) return;
    pen.clearRect(0, 0, width, height);
    if (!stroke) return;
    // A blur is shown as its outline until the pointer lets go.
    drawMark(pen, stroke.tool === 'blur' ? { ...stroke, tool: 'box' } : stroke, { width, height });
  }

  function press(event: PointerEvent) {
    if (!ready || saving || tool === 'text' || event.button !== 0) return;
    sheet.setPointerCapture(event.pointerId);
    const at = pointAt(event);
    stroke = { tool, from: at, to: at };
  }

  function move(event: PointerEvent) {
    if (!stroke) return;
    stroke = { ...stroke, to: pointAt(event) };
    preview();
  }

  function release(keep: boolean) {
    const done = stroke;
    stroke = null;
    preview();
    if (keep && done && isDrawn(done.tool, done.from, done.to, { width, height })) add(done);
  }

  // On click rather than on press: by then a field that was open has closed.
  async function placeText(event: MouseEvent) {
    if (!ready || saving || tool !== 'text') return;
    typing = { at: textStart(pointAt(event), { width, height }), text: '' };
    await tick();
    words?.focus();
  }

  function finishText() {
    const done = typing;
    typing = null;
    if (done?.text.trim()) add({ tool: 'text', at: done.at, text: done.text.trim() });
  }

  function typeKey(event: KeyboardEvent) {
    event.stopPropagation();
    if (event.isComposing) return;
    if (event.key === 'Enter') { event.preventDefault(); finishText(); }
    else if (event.key === 'Escape') { event.preventDefault(); typing = null; }
  }

  function onkeydown(event: KeyboardEvent) {
    if (event.key.toLowerCase() === 'z' && (event.ctrlKey || event.metaKey) && !event.shiftKey) { event.preventDefault(); undo(); }
    else if (event.key === 'Escape' && stroke) { event.preventDefault(); release(false); }
  }

  async function save() {
    if (saving) return;
    finishText();
    if (!marks.length) { onback(); return; }
    saving = true;
    problem = '';
    try {
      const flat = await new Promise<Blob | null>((resolve) => picture.toBlob(resolve, 'image/png'));
      if (!flat) throw new Error('No picture.');
      await onsave(new Uint8Array(await flat.arrayBuffer()));
    } catch {
      problem = 'Couldn’t save the marks. They are still here, and the screenshot has not changed.';
    } finally {
      saving = false;
    }
  }
</script>

<svelte:window {onkeydown} />

<section class="markup" aria-label="Mark up the screenshot">
  <div class="markup-tools">
    <div class="markup-choice" role="group" aria-label="Marks" bind:this={choices}>
      {#each tools as { tool: choice, name, path } (choice)}
        <button type="button" aria-pressed={tool === choice} disabled={!ready || saving} onclick={() => { tool = choice; }}>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d={path} /></svg>{name}
        </button>
      {/each}
    </div>
    <button type="button" class="markup-undo" onclick={undo} disabled={saving || (!marks.length && !typing)} title="Take back the last mark (Ctrl+Z)">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6 4 11l5 5M4 11h10a5 5 0 0 1 0 10h-3" /></svg>Undo
    </button>
  </div>
  <div class="markup-stage">
    <div class="markup-picture" style:aspect-ratio={`${width} / ${height}`} style:--ratio={width / height}>
      <div role="img" aria-label={`Screenshot with ${marks.length === 1 ? 'one mark' : `${marks.length} marks`}`}>
        <canvas bind:this={picture} {width} {height}></canvas>
      </div>
      <canvas
        bind:this={sheet}
        {width}
        {height}
        class="markup-sheet"
        class:markup-sheet--text={tool === 'text'}
        aria-hidden="true"
        onpointerdown={press}
        onpointermove={move}
        onpointerup={() => release(true)}
        onpointercancel={() => release(false)}
        onclick={(event) => void placeText(event)}
      ></canvas>
      {#if typing}
        <input
          bind:this={words}
          bind:value={typing.text}
          class="markup-words"
          maxlength="200"
          aria-label="Words on the picture"
          style:left={`${typing.at.x / width * 100}%`}
          style:width={`${100 - typing.at.x / width * 100}%`}
          style:top={`${typing.at.y / height * 100}%`}
          style:font-size={`${textSize({ width, height }) / width * 100}cqw`}
          onkeydown={typeKey}
          onblur={finishText}
        />
      {/if}
    </div>
  </div>
  <div class="markup-end">
    <p role={problem ? 'alert' : undefined} class:status-error={problem}>{problem || hints[tool]}</p>
    <button type="button" class="markup-back" onclick={onback} disabled={saving}>{marks.length ? 'Discard marks' : 'Back'}</button>
    <button type="button" class="save-button" onclick={() => void save()} disabled={!ready || saving} aria-busy={saving}>{saving ? 'Saving…' : 'Done'}</button>
  </div>
</section>
