'use strict';

const eventEditor = document.querySelector('[data-event-editor]');
if (eventEditor) {
  const form = eventEditor.closest('form');
  const source = eventEditor.querySelector('textarea');
  const editor = eventEditor.querySelector('[contenteditable]');
  const tools = eventEditor.querySelector('.event-editor-tools');
  const status = eventEditor.querySelector('[data-editor-status]');
  const selection = window.getSelection();
  let caret;

  source.hidden = true;
  editor.hidden = false;
  tools.hidden = false;
  eventEditor.querySelector('label').removeAttribute('for');
  for (const attr of ['aria-invalid', 'aria-describedby']) {
    if (source.hasAttribute(attr)) editor.setAttribute(attr, source.getAttribute(attr));
  }

  document.addEventListener('selectionchange', () => {
    if (selection.rangeCount && editor.contains(selection.anchorNode) && editor.contains(selection.focusNode)) {
      caret = selection.getRangeAt(0).cloneRange();
    }
  });
  form.addEventListener('submit', () => {
    source.value = editor.innerHTML;
    form.elements.description_format.value = 'html';
  });
  editor.addEventListener('paste', event => {
    event.preventDefault();
    document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
  });
  editor.addEventListener('drop', event => { event.preventDefault(); });
  tools.addEventListener('pointerdown', event => {
    if (event.target.closest('button')) event.preventDefault();
  });
  tools.addEventListener('click', event => {
    const control = event.target.closest('button');
    if (!control) return;
    editor.focus();
    if (caret && editor.contains(caret.commonAncestorContainer)) {
      selection.removeAllRanges();
      selection.addRange(caret);
    }
    const command = control.dataset.eventFormat;
    status.textContent = '';
    if (control.dataset.eventEmoji) {
      document.execCommand('insertText', false, control.dataset.eventEmoji);
      control.closest('details').open = false;
    } else if (command === 'link') {
      const value = window.prompt('Indirizzo HTTPS del link');
      if (!value) return;
      let url;
      try { url = new URL(value); } catch { status.textContent = 'Inserisci un indirizzo valido.'; return; }
      if (url.protocol !== 'https:' || url.username || url.password) {
        status.textContent = 'Usa un indirizzo HTTPS.';
        return;
      }
      if (selection.isCollapsed) {
        const link = document.createElement('a');
        link.href = url.href;
        link.textContent = url.href;
        document.execCommand('insertHTML', false, link.outerHTML);
      } else document.execCommand('createLink', false, url.href);
    } else if (command === 'heading') document.execCommand('formatBlock', false, 'h3');
    else if (command) document.execCommand(command);
  });

  const title = form.elements.title;
  const slug = form.elements.slug;
  const preview = form.querySelector('[data-slug-preview]');
  let editedSlug = slug.value !== '';
  const updatePreview = () => { preview.textContent = slug.value || 'nome-evento'; };
  slug.addEventListener('input', () => {
    editedSlug = slug.value !== '';
    updatePreview();
  });
  title.addEventListener('input', () => {
    if (editedSlug) return;
    slug.value = title.value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
      .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 90).replace(/-+$/g, '');
    updatePreview();
  });
}

const eventForm = document.querySelector('.event-editor');
if (eventForm) {
  const indicator = eventForm.querySelector('[data-event-dirty]');
  const editors = [...eventForm.querySelectorAll('[contenteditable=true]')];
  const recovered = eventForm.hasAttribute('data-event-recovered');
  function snapshot() {
    const data = new FormData(eventForm);
    data.delete('editor_tab');
    const values = [...data].map(([name, value]) => [name, typeof value === 'string' ? value :
      (value.name ? [value.name, value.size, value.lastModified] : null)]);
    return JSON.stringify([values, editors.map(editor => editor.innerHTML)]);
  }
  const initial = snapshot();
  let dirty = false;
  function warn(event) {
    event.preventDefault();
    event.returnValue = '';
  }
  function updateDirty() {
    const changed = recovered || snapshot() !== initial;
    if (changed === dirty) return;
    dirty = changed;
    indicator.textContent = dirty ? 'Modifiche non salvate' : '';
    if (dirty) window.addEventListener('beforeunload', warn);
    else window.removeEventListener('beforeunload', warn);
  }
  eventForm.addEventListener('input', updateDirty);
  eventForm.addEventListener('change', updateDirty);
  eventForm.addEventListener('click', event => {
    if (event.target.closest('[data-event-format], [data-event-emoji], [data-format]')) updateDirty();
  });
  eventForm.addEventListener('submit', () => window.removeEventListener('beforeunload', warn));
  window.addEventListener('pageshow', event => {
    if (event.persisted && dirty) window.addEventListener('beforeunload', warn);
  });
  updateDirty();
}

const agenda = document.querySelector('.event-agenda');
const filters = agenda?.querySelector('[data-agenda-controls]');
if (filters) {
  const search = filters.querySelector('[data-agenda-search]');
  const track = filters.querySelector('[data-agenda-track]');
  const sessions = [...agenda.querySelectorAll('[data-agenda-session]')];
  const slots = [...agenda.querySelectorAll('[data-agenda-slot]')];
  const days = [...agenda.querySelectorAll('[data-agenda-day]')];
  const normalize = value => value.toLocaleLowerCase('it').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
  const text = sessions.map(session => normalize(session.textContent));
  const refresh = () => {
    const term = normalize(search.value.trim());
    const selected = track?.value;
    sessions.forEach((session, index) => {
      const rightTrack = !selected || session.hasAttribute('data-common') || session.dataset.tracks.split(' ').includes(selected);
      session.hidden = !rightTrack || !text[index].includes(term);
    });
    slots.forEach(slot => { slot.hidden = !slot.querySelector('[data-agenda-session]:not([hidden])'); });
    days.forEach(day => { day.hidden = !day.querySelector('[data-agenda-slot]:not([hidden])'); });
    agenda.querySelector('[data-agenda-empty]').hidden = sessions.some(session => !session.hidden);
  };
  filters.hidden = false;
  search.addEventListener('input', refresh);
  track?.addEventListener('change', refresh);
}
