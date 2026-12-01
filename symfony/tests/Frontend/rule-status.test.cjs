const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

async function until(predicate) {
  for (let i = 0; i < 50; i++) {
    if (predicate()) return;
    await new Promise((resolve) => setImmediate(resolve));
  }
  throw new Error('Timed out waiting for UI state');
}

function setup() {
  function node(value = '') {
    return {
      value, checked: false, disabled: false, children: [],
      append(...children) { this.children.push(...children); },
      add(child) { this.children.push(child); },
      replaceChildren(...children) {
        this.children = children;
        if (children.length && 'value' in children[0]) this.value = String(children[0].value);
      },
      addEventListener(event, callback) { this[event] = callback; },
      scrollIntoView() {},
    };
  }
  const elements = Object.fromEntries(['name', 'title', 'message', 'source', 'parameter', 'operator', 'threshold', 'boolean', 'repeat', 'targetAll', 'enabled'].map((key) => [key, node()]));
  const targets = [node('7'), node('8')];
  const form = node();
  form.elements = elements;
  form.querySelectorAll = (selector) => selector.endsWith(':checked') ? targets.filter((item) => item.checked) : targets;
  form.reset = () => { elements.targetAll.checked = true; elements.enabled.checked = true; };
  const status = node();
  const list = node();
  const nodes = {
    '[data-rule-status]': status, '[data-rule-list]': list, '[data-rule-form]': form,
    '[data-rule-heading]': node(), '[data-rule-cancel]': node(), '[data-rule-save]': node(),
    '[data-rule-parameter]': node(), '[data-rule-number]': node(), '[data-rule-boolean]': node(), '[data-rule-unit]': node(),
  };
  const rules = [{
    id: 12, name: '<test>', title: 'Titre', message: 'Message', source: 'room', enabled: true,
    activeTargets: 0, targetAll: false, targets: [7], repeatIntervalSeconds: 120,
    condition: { operator: 'lt', threshold: 0, parameter: 'kitchen' },
    measurement: { value: null, reason: 'stale', observedAt: null, collectedAt: null },
  }];
  const requests = [];
  let failure = null;
  const fetch = async (url, options) => {
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 'token' }) };
    if (options.method !== 'GET') requests.push({ url, options, body: options.body && JSON.parse(options.body) });
    if (failure && options.method !== 'GET') return { ok: false, json: async () => ({ error: failure }) };
    const data = url.endsWith('/sources') ? { sources: {
      room: { label: 'Pièce', unit: '°C', operators: ['lt', 'gte'], parameters: { kitchen: 'Cuisine' } },
      train: { label: 'Train', unit: null, type: 'boolean', operators: ['eq'] },
      empty: { label: 'Pièce indisponible', operators: ['lt'], parameters: {} },
    } } : url.endsWith('/rules') && options.method === 'GET' ? { rules } : {};
    return { ok: true, json: async () => data };
  };
  vm.runInNewContext(fs.readFileSync('assets/rule-status.js', 'utf8'), {
    document: { querySelector: () => ({ querySelector: (selector) => nodes[selector] }), createElement: node },
    Option: function (text, value) { this.text = text; this.value = value; }, fetch, window: { confirm: () => true },
  });
  return { elements, targets, form, list, status, nodes, requests, fail: (message) => { failure = message; } };
}

test('rules show unavailable state and edit without losing selected targets', async () => {
  const ui = setup();
  await until(() => ui.list.children.length);
  assert.match(ui.list.children[0].children[0].textContent, /<test>.*Pièce.*Cuisine.*périmée.*Aucun appareil cible actif/);
  ui.list.children[0].children[1].click();
  assert.equal(ui.elements.parameter.value, 'kitchen');
  assert.equal(ui.elements.threshold.value, 0);
  assert.equal(ui.targets[0].checked, true);
  assert.equal(ui.targets[1].checked, false);
  await ui.form.submit({ preventDefault() {} });
  assert.equal(ui.requests[0].url, '/api/push/rules/12');
  assert.equal(ui.requests[0].options.method, 'PUT');
  assert.equal(ui.requests[0].options.headers['X-CSRF-Token'], 'token');
  assert.deepEqual(ui.requests[0].body.condition, { operator: 'lt', threshold: 0, parameter: 'kitchen' });
  assert.deepEqual(ui.requests[0].body.targets, [7]);
  assert.equal(ui.requests[0].body.repeatIntervalSeconds, 120);
  ui.list.children[0].children[2].click();
  await until(() => ui.requests.length === 2);
  assert.deepEqual(ui.requests[1].body, { enabled: false });
  ui.list.children[0].children[3].click();
  await until(() => ui.requests.length === 3);
  assert.equal(ui.requests[2].options.method, 'DELETE');
  assert.equal(ui.requests[2].options.headers['X-CSRF-Token'], 'token');
});

test('source choices support booleans, unavailable parameters and API errors', async () => {
  const ui = setup();
  await until(() => ui.list.children.length);
  ui.elements.source.value = 'train';
  ui.elements.source.change();
  assert.equal(ui.nodes['[data-rule-number]'].hidden, true);
  assert.equal(ui.elements.parameter.disabled, true);
  ui.elements.name.value = 'Train';
  ui.elements.title.value = 'Titre';
  ui.elements.message.value = 'Message';
  ui.elements.boolean.value = 'false';
  ui.elements.targetAll.checked = true;
  ui.elements.enabled.checked = true;
  await ui.form.submit({ preventDefault() {} });
  assert.deepEqual(ui.requests[0].body.condition, { operator: 'eq', threshold: false, parameter: null });
  assert.equal(ui.requests[0].body.repeatIntervalSeconds, null);
  ui.elements.source.value = 'empty';
  ui.elements.source.change();
  assert.equal(ui.elements.parameter.value, '');
  assert.equal(ui.elements.parameter.disabled, false);
  assert.match(ui.elements.parameter.children[0].text, /Aucun paramètre disponible/);
  ui.fail('Sélectionnez au moins un appareil.');
  await ui.form.submit({ preventDefault() {} });
  assert.equal(ui.status.textContent, 'Sélectionnez au moins un appareil.');
});
