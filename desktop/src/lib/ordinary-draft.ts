import type { CaptureApi, CaptureReceipt, OrdinaryDraft, PasteHint, SelectionDraftResult } from './types';

type DraftApi = Pick<CaptureApi, 'loadOrdinaryDraft' | 'updateOrdinaryDraft' | 'commitOrdinaryDraft'>;
type PendingCommit = { draft: OrdinaryDraft; text: string };

/** Serializes native writes. A lost local commit response is replayed by its
 * frozen ID/revision before any queued edit can target the next draft. */
export class ProtectedDraft {
  private record: OrdinaryDraft | null = null;
  private queue: Promise<void> = Promise.resolve();
  private pending: PendingCommit | null = null;

  constructor(private api: DraftApi, private onReconciled: (receipt: CaptureReceipt, text: string) => void) {}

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

  private async reconcile(replayed: boolean): Promise<CaptureReceipt | null> {
    const pending = this.pending;
    if (!pending) return null;
    const result = await this.api.commitOrdinaryDraft(pending.draft.draftId, pending.draft.revision);
    if (result.receipt.captureId !== pending.draft.draftId) throw new Error('Invalid local receipt.');
    this.record = result.draft;
    this.pending = null;
    if (replayed) this.onReconciled(result.receipt, pending.text);
    return result.receipt;
  }

  private async update(text: string, pasteHint: PasteHint | null): Promise<OrdinaryDraft> {
    const draft = await this.current();
    if (draft.text === text && JSON.stringify(draft.pasteHint) === JSON.stringify(pasteHint)) return draft;
    let saved: OrdinaryDraft;
    try {
      saved = await this.api.updateOrdinaryDraft(draft.draftId, draft.revision, text, pasteHint);
    } catch (error) {
      // A SQLite write can commit before its local IPC response is lost.
      const actual = await this.api.loadOrdinaryDraft();
      if (actual.draftId !== draft.draftId || actual.revision !== draft.revision + 1
        || actual.text !== text || JSON.stringify(actual.pasteHint) !== JSON.stringify(pasteHint)) throw error;
      saved = actual;
    }
    if (saved.draftId !== draft.draftId || saved.revision !== draft.revision + 1) throw new Error('Invalid draft receipt.');
    this.record = saved;
    return saved;
  }

  protect(text: string, pasteHint: PasteHint | null): Promise<void> {
    return this.enqueue(async () => {
      const pendingText = this.pending?.text;
      const reconciled = await this.reconcile(true);
      // A queued autosave of the just-accepted snapshot must not resurrect it.
      if (reconciled && text === pendingText) return;
      await this.update(text, pasteHint);
    });
  }

  commit(text: string, pasteHint: PasteHint | null): Promise<CaptureReceipt> {
    return this.enqueue(async () => {
      const pendingText = this.pending?.text;
      const reconciled = await this.reconcile(true);
      if (reconciled && text === pendingText) return reconciled;
      const draft = await this.update(text, pasteHint);
      this.pending = { draft, text };
      return (await this.reconcile(false))!;
    });
  }
}
