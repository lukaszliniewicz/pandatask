import { describe, expect, it } from 'vitest';
import { applyFormat, continueLine, formatForKeys, type Format, type TextEdit } from './markdown';

/** The text with its selection written into it: « and », or | for a cursor. */
function read(marked: string): [string, number, number] {
  const cursor = marked.indexOf('|');
  if (cursor !== -1) return [marked.replace('|', ''), cursor, cursor];
  const start = marked.indexOf('«');
  return [marked.replace(/[«»]/g, ''), start, marked.indexOf('»') - 1];
}

function show(text: string, edit: TextEdit | null): string | null {
  if (!edit) return null;
  const next = text.slice(0, edit.from) + edit.insert + text.slice(edit.to);
  const { selectionStart: start, selectionEnd: end } = edit;
  return start === end ? `${next.slice(0, start)}|${next.slice(start)}` : `${next.slice(0, start)}«${next.slice(start, end)}»${next.slice(end)}`;
}

function format(kind: Format, marked: string) {
  const [text, start, end] = read(marked);
  return show(text, applyFormat(kind, text, start, end));
}

function newLine(marked: string) {
  const [text, start, end] = read(marked);
  return show(text, continueLine(text, start, end));
}

describe('bold and italic', () => {
  it.each<[Format, string, string]>([
    ['bold', 'buy «milk» today', 'buy **«milk»** today'],
    ['bold', 'buy **«milk»** today', 'buy «milk» today'],
    ['bold', 'buy «**milk**» today', 'buy «milk» today'],
    ['bold', 'buy« milk »today', 'buy **«milk»** today'],
    ['italic', 'buy **«milk»**', 'buy ***«milk»***'],
    ['bold', 'buy ***«milk»***', 'buy *«milk»*'],
    ['italic', 'buy ***«milk»***', 'buy **«milk»**'],
    ['bold', '«buy **milk** today»', '**«buy milk today»**'],
    ['bold', '«**buy** and **sell**»', '**«buy and sell»**'],
    ['italic', '«2 * 3»', '*«2 * 3»*'],
    ['italic', '«2*3=6»', '*«2\\*3=6»*'],
    ['italic', '*«2\\*3=6»*', '«2\\*3=6»'],
    ['italic', '«a *b* c*d»', '*«a b c\\*d»*'],
    ['bold', '«C:\\Temp\\»', '**«C:\\Temp»**\\'],
    ['italic', '«a **b** c»', '*«a **b** c»*'],
    ['bold', '«a *b* c**d»', '**«a *b* c\\*\\*d»**'],
    ['bold', '«- one\n- two»', '- «**one**\n- **two**»'],
    ['bold', '- «**one**\n- **two**»', '- «one\n- two»'],
    ['bold', '«one\n\ntwo»', '«**one**\n\n**two**»'],
  ])('%s: %s', (kind, before, after) => {
    expect(format(kind, before)).toBe(after);
  });

  it('opens the signs around the cursor, steps out of them, and takes unused ones away', () => {
    expect(format('bold', 'buy |')).toBe('buy **|**');
    expect(format('bold', 'buy **milk|**')).toBe('buy **milk**|');
    expect(format('bold', 'buy **|**')).toBe('buy |');
    expect(format('italic', 'buy *milk|*')).toBe('buy *milk*|');
    expect(format('italic', 'buy **|**')).toBe('buy ***|***');
  });

  it('changes nothing where there are no words', () => {
    expect(format('bold', 'a«  \n »b')).toBe('a«  \n »b');
  });
});

describe('links', () => {
  it('leaves the cursor where something is missing', () => {
    expect(format('link', 'see «the plan» now')).toBe('see [the plan](|) now');
    expect(format('link', 'see «https://example.test/a»')).toBe('see [|](https://example.test/a)');
    expect(format('link', 'see |')).toBe('see [|]()');
    expect(format('link', '«https://example.test/a_(b)»')).toBe('[|](https://example.test/a_(b))');
    expect(format('link', '«https://example.test/a)b»')).toBe('[|](<https://example.test/a)b>)');
  });
});

describe('lists and quotes', () => {
  it.each<[Format, string, string]>([
    ['bullets', 'mi|lk', '- mi|lk'],
    ['bullets', '- mi|lk', 'mi|lk'],
    ['bullets', '|', '- |'],
    ['numbers', '«milk\neggs»', '«1. milk\n2. eggs»'],
    ['numbers', '«- milk\n\n- eggs»', '«1. milk\n\n2. eggs»'],
    ['bullets', '«1. milk\n2. eggs»', '«- milk\n- eggs»'],
    ['bullets', '«- milk\neggs»', '«- milk\n- eggs»'],
    ['quote', 'said| so', '> said| so'],
    ['quote', '> said| so', 'said| so'],
    ['quote', '«- one\n- two»', '«> - one\n> - two»'],
    ['bullets', '«milk\n»eggs', '- «milk»\n\neggs'],
    ['bullets', '|- milk', '|milk'],
  ])('%s: %s', (kind, before, after) => {
    expect(format(kind, before)).toBe(after);
  });

  it('keeps the text below an item out of it', () => {
    expect(format('bullets', 'mi|lk\nThen call.')).toBe('- mi|lk\n\nThen call.');
    expect(format('bullets', 'mi|lk\n- eggs')).toBe('- mi|lk\n- eggs');
  });

  it('takes a line out of the list or quote it was in', () => {
    expect(format('bullets', '- milk\n- eg|gs')).toBe('- milk\n\neg|gs');
    expect(format('quote', '> milk\n> eg|gs')).toBe('> milk\n\neg|gs');
    expect(format('numbers', '1. milk\n2. eg|gs\n3. tea')).toBe('1. milk\n\neg|gs\n\n3. tea');
    expect(format('bullets', '- milk\n«- eggs\n- tea»\n- jam')).toBe('- milk\n\n«eggs\ntea»\n- jam');
    expect(format('bullets', '- milk\n  - eg|gs')).toBe('- milk\n\neg|gs');
    expect(format('bullets', 'milk\n- eg|gs')).toBe('milk\neg|gs');
    expect(format('bullets', '- milk\n\n- eg|gs')).toBe('- milk\n\neg|gs');
  });
});

describe('a new line', () => {
  it.each([
    ['- milk|', '- milk\n- |'],
    ['  - milk|', '  - milk\n  - |'],
    ['9. milk|', '9. milk\n10. |'],
    ['> said|', '> said\n> |'],
    ['> 1. said|', '> 1. said\n> 2. |'],
    ['- mi|lk', '- mi\n- |lk'],
    ['- milk\n- |', '- milk\n\n|'],
    ['> said\n> |', '> said\n\n|'],
    ['- |', '|'],
  ])('%s', (before, after) => {
    expect(newLine(before)).toBe(after);
  });

  it('is left alone outside lists and quotes', () => {
    expect(newLine('milk|')).toBeNull();
    expect(newLine('|- milk')).toBeNull();
    expect(newLine('2 - 1|')).toBeNull();
  });
});

describe('keys', () => {
  const press = (key: string, code: string, more = {}) => formatForKeys({ key, code, ctrlKey: true, metaKey: false, altKey: false, shiftKey: false, ...more });

  it('match the editor in Pandatask on any keyboard layout', () => {
    expect(press('b', 'KeyB')).toBe('bold');
    expect(press('i', 'KeyI')).toBe('italic');
    expect(press('k', 'KeyK')).toBe('link');
    expect(press('и', 'KeyB')).toBe('bold');
    expect(press('*', 'Digit8', { shiftKey: true })).toBe('bullets');
    expect(press('&', 'Digit7', { shiftKey: true })).toBe('numbers');
    expect(press('B', 'KeyB', { shiftKey: true })).toBe('quote');
  });

  it('leave everything else to the text box', () => {
    expect(press('b', 'KeyB', { ctrlKey: false })).toBeNull();
    expect(press('b', 'KeyB', { altKey: true })).toBeNull();
    expect(press('z', 'KeyZ')).toBeNull();
    expect(press('K', 'KeyK', { shiftKey: true })).toBeNull();
  });
});
