import { describe, expect, it, vi } from 'vitest';
import { ProtectedDraft } from './ordinary-draft';
import type { CaptureApi, CaptureReceipt, OrdinaryDraft } from './types';

function fixture() {
  let record: OrdinaryDraft = { draftId: '01993a2c-0d40-7000-9000-000000000001', revision: 0, text: '', pasteHint: null };
  const accepted = new Map<string, CaptureReceipt>();
  const api = {
    loadOrdinaryDraft: vi.fn(async () => structuredClone(record)),
    updateOrdinaryDraft: vi.fn(async (id, revision, text, pasteHint) => {
      if (id !== record.draftId || revision !== record.revision) throw new Error('CAS');
      record = { draftId: id, revision: revision + 1, text, pasteHint };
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
  } satisfies Pick<CaptureApi, 'loadOrdinaryDraft' | 'updateOrdinaryDraft' | 'commitOrdinaryDraft'>;
  const reconciled = vi.fn();
  return { api, accepted, reconciled, controller: new ProtectedDraft(api, reconciled), current: () => structuredClone(record) };
}

describe('protected draft serialization', () => {
  it('serializes a selection import after protection and uses its returned revision', async () => {
    const f = fixture();
    await f.controller.protect('Existing draft', null);
    const importer = vi.fn(async (draftId: string, revision: number) => {
      const draft = await f.api.updateOrdinaryDraft(draftId, revision, 'Existing draft\n\nSelected passage', null);
      return { status: 'imported' as const, draft, primary: false, sourceUnknown: false };
    });
    await f.controller.importSelection(importer);
    expect(importer).toHaveBeenCalledWith(f.current().draftId, 1);
    await f.controller.commit('Existing draft\n\nSelected passage', null);
    expect(f.api.commitOrdinaryDraft).toHaveBeenCalledWith('01993a2c-0d40-7000-9000-000000000001', 2);
    expect(f.accepted.size).toBe(1);
  });
  it('keeps newer queued typing after a delayed accepted save', async () => {
    const f = fixture();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => { release = resolve; });
    const commit = f.api.commitOrdinaryDraft.getMockImplementation()!;
    f.api.commitOrdinaryDraft.mockImplementationOnce(async (...args) => { const result = await commit(...args); await gate; return result; });
    const saved = f.controller.commit('Submitted thought', null);
    await vi.waitFor(() => expect(f.accepted.size).toBe(1));
    const newer = f.controller.protect('Newer thought', null);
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
    await expect(f.controller.commit('Keep this thought', null)).rejects.toThrow('lost reply');
    await f.controller.protect('Keep this thought', null);
    expect(f.accepted.size).toBe(1);
    expect(f.current().text).toBe('');
    expect(f.reconciled).toHaveBeenCalledOnce();
  });

  it('reconciles a lost autosave response and preserves the revision', async () => {
    const f = fixture();
    const update = f.api.updateOrdinaryDraft.getMockImplementation()!;
    f.api.updateOrdinaryDraft.mockImplementationOnce(async (...args) => { await update(...args); throw new Error('lost reply'); });
    await f.controller.protect('Protected', null);
    await f.controller.protect('New edit', null);
    expect(f.current()).toMatchObject({ text: 'New edit', revision: 2 });
  });

  it('releases its queue after a failed write and retains the composing text', async () => {
    const f = fixture();
    f.api.updateOrdinaryDraft.mockRejectedValueOnce(new Error('disk full'));
    await expect(f.controller.protect('Pending', null)).rejects.toThrow('disk full');
    await f.controller.protect('Pending', null);
    expect(f.current().text).toBe('Pending');
    expect(f.accepted.size).toBe(0);
  });
});
