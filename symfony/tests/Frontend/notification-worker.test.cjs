const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// L'app-shell du worker utilise l'API Cache des service workers, absente du
// contexte vm sous `node --test` : on la simule en mémoire.
function cachesStub() {
  const stores = new Map();
  const store = (name) => {
    if (!stores.has(name)) stores.set(name, new Map());
    return stores.get(name);
  };
  return {
    open: async (name) => {
      const entries = store(name);
      return {
        addAll: async (urls) => urls.forEach((url) => entries.set(url, url)),
        put: async (request, response) => entries.set(request.url, response),
      };
    },
    keys: async () => [...stores.keys()],
    delete: async (name) => stores.delete(name),
    match: async (request) => {
      for (const entries of stores.values()) {
        if (entries.has(request.url)) return entries.get(request.url);
      }
      return undefined;
    },
  };
}

function worker(windows = []) {
  const handlers = {};
  const shown = [];
  const opened = [];
  const self = {
    location: { origin: 'https://dashboard.example' },
    registration: { showNotification: async (title, options) => shown.push({ title, options }) },
    clients: { matchAll: async () => windows, openWindow: async (url) => { opened.push(url); return {}; } },
    addEventListener: (type, handler) => { handlers[type] = handler; },
  };
  vm.runInNewContext(fs.readFileSync('public/notification-worker.js', 'utf8'), { self, URL, caches: cachesStub() });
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

test('new worker activates immediately and takes control of existing windows', async () => {
  const { handlers } = worker();
  let skipped = false;
  let claimed = false;
  const self = {
    skipWaiting: async () => { skipped = true; },
    clients: { claim: async () => { claimed = true; } },
    addEventListener: (type, handler) => { handlers[type] = handler; },
  };
  vm.runInNewContext(fs.readFileSync('public/notification-worker.js', 'utf8'), { self, URL, caches: cachesStub() });
  let task;
  handlers.install({ waitUntil: (promise) => { task = promise; } });
  await task;
  handlers.activate({ waitUntil: (promise) => { task = promise; } });
  await task;
  assert.ok(skipped);
  assert.ok(claimed);
});

test('push also sends its contents to tablet and slideshow windows only', async () => {
  const messages = [];
  const windows = ['/tablet', '/slideshow?test=1', '/notifications', 'https://other.example/tablet']
    .map((path) => ({
      url: new URL(path, 'https://dashboard.example').href,
      postMessage: (message) => messages.push({ path, message }),
    }));
  const { handlers, shown } = worker(windows);
  let task;
  handlers.push({ data: { json: () => ({ title: 'Rappel', message: 'Bonjour', id: 'one' }) }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.equal(shown.length, 1);
  assert.deepEqual(messages.map(({ path }) => path), ['/tablet', '/slideshow?test=1']);
  for (const { message } of messages) {
    assert.equal(message.type, 'push-notification');
    assert.equal(message.title, 'Rappel');
    assert.equal(message.message, 'Bonjour');
    assert.equal(message.id, 'one');
  }
});

test('a click opens the full notification and rejects an external destination', async () => {
  const { handlers, shown, opened } = worker();
  let task;
  handlers.push({ data: { json: () => { throw new Error('invalid'); } }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.equal(shown[0].title, 'Dashboard');
  let closed = false;
  handlers.notificationclick({ notification: {
    title: 'Rappel', body: 'Message complet', data: { url: 'https://evil.example/' }, close: () => { closed = true; },
  }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.ok(closed);
  const url = new URL(opened[0]);
  assert.equal(url.origin + url.pathname, 'https://dashboard.example/notification-detail');
  assert.deepEqual(JSON.parse(decodeURIComponent(url.hash.slice(1))), {
    title: 'Rappel', message: 'Message complet', url: '/tablet',
  });
});

test('click navigates an existing window and preserves an internal destination', async () => {
  let destination;
  let focused = false;
  let closed = false;
  const window = {
    url: 'https://dashboard.example/notifications',
    navigate: async (url) => { destination = url; return { focus: async () => { focused = true; } }; },
  };
  const { handlers, opened } = worker([window]);
  let task;
  handlers.notificationclick({ notification: {
    title: 'Test', body: 'Contenu', data: { url: '/heating?q=1' }, close: () => { closed = true; },
  }, waitUntil: (promise) => { task = promise; } });
  await task;
  assert.equal(JSON.parse(decodeURIComponent(new URL(destination).hash.slice(1))).url, '/heating?q=1');
  assert.ok(focused);
  assert.ok(closed);
  assert.equal(opened.length, 0);
});

test('does not close a notification when its details cannot be opened', async () => {
  let closed = false;
  const window = {
    url: 'https://dashboard.example/tablet',
    navigate: async () => { throw new Error('navigation failed'); },
  };
  const { handlers } = worker([window]);
  let task;
  handlers.notificationclick({ notification: {
    title: 'Test', body: 'Message', close: () => { closed = true; },
  }, waitUntil: (promise) => { task = promise; } });
  await assert.rejects(task, /navigation failed/);
  assert.equal(closed, false);
});
