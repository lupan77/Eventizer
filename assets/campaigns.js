'use strict';

class EmailComposerError extends Error {}

const audience = document.querySelector('[data-campaign-audience]');
if (audience) {
  const form = audience.form;
  const eventField = form.querySelector('[data-campaign-event]');
  const eventSelect = form.elements.event_id;
  const count = form.querySelector('[data-campaign-count]');
  const countUrl = count.closest('[data-campaign-count-url]').dataset.campaignCountUrl;
  let pending;
  const updateAudience = async () => {
    const isEvent = audience.value === 'event';
    eventField.hidden = !isEvent;
    pending?.abort();
    if (isEvent && !eventSelect.value) {
      count.textContent = 'Scegli un evento per vedere il conteggio.';
      return;
    }
    const request = pending = new AbortController();
    const url = new URL(countUrl, window.location.href);
    url.searchParams.set('audience', audience.value);
    if (isEvent) url.searchParams.set('e', eventSelect.value);
    count.textContent = 'Conteggio destinatari in corso…';
    try {
      const response = await fetch(url, {signal: request.signal});
      if (!response.ok) throw new Error();
      const result = await response.json();
      if (!request.signal.aborted) count.textContent = result.count === 1
        ? '1 iscritto destinatario' : `${result.count} iscritti destinatari`;
    } catch {
      if (!request.signal.aborted) count.textContent = 'Conteggio non disponibile.';
    }
  };
  audience.addEventListener('change', updateAudience);
  eventSelect.addEventListener('change', updateAudience);
  updateAudience();

  const timing = form.querySelector('[data-campaign-send]');
  if (timing) {
    const date = form.elements.send_at;
    const updateTiming = () => { date.closest('label').hidden = form.elements.when.value !== 'later'; };
    timing.addEventListener('change', updateTiming);
    updateTiming();
  }
}

for (const emailEditor of document.querySelectorAll('[data-campaign-editor]')) {
  const form = emailEditor.closest('form');
  const source = emailEditor.querySelector('textarea');
  const rich = emailEditor.querySelector('[contenteditable]');
  const tools = emailEditor.querySelector('.campaign-tools');
  const file = emailEditor.querySelector('[data-campaign-file]');
  const status = emailEditor.querySelector('[data-editor-status]');
  const send = form.querySelector('[data-campaign-send]');
  const unsaved = form.querySelector('[data-campaign-unsaved]');
  let uploading = false;
  const draft = () => [audience.value, audience.value === 'event' ? form.elements.event_id.value : '',
    form.elements.subject.value.trim(), rich.innerHTML];
  const savedDraft = send ? JSON.stringify(draft()) : null;
  const updateSend = () => {
    if (!send) return;
    const dirty = JSON.stringify(draft()) !== savedDraft;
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
    if (selection.rangeCount && rich.contains(selection.anchorNode) && rich.contains(selection.focusNode)) {
      savedRange = selection.getRangeAt(0).cloneRange();
    }
  };
  source.hidden = true;
  rich.hidden = false;
  tools.hidden = false;
  emailEditor.querySelector('label[for="' + CSS.escape(source.id) + '"]')?.removeAttribute('for');
  for (const attr of ['aria-invalid', 'aria-describedby']) {
    if (source.hasAttribute(attr)) rich.setAttribute(attr, source.getAttribute(attr));
  }
  document.addEventListener('selectionchange', remember);
  if (send) {
    form.addEventListener('input', updateSend);
    form.addEventListener('change', updateSend);
    window.addEventListener('pageshow', updateSend);
  }
  const template = form.elements.reminder_template;
  form.addEventListener('submit', event => {
    if (uploading) {
      event.preventDefault();
      return;
    }
    if (template?.value === 'standard' && emailEditor.closest('[data-reminder-has-custom="1"]') &&
        !window.confirm('Salvando con il messaggio standard, il testo personalizzato del promemoria verrà eliminato. Continuare?')) {
      event.preventDefault();
      template.value = 'custom';
      template.dispatchEvent(new Event('change', {bubbles: true}));
      return;
    }
    source.value = rich.innerHTML;
  });

  if (template) {
    const updateTemplate = () => { emailEditor.querySelector('[data-email-content]').hidden = template.value === 'standard'; };
    template.addEventListener('change', updateTemplate);
    updateTemplate();
  }

  const preview = emailEditor.querySelector('[data-email-preview]');
  const test = emailEditor.querySelector('[data-email-test]');
  let refreshPreview = () => {};
  const requestEmail = async (action, signal) => {
    const data = new FormData();
    data.set('csrf', form.elements.csrf.value);
    data.set('action', action);
    data.set(source.name, rich.innerHTML);
    for (const name of ['subject', 'audience', 'event_id', 'reminder_template']) {
      if (form.elements[name]) data.set(name, form.elements[name].value);
    }
    if (action === 'send-test') data.set('test_recipient', test.dataset.emailTest);
    const response = await fetch(emailEditor.dataset.emailEndpoint, {method: 'POST', body: data, signal});
    const result = await response.json();
    if (result.error) throw new EmailComposerError(result.error);
    if (!response.ok) throw new Error();
    return result;
  };
  if (preview) {
    const toggle = preview.querySelector('[data-email-preview-toggle]');
    const previewStatus = preview.querySelector('[data-email-preview-status]');
    const body = preview.querySelector('[data-email-body]');
    const subject = preview.querySelector('[data-email-subject]');
    const desktop = window.matchMedia('(min-width: 60rem)');
    let pending;
    let timer;
    refreshPreview = () => {
      window.clearTimeout(timer);
      pending?.abort();
      if (!desktop.matches && toggle.getAttribute('aria-expanded') !== 'true') return;
      body.hidden = true;
      subject.textContent = '';
      previewStatus.textContent = 'Aggiornamento anteprima…';
      timer = window.setTimeout(async () => {
        const request = pending = new AbortController();
        try {
          const result = await requestEmail('preview', request.signal);
          if (request.signal.aborted) return;
          subject.textContent = result.subject || 'Nessun oggetto';
          body.innerHTML = result.html;
          for (const link of body.querySelectorAll('a[href]')) link.removeAttribute('href');
          body.hidden = false;
          previewStatus.textContent = '';
        } catch (error) {
          if (!request.signal.aborted) previewStatus.textContent = error instanceof EmailComposerError
            ? error.message : 'Anteprima non disponibile.';
        }
      }, 250);
    };
    toggle.addEventListener('click', () => {
      const open = toggle.getAttribute('aria-expanded') !== 'true';
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = open ? 'Nascondi anteprima email' : 'Mostra anteprima email';
      preview.toggleAttribute('data-open', open);
      refreshPreview();
    });
    desktop.addEventListener('change', refreshPreview);
    rich.addEventListener('input', refreshPreview);
    form.elements.subject?.addEventListener('input', refreshPreview);
    form.elements.audience?.addEventListener('change', refreshPreview);
    template?.addEventListener('change', refreshPreview);
    preview.hidden = false;
    refreshPreview();
  }
  let testing = false;
  if (test) {
    test.closest('[data-email-test-controls]').hidden = false;
    const testStatus = emailEditor.querySelector('[data-email-test-status]');
    test.addEventListener('click', async () => {
      if (testing || uploading || (form.elements.subject && !form.elements.subject.reportValidity())) return;
      testing = test.disabled = true;
      testStatus.textContent = 'Invio della prova in corso…';
      try {
        const result = await requestEmail('send-test');
        testStatus.textContent = result.message;
      } catch (error) {
        testStatus.textContent = error instanceof EmailComposerError ? error.message :
          'Esito della prova non disponibile. Verifica la ricezione prima di riprovare.';
      } finally {
        testing = false;
        test.disabled = uploading;
      }
    });
  }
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
    refreshPreview();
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
    if (test) test.disabled = true;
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
      if (test) test.disabled = testing;
      updateSend();
      refreshPreview();
    }
  });
}

function updateReminderState(form) {
  const state = form.querySelector('[data-reminder-state]');
  const days = form.elements.reminder_days;
  const start = form.elements.start;
  const dateFormat = new Intl.DateTimeFormat('it-IT', {day: 'numeric', month: 'long', timeZone: 'UTC'});
  const romeFormat = new Intl.DateTimeFormat('en-GB', {timeZone: 'Europe/Rome', timeZoneName: 'longOffset'});
  const catchupMs = 24 * 60 * 60 * 1000;
  const romeOffset = time => {
    const zone = romeFormat.formatToParts(time).find(part => part.type === 'timeZoneName').value;
    const [hours, minutes = 0, seconds = 0] = zone.slice(3).split(':').map(Number);
    return (Math.abs(hours) * 3600 + minutes * 60 + seconds) * (zone[3] === '-' ? -1000 : 1000);
  };
  const update = () => {
    if (!days.value) { state.textContent = 'Disattivato'; return; }
    if (!days.validity.valid) { state.textContent = 'Imposta un anticipo da 1 a 30 giorni.'; return; }
    const date = new Date(`${start.value}Z`);
    if (Number.isNaN(date.getTime())) { state.textContent = 'Attivo · Imposta la data dell’evento.'; return; }
    date.setUTCDate(date.getUTCDate() - Number(days.value));
    const wallTime = date.getTime();
    const laterOffset = romeOffset(wallTime + catchupMs);
    const candidate = wallTime - laterOffset;
    // Match PostgreSQL: use the offset after a fall overlap, before a spring gap.
    const due = romeOffset(candidate) === laterOffset ? candidate : wallTime - romeOffset(wallTime - catchupMs);
    const now = Date.now();
    if (due > now) state.textContent = `Attivo · Invio previsto il ${dateFormat.format(date)}`;
    else if (due > now - catchupMs) state.textContent = "Attivo · Invio imminente (l'anticipo è già trascorso)";
    else state.textContent = "Non verrà inviato · l'anticipo supera i giorni mancanti all'evento";
  };
  days.addEventListener('input', update);
  start.addEventListener('input', update);
  start.addEventListener('change', update);
  update();
}

const reminderState = document.querySelector('[data-reminder-state]');
if (reminderState) updateReminderState(reminderState.closest('form'));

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
