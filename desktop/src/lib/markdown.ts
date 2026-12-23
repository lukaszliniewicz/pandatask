/** One replacement in the text box, and where the cursor or selection goes after it. */
export interface TextEdit {
  from: number;
  to: number;
  insert: string;
  selectionStart: number;
  selectionEnd: number;
}

export type Format = 'bold' | 'italic' | 'link' | 'bullets' | 'numbers' | 'quote';

export const FORMATS: { format: Format; label: string; keys: string; path: string }[] = [
  { format: 'bold', label: 'Bold', keys: 'Ctrl+B', path: 'M7 5h6a3.5 3.5 0 0 1 0 7H7zM7 12h7a3.5 3.5 0 0 1 0 7H7z' },
  { format: 'italic', label: 'Italic', keys: 'Ctrl+I', path: 'M10 5h7M7 19h7M14 5l-4 14' },
  { format: 'link', label: 'Link', keys: 'Ctrl+K', path: 'M10 14a4 4 0 0 0 6 .5l3-3a4 4 0 0 0-5.7-5.7l-1.3 1.3M14 10a4 4 0 0 0-6-.5l-3 3a4 4 0 0 0 5.7 5.7l1.3-1.3' },
  { format: 'bullets', label: 'Bulleted list', keys: 'Ctrl+Shift+8', path: 'M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01' },
  { format: 'numbers', label: 'Numbered list', keys: 'Ctrl+Shift+7', path: 'M10 6h10M10 12h10M10 18h10M4 4.5l1.5-.5v4M4 15.5c0-1.5 2.5-1.5 2.5 0 0 1-2.5 2-2.5 3.5h2.7' },
  { format: 'quote', label: 'Quote', keys: 'Ctrl+Shift+B', path: 'M10 7H5v6h5zM10 13c0 2.5-1.5 4-4 4.5M19 7h-5v6h5zM19 13c0 2.5-1.5 4-4 4.5' },
];

/** The letter of a key, by its place where the keyboard writes another script. */
export function letterOf({ key, code }: Pick<KeyboardEvent, 'key' | 'code'>): string {
  return (/^[a-z]$/i.test(key) ? key : code.replace(/^Key/, '')).toLowerCase();
}

/** The same keys as the editor in Pandatask. Digits go by their place on the
 * keyboard, because Shift turns them into other signs. */
export function formatForKeys(event: Pick<KeyboardEvent, 'ctrlKey' | 'metaKey' | 'altKey' | 'shiftKey' | 'key' | 'code'>): Format | null {
  if (!(event.ctrlKey || event.metaKey) || event.altKey) return null;
  const key = letterOf(event);
  if (event.shiftKey) {
    if (key === 'b') return 'quote';
    if (event.code === 'Digit7') return 'numbers';
    return event.code === 'Digit8' ? 'bullets' : null;
  }
  if (key === 'b') return 'bold';
  if (key === 'i') return 'italic';
  return key === 'k' ? 'link' : null;
}

export function applyFormat(format: Format, text: string, start: number, end: number): TextEdit {
  switch (format) {
    case 'bold': return toggleMark(text, start, end, 2);
    case 'italic': return toggleMark(text, start, end, 1);
    case 'link': return addLink(text, start, end);
    default: return toggleLines(format, text, start, end);
  }
}

const LIST_ITEM = /^(\s*)([-*+]|\d{1,9}[.)])(\s+)/;
const QUOTED = /^(\s*)> ?/;
const PREFIX = /^\s*(?:(?:> ?|[-*+]\s+|\d{1,9}[.)]\s+)\s*)*/;

function starsAfter(text: string, at: number): number {
  let count = 0;
  while (text[at + count] === '*') count += 1;
  return count;
}

function starsBefore(text: string, at: number): number {
  let count = 0;
  while (count < at && text[at - count - 1] === '*') count += 1;
  return count;
}

/** One star is italic, two are bold and three are both. */
function has(stars: number, size: 1 | 2): boolean {
  return size === 2 ? stars >= 2 : stars % 2 === 1;
}

function toggleMark(text: string, start: number, end: number, size: 1 | 2): TextEdit {
  const sign = '*'.repeat(size);
  if (start === end) {
    const before = starsBefore(text, start);
    const after = starsAfter(text, start);
    // Nothing was written between the signs yet: take them away again.
    if (before === after && has(after, size)) return { from: start - size, to: start + size, insert: '', selectionStart: start - size, selectionEnd: start - size };
    // At the end of marked words the same key steps out of them.
    if (before === 0 && has(after, size) && !/\s/.test(text[start - 1] ?? ' ')) return { from: start, to: start, insert: '', selectionStart: start + size, selectionEnd: start + size };
    return { from: start, to: start, insert: sign + sign, selectionStart: start + size, selectionEnd: start + size };
  }

  // Marks do not reach over paragraphs or list items, so every line has its own.
  const pieces: { from: number; to: number; stars: number; words: string; marked: boolean }[] = [];
  let lineStart = text.lastIndexOf('\n', start - 1) + 1;
  while (lineStart < end) {
    const newline = text.indexOf('\n', lineStart);
    const lineEnd = newline === -1 ? text.length : newline;
    let from = Math.max(start, lineStart + PREFIX.exec(text.slice(lineStart, lineEnd))![0].length);
    let to = Math.min(end, lineEnd);
    while (from < to && /[\s*]/.test(text[from])) from += 1;
    // A backslash right before the closing sign would undo it.
    while (to > from && /[\s*\\]/.test(text[to - 1])) to -= 1;
    if (from < to) {
      const stars = Math.min(starsBefore(text, from), starsAfter(text, to));
      const words = text.slice(from, to);
      const plain = withoutMarks(words, size, has(stars, size));
      pieces.push({ from: from - stars, to: to + stars, stars, words: plain, marked: has(stars, size) && plain === words });
    }
    lineStart = lineEnd + 1;
  }
  if (!pieces.length) return { from: start, to: start, insert: '', selectionStart: start, selectionEnd: end };

  const remove = pieces.every((piece) => piece.marked);
  const { from } = pieces[0];
  const { to } = pieces[pieces.length - 1];
  let insert = '';
  let at = from;
  let around = 0;
  for (const piece of pieces) {
    around = remove ? piece.stars - size : has(piece.stars, size) ? piece.stars : piece.stars + size;
    const stars = '*'.repeat(around);
    insert += text.slice(at, piece.from) + stars + piece.words + stars;
    at = piece.to;
  }
  // One stretch of words stays selected without its signs, ready for the next key.
  if (pieces.length > 1) around = 0;
  return { from, to, insert, selectionStart: from + around, selectionEnd: from + insert.length - around };
}

/** Words without the pairs of marks of this size inside them. A star without a
 * partner is a sign of its own, as in 2*3, and must not end the new mark.
 * Words that stand between marks already can also pair with those. */
function withoutMarks(words: string, size: 1 | 2, between: boolean): string {
  const paired = new Set<number>();
  let open = between ? -1 : null;
  const marks = [...words.matchAll(/\*+/g)].filter(({ 0: stars, index }) => {
    const alone = /\s/.test(words[index - 1]) && /\s/.test(words[index + stars.length]);
    return !alone && words[index - 1] !== '\\' && has(stars.length, size);
  });
  for (const { 0: stars, index } of marks) {
    if (open !== null && /\S/.test(words[index - 1])) {
      paired.add(open).add(index);
      open = null;
    } else if (/\S/.test(words[index + stars.length])) open = index;
  }
  if (between && open !== null) paired.add(open);
  let result = '';
  let at = 0;
  for (const { 0: stars, index } of marks) {
    result += words.slice(at, index) + (paired.has(index) ? '' : '\\*'.repeat(size)) + stars.slice(size);
    at = index + stars.length;
  }
  return result + words.slice(at);
}

function addLink(text: string, start: number, end: number): TextEdit {
  const words = text.slice(start, end);
  const address = /^(?:https?:\/\/|www\.|mailto:)\S+$/i.test(words.trim());
  // A bracket without its partner would end the address early.
  const even = words.split('(').length === words.split(')').length;
  const insert = address ? `[](${even ? words.trim() : `<${words.trim()}>`})` : `[${words}]()`;
  // The cursor goes to the half that is still missing.
  const cursor = start + (address || !words ? 1 : insert.length - 1);
  return { from: start, to: end, insert, selectionStart: cursor, selectionEnd: cursor };
}

/** A line with words that is neither an item nor a quote. */
function isPlain(line: string): boolean {
  return line.trim() !== '' && !LIST_ITEM.test(line) && !QUOTED.test(line);
}

function toggleLines(format: 'bullets' | 'numbers' | 'quote', text: string, start: number, end: number): TextEdit {
  const from = text.lastIndexOf('\n', start - 1) + 1;
  // A selection that ends right after a line break does not include the next line.
  const lastCharacter = end > start && text[end - 1] === '\n' ? end - 1 : end;
  const newline = text.indexOf('\n', lastCharacter);
  const to = newline === -1 ? text.length : newline;
  const lines = text.slice(from, to).split('\n');
  const filled = (line: string) => lines.length === 1 || line.trim() !== '';
  const holds = (line: string) => {
    if (format === 'quote') return QUOTED.test(line);
    const sign = LIST_ITEM.exec(line)?.[2];
    return sign !== undefined && /\d/.test(sign) === (format === 'numbers');
  };
  const remove = lines.filter(filled).every(holds);
  let number = 0;
  const changed = lines.map((line) => {
    if (!filled(line)) return line;
    if (format === 'quote') return remove ? line.replace(QUOTED, '$1') : `> ${line}`;
    const bare = line.replace(LIST_ITEM, '$1');
    if (remove) return bare.trimStart();
    number += 1;
    const [indent] = /^\s*/.exec(bare)!;
    return `${indent}${format === 'numbers' ? `${number}.` : '-'} ${bare.slice(indent.length)}`;
  });
  let insert = changed.join('\n');
  // Markdown reads a plain line right below an item as more of that item, and
  // a number right below a plain line as more of that line.
  const above = from > 0 ? text.slice(0, from - 1).split('\n').pop()! : '';
  const below = text.slice(to + 1).split('\n', 1)[0];
  const first = from + (isPlain(changed[0]) && above.trim() && !isPlain(above) ? 1 : 0);
  if (first > from) insert = `\n${insert}`;
  const cursor = from + insert.length;
  const last = changed[changed.length - 1];
  if (isPlain(last) ? /^\s*\d/.test(below) && LIST_ITEM.test(below) : last.trim() && isPlain(below)) insert += '\n';
  if (lines.length > 1) return { from, to, insert, selectionStart: first, selectionEnd: cursor };
  const place = (at: number) => Math.max(first, cursor - (to - Math.min(at, to)));
  return { from, to, insert, selectionStart: place(start), selectionEnd: place(end) };
}

/** A new line inside a list or a quote goes on with it, and an empty item ends
 * it. Null leaves the key to the text box. */
export function continueLine(text: string, start: number, end: number): TextEdit | null {
  const from = text.lastIndexOf('\n', start - 1) + 1;
  const newline = text.indexOf('\n', start);
  const line = text.slice(from, newline === -1 ? text.length : newline);
  const prefix = PREFIX.exec(line)![0];
  if (!prefix.trim() || start < from + prefix.trimEnd().length) return null;
  if (start === end && line === prefix) {
    // An empty line in between, or what follows would still belong to the item.
    const insert = from > 0 && text.slice(0, from - 1).split('\n').pop()!.trim() ? '\n' : '';
    return { from, to: from + line.length, insert, selectionStart: from + insert.length, selectionEnd: from + insert.length };
  }
  const next = prefix.replace(/(\d{1,9})([.)]\s+)$/, (_, number: string, rest: string) => `${Number(number) + 1}${rest}`);
  const cursor = start + 1 + next.length;
  return { from: start, to: end, insert: `\n${next}`, selectionStart: cursor, selectionEnd: cursor };
}
