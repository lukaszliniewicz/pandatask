// A small editable combobox. IDs stay separate from display names and typed text.
export function bindPicker(input, list, onSelect) {
  let options = [], selected = null, filtered = [], active = -1;
  const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; };
  const choose = (option) => {
    selected = option;
    input.value = option.label;
    input.setCustomValidity('');
    close();
    onSelect(option.id);
  };
  const highlight = () => {
    for (const [index, item] of [...list.children].entries()) item.setAttribute('aria-selected', String(index === active));
    if (active >= 0) {
      input.setAttribute('aria-activedescendant', list.children[active].id);
      list.children[active].scrollIntoView?.({ block: 'nearest' });
    } else input.removeAttribute('aria-activedescendant');
  };
  const render = () => {
    const query = selected?.label === input.value ? '' : input.value.trim().toLocaleLowerCase();
    filtered = options.filter((option) => option.label.toLocaleLowerCase().includes(query));
    list.replaceChildren();
    active = -1;
    for (const [index, option] of filtered.entries()) {
      const item = document.createElement('li');
      item.id = `${list.id}-${index}`;
      item.setAttribute('role', 'option');
      item.setAttribute('aria-selected', 'false');
      item.textContent = option.label;
      item.addEventListener('mousedown', (event) => event.preventDefault());
      item.addEventListener('click', () => choose(option));
      list.append(item);
    }
    if (!filtered.length) {
      const empty = document.createElement('li');
      empty.textContent = 'No matches';
      empty.setAttribute('role', 'presentation');
      list.append(empty);
    }
    list.hidden = false;
    input.setAttribute('aria-expanded', 'true');
    input.removeAttribute('aria-activedescendant');
    const boundary = input.closest('.capture-scroll')?.getBoundingClientRect();
    if (boundary) {
      const rect = input.getBoundingClientRect();
      const below = boundary.bottom - rect.bottom, above = rect.top - boundary.top;
      const flip = below < Math.min(180, list.scrollHeight) && above > below;
      list.classList.toggle('above', flip);
      list.style.maxHeight = `${Math.max(50, Math.min(180, (flip ? above : below) - 6))}px`;
    }
  };
  input.addEventListener('focus', render);
  input.addEventListener('click', render);
  input.addEventListener('input', () => {
    input.setCustomValidity('Choose a result from the list.');
    onSelect('');
    render();
  });
  input.addEventListener('blur', close);
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      event.preventDefault(); event.stopPropagation();
      if (selected) { input.value = selected.label; input.setCustomValidity(''); onSelect(selected.id); }
      close();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (list.hidden) render();
      if (!filtered.length) return;
      active = event.key === 'ArrowDown' ? (active + 1) % filtered.length : (active <= 0 ? filtered.length - 1 : active - 1);
      highlight();
    } else if (event.key === 'Enter' && !list.hidden) {
      event.preventDefault();
      if (active >= 0) choose(filtered[active]);
      else if (filtered.length === 1) choose(filtered[0]);
    }
  });
  return {
    setOptions(items, id) {
      options = items;
      selected = options.find((option) => option.id === id) || null;
      input.value = selected?.label || '';
      input.setCustomValidity(selected ? '' : 'Choose a result from the list.');
      close();
    },
    select(id) { this.setOptions(options, id); },
  };
}
