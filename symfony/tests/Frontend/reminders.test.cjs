const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

test('guided preview and save use the same validated payload and CSRF', async () => {
  const field = (value = '') => ({ value, disabled: false, checked: false, addEventListener(event, callback) { this[event] = callback; } });
  const elements = {
    title: field('Rappel'), message: field('Message'), mode: field('guided'), start: field('2030-01-01T10:00'),
    end: field(''), cron: field(''), frequency: field('monthly'), interval: field('1'),
    time: field('09:30'), day: field('31'), month: field('1'), targetAll: field(), enabled: field(),
  };
  elements.enabled.checked = true;
  elements.interval.replaceChildren = function (...options) { this.options = options; };
  const target = { value: '7', checked: true, disabled: false };
  const weekday = { value: '1', checked: false };
  const wrappers = {};
  for (const [name, inputs] of Object.entries({
    recurring: [elements.end], cron: [elements.cron], interval: [elements.interval], time: [elements.time],
    day: [elements.day], month: [elements.month], weekdays: [weekday],
  })) wrappers[`[data-${name}]`] = { hidden: false, querySelectorAll: () => inputs };
  wrappers['[data-guided]'] = { hidden: false };
  const form = {
    elements,
    addEventListener(event, callback) { this[event] = callback; },
    querySelectorAll(selector) {
      if (selector === '[name="target"]') return [target];
      if (selector === '[name="target"]:checked') return target.checked ? [target] : [];
      if (selector === '[name="weekday"]') return [weekday];
      if (selector === '[name="weekday"]:checked') return weekday.checked ? [weekday] : [];
      return [];
    },
    reportValidity: () => true,
    reset() {},
  };
  const status = { textContent: '' };
  const list = { replaceChildren() {}, append() {} };
  const preview = { addEventListener(event, callback) { this[event] = callback; } };
  const cancel = { hidden: true, addEventListener(event, callback) { this[event] = callback; } };
  const heading = {};
  const nodes = { '[data-reminder-form]': form, '[data-reminder-list]': list, '[data-reminder-status]': status,
    '[data-reminder-heading]': heading, '[data-reminder-cancel]': cancel, '[data-reminder-preview]': preview, ...wrappers };
  const page = { querySelector: (selector) => nodes[selector] };
  const requests = [];
  const fetch = async (url, options) => {
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 'token' }) };
    if (options.method !== 'GET') requests.push({ url, options, body: JSON.parse(options.body) });
    const data = options.method === 'GET' ? { reminders: [] } : { id: 1, next: '2030-01-31T09:30', cron: '30 9 31 */1 *' };
    return { ok: true, json: async () => data };
  };
  vm.runInNewContext(fs.readFileSync('assets/reminders.js', 'utf8'), {
    document: { querySelector: () => page, createElement: () => ({}) }, fetch,
    Option: function (text, value) { this.text = text; this.value = value; }, window: {},
  });
  await preview.click();
  assert.match(status.textContent, /2030-01-31 09:30.*30 9 31/);
  await form.submit({ preventDefault() {} });
  assert.equal(requests[0].url, '/api/push/reminders/preview');
  assert.equal(requests[1].url, '/api/push/reminders');
  assert.equal(requests[0].options.headers['X-CSRF-Token'], 'token');
  assert.deepEqual(requests[0].body, requests[1].body);
  assert.deepEqual(requests[0].body.targets, [7]);
  assert.deepEqual(requests[0].body.guided, {
    frequency: 'monthly', interval: 1, hour: 9, minute: 30, day: 31, month: 1, weekdays: [],
  });
  assert.match(status.textContent, /Rappel enregistré/);
});

test('editing and toggling retain the selected targets and recurrence', async () => {
  const field = (value = '') => ({ value, disabled: false, checked: false, addEventListener(event, callback) { this[event] = callback; } });
  const elements = {
    title: field(), message: field(), mode: field('once'), start: field(), end: field(), cron: field(),
    frequency: field('interval'), interval: field('1'), time: field('09:00'), day: field('1'), month: field('1'),
    targetAll: field(), enabled: field(),
  };
  elements.interval.replaceChildren = function (...options) { this.options = options; };
  const targets = [{ value: '7', checked: false }, { value: '8', checked: false }];
  const weekdays = [{ value: '1', checked: false }, { value: '2', checked: false }];
  const wrappers = {};
  for (const [name, inputs] of Object.entries({
    recurring: [elements.end], cron: [elements.cron], interval: [elements.interval], time: [elements.time],
    day: [elements.day], month: [elements.month], weekdays,
  })) wrappers[`[data-${name}]`] = { querySelectorAll: () => inputs };
  wrappers['[data-guided]'] = {};
  const form = {
    elements,
    addEventListener(event, callback) { this[event] = callback; },
    querySelectorAll(selector) {
      if (selector === '[name="target"]') return targets;
      if (selector === '[name="target"]:checked') return targets.filter((item) => item.checked);
      if (selector === '[name="weekday"]') return weekdays;
      if (selector === '[name="weekday"]:checked') return weekdays.filter((item) => item.checked);
      return [];
    },
    scrollIntoView() {}, reset() {},
  };
  function node() {
    return {
      children: [], append(...children) { this.children.push(...children); },
      replaceChildren() { this.children = []; },
      addEventListener(event, callback) { this[event] = callback; },
    };
  }
  const list = node();
  const status = {};
  const cancel = node();
  const preview = node();
  const heading = {};
  const nodes = { '[data-reminder-form]': form, '[data-reminder-list]': list, '[data-reminder-status]': status,
    '[data-reminder-heading]': heading, '[data-reminder-cancel]': cancel, '[data-reminder-preview]': preview, ...wrappers };
  const record = {
    id: 12, title: 'Rappel', message: 'Message', enabled: true, targetAll: false, targets: [7],
    next: '2030-01-08T09:00', status: null, cron: '0 9 * * 1',
    recurrence: { mode: 'guided', start: '2030-01-01T09:00', end: '', guided: { frequency: 'weekly', interval: 1, hour: 9, minute: 0, day: 1, month: 1, weekdays: [1] } },
  };
  const requests = [];
  const fetch = async (url, options) => {
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 'token' }) };
    if (options.method !== 'GET') requests.push({ url, method: options.method, body: JSON.parse(options.body) });
    const data = options.method === 'GET' ? { reminders: [record] } : { id: 12, next: '2030-01-08T09:00' };
    return { ok: true, json: async () => data };
  };
  vm.runInNewContext(fs.readFileSync('assets/reminders.js', 'utf8'), {
    document: { querySelector: () => ({ querySelector: (selector) => nodes[selector] }), createElement: node },
    fetch, Option: function (text, value) { this.text = text; this.value = value; }, window: {},
  });
  for (let i = 0; i < 20 && !list.children.length; i++) await new Promise((resolve) => setImmediate(resolve));
  assert.equal(list.children.length, 1);
  list.children[0].children[1].click();
  assert.equal(heading.textContent, 'Modifier le rappel');
  assert.equal(targets[0].checked, true);
  assert.equal(targets[1].checked, false);
  assert.equal(weekdays[0].checked, true);
  assert.equal(elements.frequency.value, 'weekly');
  elements.title.value = 'Modifié';
  await form.submit({ preventDefault() {} });
  assert.equal(requests[0].url, '/api/push/reminders/12');
  assert.equal(requests[0].method, 'PUT');
  assert.equal(requests[0].body.title, 'Modifié');
  assert.deepEqual(requests[0].body.targets, [7]);
  assert.deepEqual(requests[0].body.guided.weekdays, [1]);
  list.children[0].children[2].click();
  for (let i = 0; i < 20 && requests.length < 2; i++) await new Promise((resolve) => setImmediate(resolve));
  assert.equal(requests[1].url, '/api/push/reminders/12/enabled');
  assert.deepEqual(requests[1].body, { enabled: false });
});
