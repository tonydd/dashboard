const remindersPage = document.querySelector('[data-reminders]');

if (remindersPage) {
  const form = remindersPage.querySelector('[data-reminder-form]');
  const list = remindersPage.querySelector('[data-reminder-list]');
  const status = remindersPage.querySelector('[data-reminder-status]');
  const heading = remindersPage.querySelector('[data-reminder-heading]');
  const cancel = remindersPage.querySelector('[data-reminder-cancel]');
  let editing = null;
  let reminders = [];

  async function api(url, method = 'GET', body = null) {
    const headers = {};
    if (method !== 'GET') {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour gérer les rappels.');
      headers['X-CSRF-Token'] = session.csrfToken;
      if (body !== null) headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, { method, headers, credentials: 'same-origin', cache: 'no-store', body: body === null ? null : JSON.stringify(body) });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Opération impossible.');
    return result;
  }

  function refreshFields(intervalValue = null) {
    const mode = form.elements.mode.value;
    const frequency = form.elements.frequency.value;
    const show = (selector, visible) => {
      const element = remindersPage.querySelector(selector);
      element.hidden = !visible;
      for (const input of element.querySelectorAll('input, select, textarea')) input.disabled = !visible;
    };
    show('[data-recurring]', mode !== 'once');
    show('[data-cron]', mode === 'cron');
    remindersPage.querySelector('[data-guided]').hidden = mode !== 'guided';
    form.elements.frequency.disabled = mode !== 'guided';
    show('[data-interval]', mode === 'guided' && ['interval', 'monthly'].includes(frequency));
    show('[data-time]', mode === 'guided' && frequency !== 'interval');
    show('[data-day]', mode === 'guided' && ['monthly', 'yearly'].includes(frequency));
    show('[data-month]', mode === 'guided' && frequency === 'yearly');
    show('[data-weekdays]', mode === 'guided' && frequency === 'weekly');
    const choices = frequency === 'monthly' ? [1, 2, 3, 4, 6, 12] : [1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30];
    const previous = intervalValue ?? form.elements.interval.value;
    form.elements.interval.replaceChildren(...choices.map((value) => new Option(`${value} ${frequency === 'monthly' ? 'mois' : 'minutes'}`, value)));
    if (choices.includes(Number(previous))) form.elements.interval.value = String(previous);
    for (const target of form.querySelectorAll('[name="target"]')) target.disabled = form.elements.targetAll.checked;
  }

  function payload() {
    const [hour, minute] = form.elements.time.value.split(':').map(Number);
    return {
      title: form.elements.title.value.trim(),
      message: form.elements.message.value.trim(),
      targetAll: form.elements.targetAll.checked,
      targets: Array.from(form.querySelectorAll('[name="target"]:checked'), (item) => Number(item.value)),
      enabled: form.elements.enabled.checked,
      mode: form.elements.mode.value,
      start: form.elements.start.value,
      end: form.elements.mode.value === 'once' ? '' : form.elements.end.value,
      cron: form.elements.cron.value,
      guided: {
        frequency: form.elements.frequency.value,
        interval: Number(form.elements.interval.value),
        hour, minute,
        day: Number(form.elements.day.value),
        month: Number(form.elements.month.value),
        weekdays: Array.from(form.querySelectorAll('[name="weekday"]:checked'), (item) => Number(item.value)),
      },
    };
  }

  function reset() {
    editing = null;
    form.reset();
    heading.textContent = 'Nouveau rappel';
    cancel.hidden = true;
    refreshFields();
  }

  function edit(reminder) {
    const recurrence = reminder.recurrence;
    if (!recurrence) {
      status.textContent = 'Ce rappel ne contient pas de configuration modifiable.';
      return;
    }
    editing = reminder.id;
    form.elements.title.value = reminder.title;
    form.elements.message.value = reminder.message;
    form.elements.enabled.checked = reminder.enabled;
    form.elements.targetAll.checked = reminder.targetAll;
    for (const target of form.querySelectorAll('[name="target"]')) target.checked = reminder.targets.includes(Number(target.value));
    form.elements.mode.value = recurrence.mode;
    form.elements.start.value = recurrence.start;
    form.elements.end.value = recurrence.end || '';
    form.elements.cron.value = reminder.cron || '';
    const guided = recurrence.guided;
    if (guided) {
      form.elements.frequency.value = guided.frequency;
      form.elements.time.value = `${String(guided.hour ?? 9).padStart(2, '0')}:${String(guided.minute ?? 0).padStart(2, '0')}`;
      form.elements.day.value = guided.day ?? 1;
      form.elements.month.value = guided.month ?? 1;
      for (const weekday of form.querySelectorAll('[name="weekday"]')) weekday.checked = (guided.weekdays || []).includes(Number(weekday.value));
    }
    refreshFields(guided?.interval);
    heading.textContent = 'Modifier le rappel';
    cancel.hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function button(label, action, reminder) {
    const element = document.createElement('button');
    element.type = 'button';
    element.textContent = label;
    element.addEventListener('click', () => action(reminder).catch((error) => { status.textContent = error.message; }));
    return element;
  }

  async function load() {
    reminders = (await api('/api/push/reminders')).reminders;
    list.replaceChildren();
    if (!reminders.length) {
      const item = document.createElement('li');
      item.textContent = 'Aucun rappel.';
      list.append(item);
      return;
    }
    const labels = { expired: 'Échéance expirée', no_targets: 'Aucun appareil actif', expired_no_targets: 'Échéance expirée et aucun appareil actif', configuration_error: 'Erreur de configuration', sent: 'Mis en file' };
    for (const reminder of reminders) {
      const item = document.createElement('li');
      item.className = 'trusted-device-item';
      const text = document.createElement('p');
      text.textContent = `${reminder.title} — ${reminder.enabled ? 'Actif' : 'Désactivé'} — ${reminder.next ? `${reminder.enabled ? 'Prochaine échéance' : 'Échéance enregistrée'} : ${reminder.next.replace('T', ' ')}` : 'Aucune échéance'}${labels[reminder.status] ? ` — ${labels[reminder.status]}` : ''}`;
      item.append(text, button('Modifier', async () => edit(reminder), reminder));
      item.append(button(reminder.enabled ? 'Désactiver' : 'Activer', async (entry) => {
        await api(`/api/push/reminders/${entry.id}/enabled`, 'PATCH', { enabled: !entry.enabled });
        await load();
      }, reminder));
      item.append(button('Supprimer', async (entry) => {
        if (!window.confirm('Supprimer ce rappel ?')) return;
        await api(`/api/push/reminders/${entry.id}`, 'DELETE');
        if (editing === entry.id) reset();
        await load();
      }, reminder));
      list.append(item);
    }
  }

  form.elements.mode.addEventListener('change', () => refreshFields());
  form.elements.frequency.addEventListener('change', () => refreshFields());
  form.elements.targetAll.addEventListener('change', () => refreshFields());
  cancel.addEventListener('click', reset);
  remindersPage.querySelector('[data-reminder-preview]').addEventListener('click', async () => {
    if (!form.reportValidity()) return;
    try {
      const result = await api('/api/push/reminders/preview', 'POST', payload());
      status.textContent = `Prochaine échéance : ${result.next.replace('T', ' ')}${result.cron ? ` — cron : ${result.cron}` : ''}.`;
    } catch (error) { status.textContent = error.message; }
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const result = await api(editing === null ? '/api/push/reminders' : `/api/push/reminders/${editing}`, editing === null ? 'POST' : 'PUT', payload());
      reset();
      await load();
      status.textContent = `Rappel enregistré. Prochaine échéance : ${result.next.replace('T', ' ')}.`;
    } catch (error) { status.textContent = error.message; }
  });
  refreshFields();
  load().catch((error) => { status.textContent = error.message || 'Rappels indisponibles.'; });
}
