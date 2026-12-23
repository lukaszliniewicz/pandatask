import { describe, expect, it, vi } from 'vitest';
import { ProtectedDraft, type DraftEdit } from './ordinary-draft';
import type { CaptureApi, CaptureReceipt, OrdinaryDraft } from './types';

function fixture() {
  let record: OrdinaryDraft = { draftId: '01993a2c-0d40-7000-9000-000000000001', revision: 0, text: '', pasteHint: null };
  const accepted = new Map<string, CaptureReceipt>();
  const api = {
    loadOrdinaryDraft: vi.fn(async () => structuredClone(record)),
    updateOrdinaryDraft: vi.fn(async (id, revision, text, pasteHint, title = null, destination = null, contentFormat = null) => {
      if (id !== record.draftId || revision !== record.revision) throw new Error('CAS');
      record = { ...record, revision: revision + 1, text, pasteHint, title, destination, contentFormat };
      return structuredClone(record);
    }),
    commitOrdinaryDraft: vi.fn(async (id, revision) => {
      if (accepted.has(id)) return { receipt: accepted.get(id)!, draft: structuredClone(record) };
      if (id !== record.draftId || revision !== record.revision) throw new Error('CAS');
      const receipt: CaptureReceipt = { captureId: id, idempotencyKey: `compass:${id}`, createdAtMs: 1, deliveryState: 'pending' };
      accepted.set(id, receipt);
      record = { draftId: '01993a2c-0d40-7000-9000-000000000002', revision: 0, text: '', pasteHint: null };
      return { receipt, draft: structuredClone(record) };
    }),
    discardOrdinaryDraft: vi.fn(async (id, revision) => {
      if (id !== record.draftId || revision !== record.revision) throw new Error('CAS');
      record = { draftId: '01993a2c-0d40-7000-9000-000000000003', revision: 0, text: '', pasteHint: null };
      return structuredClone(record);
    }),
  } satisfies Pick<CaptureApi, 'loadOrdinaryDraft' | 'updateOrdinaryDraft' | 'commitOrdinaryDraft' | 'discardOrdinaryDraft'>;
  const reconciled = vi.fn();
  return { api, accepted, reconciled, controller: new ProtectedDraft(api, reconciled), current: () => structuredClone(record) };
}

const words = (text: string, more: Partial<DraftEdit> = {}): DraftEdit => ({ text, pasteHint: null, title: null, destination: null, contentFormat: null, ...more });

describe('protected draft serialization', () => {
  it('serializes a selection import after protection and uses its returned revision', async () => {
    const f = fixture();
    await f.controller.protect(words('Existing draft'));
    const importer = vi.fn(async (draftId: string, revision: number) => {
      const draft = await f.api.updateOrdinaryDraft(draftId, revision, 'Existing draft\n\nSelected passage', null);
      return { status: 'imported' as const, draft, primary: false, sourceUnknown: false };
    });
    await f.controller.importSelection(importer);
    expect(importer).toHaveBeenCalledWith(f.current().draftId, 1);
    await f.controller.commit(words('Existing draft\n\nSelected passage'));
    expect(f.api.commitOrdinaryDraft).toHaveBeenCalledWith('01993a2c-0d40-7000-9000-000000000001', 2);
    expect(f.accepted.size).toBe(1);
  });
  it('discards the stored draft whether or not the answer arrives, and reports a failure', async () => {
    const f = fixture();
    await f.controller.protect(words('Old words', { title: 'Old idea' }));
    f.api.discardOrdinaryDraft.mockRejectedValueOnce(new Error('disk'));
    await expect(f.controller.discard()).rejects.toThrow('disk');
    expect(f.current().text).toBe('Old words');
    const discard = f.api.discardOrdinaryDraft.getMockImplementation()!;
    f.api.discardOrdinaryDraft.mockImplementationOnce(async (...args) => { await discard(...args); throw new Error('lost'); });
    expect((await f.controller.discard()).text).toBe('');
    await f.controller.protect(words('Next thought'));
    expect(f.current()).toMatchObject({ draftId: '01993a2c-0d40-7000-9000-000000000003', text: 'Next thought' });
  });

  it('does not write words of the old draft into the next one when a save crosses a discard', async () => {
    const f = fixture();
    await f.controller.protect(words('Old words'));
    let release!: () => void;
    const gate = new Promise<void>((resolve) => { release = resolve; });
    const discard = f.api.discardOrdinaryDraft.getMockImplementation()!;
    f.api.discardOrdinaryDraft.mockImplementationOnce(async (...args) => { const next = await discard(...args); await gate; return next; });
    const discarded = f.controller.discard();
    // Closing or quitting saves what is on the screen, which is still the old draft.
    const crossing = f.controller.protect(words('Old words, one more'));
    release();
    await Promise.all([discarded, crossing]);
    expect(f.current().text).toBe('');
    f.api.discardOrdinaryDraft.mockRejectedValueOnce(new Error('disk'));
    const refused = expect(f.controller.discard()).rejects.toThrow('disk');
    const kept = f.controller.protect(words('Still wanted'));
    await Promise.all([refused, kept]);
    expect(f.current().text).toBe('Still wanted');
  });

  it('asks the store again when a discard and the look after it both fail', async () => {
    const f = fixture();
    await f.controller.protect(words('On the screen'));
    const discard = f.api.discardOrdinaryDraft.getMockImplementation()!;
    f.api.discardOrdinaryDraft.mockImplementationOnce(async (...args) => { await discard(...args); throw new Error('lost'); });
    f.api.loadOrdinaryDraft.mockRejectedValueOnce(new Error('unreadable'));
    await expect(f.controller.discard()).rejects.toThrow('unreadable');
    await f.controller.protect(words('On the screen'));
    expect(f.current()).toMatchObject({ draftId: '01993a2c-0d40-7000-9000-000000000003', text: 'On the screen' });
  });

  it('keeps newer queued typing after a delayed accepted save', async () => {
    const f = fixture();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => { release = resolve; });
    const commit = f.api.commitOrdinaryDraft.getMockImplementation()!;
    f.api.commitOrdinaryDraft.mockImplementationOnce(async (...args) => { const result = await commit(...args); await gate; return result; });
    const saved = f.controller.commit(words('Submitted thought'));
    await vi.waitFor(() => expect(f.accepted.size).toBe(1));
    const newer = f.controller.protect(words('Newer thought'));
    release();
    await saved;
    await newer;
    expect(f.current().text).toBe('Newer thought');
    expect(f.accepted.size).toBe(1);
  });

  it('reconciles a lost commit response without duplicating or resurrecting accepted text', async () => {
    const f = fixture();
    const commit = f.api.commitOrdinaryDraft.getMockImplementation()!;
    f.api.commitOrdinaryDraft.mockImplementationOnce(async (...args) => { await commit(...args); throw new Error('lost reply'); });
    await expect(f.controller.commit(words('Keep this thought'))).rejects.toThrow('lost reply');
    await f.controller.protect(words('Keep this thought'));
    expect(f.accepted.size).toBe(1);
    expect(f.current().text).toBe('');
    expect(f.reconciled).toHaveBeenCalledOnce();
  });

  it('reconciles a lost autosave response and preserves the revision', async () => {
    const f = fixture();
    const update = f.api.updateOrdinaryDraft.getMockImplementation()!;
    f.api.updateOrdinaryDraft.mockImplementationOnce(async (...args) => { await update(...args); throw new Error('lost reply'); });
    await f.controller.protect(words('Protected'));
    await f.controller.protect(words('New edit'));
    expect(f.current()).toMatchObject({ text: 'New edit', revision: 2 });
  });

  it('releases its queue after a failed write and retains the composing text', async () => {
    const f = fixture();
    f.api.updateOrdinaryDraft.mockRejectedValueOnce(new Error('disk full'));
    await expect(f.controller.protect(words('Pending'))).rejects.toThrow('disk full');
    await f.controller.protect(words('Pending'));
    expect(f.current().text).toBe('Pending');
    expect(f.accepted.size).toBe(0);
  });

  it('stores a title and a task, and writes again when only one of them changed', async () => {
    const f = fixture();
    await f.controller.protect(words('Bring the list', { title: 'Committee' }));
    await f.controller.protect(words('Bring the list', { title: 'Committee', destination: 'task' }));
    await f.controller.protect(words('Bring the list', { title: 'Committee', destination: 'task' }));
    expect(f.api.updateOrdinaryDraft).toHaveBeenCalledTimes(2);
    expect(f.current()).toMatchObject({ text: 'Bring the list', title: 'Committee', destination: 'task' });
  });

  it('sends a name without details as the text, and recognises it when the reply was lost', async () => {
    const f = fixture();
    const commit = f.api.commitOrdinaryDraft.getMockImplementation()!;
    f.api.commitOrdinaryDraft.mockImplementationOnce(async (...args) => { await commit(...args); throw new Error('lost reply'); });
    const task = words('', { title: 'Call the printer', destination: 'task' });
    await expect(f.controller.commit(task)).rejects.toThrow('lost reply');
    expect(f.api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), 0, 'Call the printer', null, null, 'task', null);
    await f.controller.commit(task);
    expect(f.accepted.size).toBe(1);
    expect(f.reconciled).toHaveBeenCalledWith(expect.anything(), task);
  });

  it('protects the choice of formatting, and never reads a name as Markdown', async () => {
    const f = fixture();
    await f.controller.protect(words('**Chairs**', { contentFormat: 'markdown' }));
    await f.controller.protect(words('**Chairs**'));
    expect(f.current()).toMatchObject({ revision: 2, text: '**Chairs**', contentFormat: null });
    await f.controller.commit(words('', { title: '*Chairs*', destination: 'task', contentFormat: 'markdown' }));
    expect(f.api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), 2, '*Chairs*', null, null, 'task', null);
  });

  it('keeps the title of a draft that only has a screenshot', async () => {
    const f = fixture();
    f.api.loadOrdinaryDraft.mockResolvedValueOnce({ ...f.current(), screenshot: { captureId: 'x' } } as unknown as OrdinaryDraft);
    f.api.updateOrdinaryDraft.mockImplementationOnce(async (id, revision, text, pasteHint, title = null, destination = null) => ({ draftId: id, revision: revision + 1, text, pasteHint, title, destination }));
    await f.controller.protect(words('', { title: 'Broken page', destination: 'task' }));
    expect(f.api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), 0, '', null, 'Broken page', 'task', null);
  });
});
