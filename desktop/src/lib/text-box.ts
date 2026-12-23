/** How far down the text at `start` stands in a text box. A copy of the box, in
 * its place for a moment, measures what comes before. */
export function heightAbove(box: HTMLTextAreaElement, start: number): number {
  const copy = box.cloneNode() as HTMLTextAreaElement;
  copy.removeAttribute('id');
  copy.style.cssText = `position:absolute;visibility:hidden;min-height:0;height:0;width:${box.offsetWidth}px`;
  box.after(copy);
  copy.value = '';
  const oneLine = copy.scrollHeight;
  copy.value = box.value.slice(0, start);
  const height = copy.scrollHeight - oneLine;
  copy.remove();
  return height;
}
