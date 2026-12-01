const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function worker() {
  const handlers = {};
  const shown = [];
  const opened = [];
  const self = {
    location: { origin: 'https://dashboard.example' },
    registration: { showNotification: async (title, options) => shown.push({ title, options }) },
    clients: { matchAll: async () => [], openWindow: async (url) => opened.push(url) },
    addEventListener: (type, handler) => { handlers[type] = handler; },
  };
  vm.runInNewContext(fs.readFileSync('public/notification-worker.js', 'utf8'), { self, URL });
  return { handlers, shown, opened };
}

test('push displays payload and limits its destination to the same origin', async () => {
  const { handlers, shown } = worker();
  for (const [url, expected] of [['/heating?q=1', '/heating?q=1'], ['//evil.example/', '/tablet'], ['/\\evil.example/', '/tablet'], ['https://evil.example/', '/tablet']]) {
    let task;
    handlers.push({ data: { json: () => ({ title: 'Test', message: 'Message', id: 'one', url }) }, waitUntil: (promise) => { task = promise; } });
    await task;
    assert.equal(shown.at(-1).title, 'Test');
    assert.equal(shown.at(-1).options.body, 'Message');
    assert.equal(shown.at(-1).options.tag, 'one');
    assert.equal(shown.at(-1).options.data.url, expected);
  }
});

test('malformed push remains visible and clicks cannot open an external site', async () => {
  const { handlers, shown, opened } = worker();
  let task;
  handlers.push({ data: { json: () => { throw new Error('invalid'); } }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.equal(shown[0].title, 'Dashboard');
  let closed = false;
  handlers.notificationclick({ notification: { data: { url: 'https://evil.example/' }, close: () => { closed = true; } }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.ok(closed);
  assert.equal(opened[0], 'https://dashboard.example/tablet');
});
