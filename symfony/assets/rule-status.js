const rulePage = document.querySelector('[data-rule-status-page]');

if (rulePage) {
  const status = rulePage.querySelector('[data-rule-status]');
  const list = rulePage.querySelector('[data-rule-list]');
  const form = rulePage.querySelector('[data-rule-form]');
  const heading = rulePage.querySelector('[data-rule-heading]');
  const cancel = rulePage.querySelector('[data-rule-cancel]');
  const save = rulePage.querySelector('[data-rule-save]');
  const reasons = {
    unavailable: 'Indisponible', stale: 'Donnée périmée ou sans date',
    no_realtime: 'Temps réel indisponible', invalid_source: 'Source inconnue', invalid_parameter: 'Paramètre invalide',
  };
  const operators = { lt: 'Inférieur à', lte: 'Inférieur ou égal à', eq: 'Égal à', gte: 'Supérieur ou égal à', gt: 'Supérieur à' };
  let catalog = {};
  let editing = null;

  async function api(url, method = 'GET', body = null) {
    const headers = {};
    if (method !== 'GET') {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour gérer les règles.');
      headers['X-CSRF-Token'] = session.csrfToken;
      if (body !== null) headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, { method, headers, credentials: 'same-origin', cache: 'no-store', body: body === null ? null : JSON.stringify(body) });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Opération impossible.');
    return result;
  }

  function refreshFields(condition = null) {
    const source = catalog[form.elements.source.value];
    if (!source) return;
    const parameter = rulePage.querySelector('[data-rule-parameter]');
    const number = rulePage.querySelector('[data-rule-number]');
    const boolean = rulePage.querySelector('[data-rule-boolean]');
    const hasParameters = Object.hasOwn(source, 'parameters');
    parameter.hidden = !hasParameters;
    form.elements.parameter.disabled = !hasParameters;
    const choices = Object.entries(source.parameters || {});
    form.elements.parameter.replaceChildren(new Option(choices.length ? 'Choisir…' : 'Aucun paramètre disponible', ''),
      ...choices.map(([value, label]) => new Option(label, value)));
    if (condition?.parameter && !Object.hasOwn(source.parameters || {}, condition.parameter)) {
      form.elements.parameter.add(new Option(`${condition.parameter} (indisponible)`, condition.parameter));
    }
    form.elements.parameter.value = condition?.parameter || '';
    form.elements.operator.replaceChildren(...source.operators.map((value) => new Option(operators[value] || value, value)));
    if (condition) form.elements.operator.value = condition.operator;
    const isBoolean = source.type === 'boolean';
    number.hidden = isBoolean;
    boolean.hidden = !isBoolean;
    form.elements.threshold.disabled = isBoolean;
    form.elements.threshold.required = !isBoolean;
    form.elements.boolean.disabled = !isBoolean;
    if (condition) {
      if (isBoolean) form.elements.boolean.value = String(condition.threshold);
      else form.elements.threshold.value = condition.threshold;
    }
    rulePage.querySelector('[data-rule-unit]').textContent = source.unit ? `Unité : ${source.unit}` : '';
    for (const target of form.querySelectorAll('[name="target"]')) target.disabled = form.elements.targetAll.checked;
  }

  function reset() {
    editing = null;
    form.reset();
    heading.textContent = 'Nouvelle règle';
    cancel.hidden = true;
    refreshFields();
  }

  function edit(rule) {
    if (!catalog[rule.source]) throw new Error('Cette source n’est plus disponible.');
    editing = rule.id;
    form.elements.name.value = rule.name;
    form.elements.title.value = rule.title;
    form.elements.message.value = rule.message;
    form.elements.enabled.checked = rule.enabled;
    form.elements.targetAll.checked = rule.targetAll;
    for (const target of form.querySelectorAll('[name="target"]')) target.checked = rule.targets.includes(Number(target.value));
    form.elements.source.value = rule.source;
    form.elements.repeat.value = rule.repeatIntervalSeconds ?? '';
    refreshFields(rule.condition);
    heading.textContent = 'Modifier la règle';
    cancel.hidden = false;
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function button(label, action) {
    const element = document.createElement('button');
    element.type = 'button';
    element.textContent = label;
    element.addEventListener('click', () => action().catch((error) => { status.textContent = error.message; }));
    return element;
  }

  async function load() {
    const result = await api('/api/push/rules');
    list.replaceChildren();
    if (!result.rules.length) {
      status.textContent = 'Aucune règle.';
      return;
    }
    status.textContent = '';
    for (const rule of result.rules) {
      const source = catalog[rule.source];
      const measurement = rule.measurement;
      const parameter = source?.parameters?.[rule.condition.parameter] ?? rule.condition.parameter;
      const value = measurement.value === null
        ? reasons[measurement.reason] || 'Indisponible'
        : `${typeof measurement.value === 'boolean' ? (measurement.value ? 'Oui' : 'Non') : measurement.value}${source?.unit ? ` ${source.unit}` : ''}`;
      const dates = [
        measurement.observedAt ? `observation : ${new Date(measurement.observedAt).toLocaleString('fr-FR')}` : null,
        measurement.collectedAt ? `collecte : ${new Date(measurement.collectedAt).toLocaleString('fr-FR')}` : null,
      ].filter(Boolean).join(', ');
      const item = document.createElement('li');
      item.className = 'trusted-device-item';
      const text = document.createElement('p');
      text.textContent = `${rule.name} — ${rule.enabled ? 'Active' : 'Désactivée'} — ${source?.label || rule.source}${parameter ? ` (${parameter})` : ''} : ${value}${dates ? ` (${dates})` : ''}${rule.activeTargets ? '' : ' — Aucun appareil cible actif'}`;
      item.append(text, button('Modifier', async () => edit(rule)));
      item.append(button(rule.enabled ? 'Désactiver' : 'Activer', async () => {
        await api(`/api/push/rules/${rule.id}/enabled`, 'PATCH', { enabled: !rule.enabled });
        await load();
      }));
      item.append(button('Supprimer', async () => {
        if (!window.confirm('Supprimer cette règle ?')) return;
        await api(`/api/push/rules/${rule.id}`, 'DELETE');
        if (editing === rule.id) reset();
        await load();
      }));
      list.append(item);
    }
  }

  form.elements.source.addEventListener('change', () => refreshFields());
  form.elements.targetAll.addEventListener('change', () => {
    for (const target of form.querySelectorAll('[name="target"]')) target.disabled = form.elements.targetAll.checked;
  });
  cancel.addEventListener('click', reset);
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const source = catalog[form.elements.source.value];
    if (!source) { status.textContent = 'Source indisponible.'; return; }
    const condition = {
      operator: form.elements.operator.value,
      threshold: source.type === 'boolean' ? form.elements.boolean.value === 'true' : Number(form.elements.threshold.value),
      parameter: form.elements.parameter.disabled ? null : form.elements.parameter.value,
    };
    const payload = {
      name: form.elements.name.value.trim(), title: form.elements.title.value.trim(), message: form.elements.message.value.trim(),
      source: form.elements.source.value, condition,
      repeatIntervalSeconds: form.elements.repeat.value === '' ? null : Number(form.elements.repeat.value),
      enabled: form.elements.enabled.checked, targetAll: form.elements.targetAll.checked,
      targets: Array.from(form.querySelectorAll('[name="target"]:checked'), (item) => Number(item.value)),
    };
    save.disabled = true;
    try {
      await api(editing === null ? '/api/push/rules' : `/api/push/rules/${editing}`, editing === null ? 'POST' : 'PUT', payload);
      reset();
      try {
        await load();
        status.textContent = 'Règle enregistrée.';
      } catch {
        status.textContent = 'Règle enregistrée, mais la liste ne peut pas être actualisée.';
      }
    } catch (error) {
      status.textContent = error.message || 'Impossible d’enregistrer la règle.';
    } finally {
      save.disabled = false;
    }
  });

  api('/api/push/sources').then(async (result) => {
    catalog = result.sources;
    form.elements.source.replaceChildren(...Object.entries(catalog).map(([value, source]) => new Option(source.label, value)));
    refreshFields();
    await load();
    save.disabled = false;
  }).catch((error) => { status.textContent = error.message || 'Règles indisponibles.'; });
}
