import type { CaptureApi, CaptureDestinationKind, CaptureReceipt, CaptureTextFormat, OrdinaryDraft, PasteHint, SelectionDraftResult } from './types';

type DraftApi = Pick<CaptureApi, 'loadOrdinaryDraft' | 'updateOrdinaryDraft' | 'commitOrdinaryDraft' | 'discardOrdinaryDraft'>;
type PendingCommit = { draft: OrdinaryDraft; edit: DraftEdit };

/** What a person can change in the editor. */
export interface DraftEdit {
  text: string;
  pasteHint: PasteHint | null;
  title: string | null;
  destination: CaptureDestinationKind | null;
  contentFormat: CaptureTextFormat | null;
}

/** The same words for the same place, whatever hint came with a paste. */
export function sameContent(a: DraftEdit, b: DraftEdit): boolean {
  return a.text === b.text && a.title === b.title && a.destination === b.destination && a.contentFormat === b.contentFormat;
}

/** Text is what a capture needs. When only the title field was filled in, its
 * words go as the text, and Pandatask names the note or task after them. A title
 * is never Markdown. */
function nameAsText(edit: DraftEdit, draft: OrdinaryDraft): DraftEdit {
  return edit.title && !edit.text.trim() && !draft.screenshot
    ? { ...edit, text: edit.title, title: null, pasteHint: null, contentFormat: null }
    : edit;
}

function holds(draft: OrdinaryDraft, edit: DraftEdit): boolean {
  return draft.text === edit.text && (draft.title ?? null) === edit.title && (draft.destination ?? null) === edit.destination
    && (draft.contentFormat ?? null) === edit.contentFormat && JSON.stringify(draft.pasteHint) === JSON.stringify(edit.pasteHint);
}

/** Serializes native writes. A lost local commit response is replayed by its
 * frozen ID/revision before any queued edit can target the next draft. */
export class ProtectedDraft {
  private record: OrdinaryDraft | null = null;
  private queue: Promise<void> = Promise.resolve();
  private pending: PendingCommit | null = null;
  private discards = 0;

  constructor(private api: DraftApi, private onReconciled: (receipt: CaptureReceipt, edit: DraftEdit) => void) {}

  private enqueue<T>(action: () => Promise<T>): Promise<T> {
    const operation = this.queue.then(action);
    this.queue = operation.then(() => undefined, () => undefined);
    return operation;
  }

  private async current(): Promise<OrdinaryDraft> {
    this.record ??= await this.api.loadOrdinaryDraft();
    return this.record;
  }

  restore(): Promise<OrdinaryDraft> {
    return this.enqueue(() => this.current());
  }

  reload(): Promise<OrdinaryDraft> {
    return this.enqueue(async () => {
      if (this.pending) throw new Error('Resolve the pending save before restoring a draft.');
      this.record = await this.api.loadOrdinaryDraft();
      return this.record;
    });
  }

  importSelection(importer: (draftId: string, expectedRevision: number) => Promise<SelectionDraftResult>): Promise<SelectionDraftResult> {
    return this.enqueue(async () => {
      await this.reconcile(true);
      const current = await this.current();
      const result = await importer(current.draftId, current.revision);
      if (result.status === 'imported') {
        if (result.draft.draftId !== current.draftId || ![current.revision, current.revision + 1].includes(result.draft.revision)) throw new Error('Invalid imported draft receipt.');
        this.record = result.draft;
      }
      return result;
    });
  }

  /** Camera and removal use the same revision queue as typing and Save. On a
   * lost response, reload the durable snapshot before another edit can run. */
  mutate(operation: (draftId: string, expectedRevision: number) => Promise<OrdinaryDraft | null>): Promise<OrdinaryDraft | null> {
    return this.enqueue(async () => {
      await this.reconcile(true);
      const current = await this.current();
      try {
        const next = await operation(current.draftId, current.revision);
        if (!next) return null;
        if (next.draftId !== current.draftId || next.revision !== current.revision + 1) throw new Error('Invalid draft mutation receipt.');
        this.record = next;
        return next;
      } catch (error) {
        this.record = await this.api.loadOrdinaryDraft();
        throw error;
      }
    });
  }

  /** Throws away the words and the image together, or neither. Edits asked for
   * before that describe the old draft, so they are dropped with it. */
  discard(): Promise<OrdinaryDraft> {
    return this.enqueue(async () => {
      await this.reconcile(true);
      const { draftId, revision } = await this.current();
      let next: OrdinaryDraft;
      try {
        next = await this.api.discardOrdinaryDraft(draftId, revision);
      } catch (error) {
        // It can be gone before its local IPC response is lost. If that cannot
        // be read either, the next edit has to ask the store again.
        this.record = null;
        next = await this.current();
        if (next.draftId === draftId) throw error;
      }
      this.record = next;
      this.discards += 1;
      return next;
    });
  }

  private async reconcile(replayed: boolean): Promise<CaptureReceipt | null> {
    const pending = this.pending;
    if (!pending) return null;
    const result = await this.api.commitOrdinaryDraft(pending.draft.draftId, pending.draft.revision);
    if (result.receipt.captureId !== pending.draft.draftId) throw new Error('Invalid local receipt.');
    this.record = result.draft;
    this.pending = null;
    if (replayed) this.onReconciled(result.receipt, pending.edit);
    return result.receipt;
  }

  private async update(edit: DraftEdit): Promise<OrdinaryDraft> {
    const draft = await this.current();
    if (holds(draft, edit)) return draft;
    let saved: OrdinaryDraft;
    try {
      saved = await this.api.updateOrdinaryDraft(draft.draftId, draft.revision, edit.text, edit.pasteHint, edit.title, edit.destination, edit.contentFormat);
    } catch (error) {
      // A SQLite write can commit before its local IPC response is lost.
      const actual = await this.api.loadOrdinaryDraft();
      if (actual.draftId !== draft.draftId || actual.revision !== draft.revision + 1 || !holds(actual, edit)) throw error;
      saved = actual;
    }
    if (saved.draftId !== draft.draftId || saved.revision !== draft.revision + 1) throw new Error('Invalid draft receipt.');
    this.record = saved;
    return saved;
  }

  protect(edit: DraftEdit): Promise<void> {
    const { discards } = this;
    return this.enqueue(async () => {
      if (discards !== this.discards) return;
      const pending = this.pending?.edit;
      const reconciled = await this.reconcile(true);
      // A queued autosave of the just-accepted snapshot must not resurrect it.
      if (reconciled && pending && sameContent(edit, pending)) return;
      await this.update(edit);
    });
  }

  commit(edit: DraftEdit): Promise<CaptureReceipt> {
    return this.enqueue(async () => {
      const pending = this.pending?.edit;
      const reconciled = await this.reconcile(true);
      if (reconciled && pending && sameContent(edit, pending)) return reconciled;
      const draft = await this.update(nameAsText(edit, await this.current()));
      // Remember what was on the screen: a replayed save is matched against it.
      this.pending = { draft, edit };
      return (await this.reconcile(false))!;
    });
  }
}
