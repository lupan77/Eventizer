'use strict';

const audience = document.querySelector('[data-campaign-audience]');
if (audience) {
  const eventField = document.querySelector('[data-campaign-event]');
  const updateAudience = () => { eventField.hidden = audience.value !== 'event'; };
  audience.addEventListener('change', updateAudience);
  updateAudience();
}

const emailEditor = document.querySelector('[data-campaign-editor]');
if (emailEditor) {
  const form = emailEditor.closest('form');
  const source = emailEditor.querySelector('textarea');
  const rich = emailEditor.querySelector('[contenteditable]');
  const tools = emailEditor.querySelector('.campaign-tools');
  const file = emailEditor.querySelector('[data-campaign-file]');
  const status = emailEditor.querySelector('[data-editor-status]');
  const send = form.querySelector('[data-campaign-send]');
  const unsaved = form.querySelector('[data-campaign-unsaved]');
  const hasUnsavedTest = send?.disabled;
  let uploading = false;
  const draft = () => [audience.value, audience.value === 'event' ? form.elements.event_id.value : '',
    form.elements.subject.value.trim(), rich.innerHTML];
  const savedDraft = send ? JSON.stringify(draft()) : null;
  const updateSend = () => {
    if (!send) return;
    const dirty = hasUnsavedTest || JSON.stringify(draft()) !== savedDraft;
    send.disabled = uploading || dirty;
    unsaved.hidden = !dirty;
  };
  let savedRange;
  const selection = window.getSelection();
  const restore = () => {
    rich.focus();
    if (savedRange && rich.contains(savedRange.commonAncestorContainer)) {
      selection.removeAllRanges();
      selection.addRange(savedRange);
    }
  };
  const remember = () => {
    if (selection.rangeCount && rich.contains(selection.anchorNode)) savedRange = selection.getRangeAt(0).cloneRange();
  };
  source.hidden = true;
  rich.hidden = false;
  tools.hidden = false;
  const preview = emailEditor.querySelector('[data-email-preview]');
  if (preview) preview.hidden = false;
  for (const attr of ['aria-invalid', 'aria-describedby']) {
    if (source.hasAttribute(attr)) rich.setAttribute(attr, source.getAttribute(attr));
  }
  document.addEventListener('selectionchange', remember);
  if (send) {
    form.addEventListener('input', updateSend);
    form.addEventListener('change', updateSend);
    window.addEventListener('pageshow', updateSend);
  }
  form.addEventListener('submit', () => { source.value = rich.innerHTML; });
  rich.addEventListener('paste', event => {
    event.preventDefault();
    document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
  });
  rich.addEventListener('drop', event => { event.preventDefault(); });
  tools.addEventListener('mousedown', event => {
    if (event.target.closest('button')) event.preventDefault();
  });
  tools.addEventListener('click', event => {
    const control = event.target.closest('button[data-format]');
    if (!control) return;
    const command = control.dataset.format;
    if (command === 'image') {
      file?.click();
      return;
    }
    restore();
    if (command === 'link') {
      const address = window.prompt('Indirizzo HTTPS del link');
      if (!address) return;
      let url;
      try { url = new URL(address); } catch { status.textContent = 'Indirizzo non valido.'; return; }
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
    } else if (command === 'font-smaller' || command === 'font-larger') {
      const size = Number.parseInt(document.queryCommandValue('fontSize'), 10) || 3;
      const next = Math.max(1, Math.min(7, size + (command === 'font-larger' ? 1 : -1)));
      document.execCommand('styleWithCSS', false, false);
      document.execCommand('fontSize', false, String(next));
    } else if (command === 'heading') document.execCommand('formatBlock', false, 'h2');
    else document.execCommand(command);
    updateSend();
  });
  file?.addEventListener('change', async () => {
    const image = file.files[0];
    if (!image) return;
    const alt = window.prompt('Descrizione dell’immagine', image.name);
    if (alt === null) { file.value = ''; return; }
    const data = new FormData();
    data.append('csrf', form.elements.csrf.value);
    data.append('image', image);
    status.textContent = 'Caricamento immagine…';
    const submits = form.querySelectorAll('.campaign-compose button[name=action]');
    for (const submit of submits) submit.disabled = true;
    uploading = true;
    updateSend();
    try {
      const response = await fetch(emailEditor.dataset.upload, {method: 'POST', body: data});
      if (!response.ok) throw new Error();
      const result = await response.json();
      const element = document.createElement('img');
      element.src = result.url;
      element.alt = alt.slice(0, 150);
      element.dataset.mailImage = result.token;
      restore();
      document.execCommand('insertHTML', false, element.outerHTML);
      status.textContent = 'Immagine inserita.';
    } catch {
      status.textContent = 'Caricamento non riuscito. Usa JPG o PNG fino a 500 kB.';
    } finally {
      file.value = '';
      for (const submit of submits) submit.disabled = false;
      uploading = false;
      updateSend();
    }
  });
}

const report = document.querySelector('[data-campaign-report]');
if (report) {
  const state = report.querySelector('[data-campaign-state]');
  const timing = report.querySelector('[data-report-timing]');
  const pause = report.querySelector('[data-report-pause]');
  const connection = report.querySelector('[data-report-connection]');
  const finished = () => ['Concluso', 'Annullato'].includes(state.textContent.trim());
  const refresh = async () => {
    try {
      const response = await fetch(report.dataset.campaignReport, {headers: {'Accept': 'application/json'}});
      if (!response.ok) throw new Error();
      const data = await response.json();
      if (state.textContent !== data.state) state.textContent = data.state;
      for (const cell of report.querySelectorAll('[data-count]')) cell.textContent = data.counts[cell.dataset.count];
      timing.textContent = [data.started && 'Avvio ' + data.started, data.finished && 'Fine ' + data.finished].filter(Boolean).join(' · ');
      pause.hidden = !data.paused;
      connection.textContent = '';
    } catch { connection.textContent = 'Aggiornamento momentaneamente non disponibile.'; }
    if (!finished()) window.setTimeout(refresh, 3000);
  };
  if (!finished()) window.setTimeout(refresh, 3000);
}
