const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');

async function until(predicate) {
  for (let i = 0; i < 50; i++) {
    if (predicate()) return;
    await new Promise((resolve) => setImmediate(resolve));
  }
  throw new Error('Timed out waiting for UI state');
}

test('activation is explicit, sync respects revocation, and local removal unsubscribes', async () => {
  const callbacks = {};
  const status = { textContent: '' };
  const enable = { disabled: false, textContent: '' };
  const disable = { hidden: true, disabled: false, addEventListener: (event, fn) => { callbacks.disable = fn; } };
  const form = { elements: { name: { value: 'Tablette' } }, addEventListener: (event, fn) => { callbacks.submit = fn; } };
  const page = {
    dataset: { vapidPublicKey: Buffer.alloc(65, 1).toString('base64url') },
    querySelector: (selector) => ({
      '[data-push-status]': status, '[data-push-form]': form, '[data-push-enable]': enable, '[data-push-disable]': disable,
    })[selector] || null,
    querySelectorAll: () => [],
  };
  const store = new Map();
  let device = null;
  let subscription = null;
  let permissionRequests = 0;
  let registrations = 0;
  let posts = 0;
  const registration = { pushManager: {
    getSubscription: async () => subscription,
    subscribe: async ({ applicationServerKey }) => {
      subscription = {
        options: { applicationServerKey },
        toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/test', keys: { p256dh: 'public', auth: 'auth' } }),
        unsubscribe: async () => { subscription = null; return true; },
      };
      return subscription;
    },
  } };
  const navigator = { serviceWorker: {
    getRegistration: async () => registration,
    register: async () => { registrations++; return registration; },
    addEventListener: (event, fn) => { callbacks.message = fn; },
  } };
  const Notification = { permission: 'default', requestPermission: async () => { permissionRequests++; Notification.permission = 'granted'; return 'granted'; } };
  const fetch = async (url, options) => {
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 'csrf' }) };
    if (options.method === 'POST') {
      posts++;
      const body = JSON.parse(options.body);
      device = { id: 1, name: body.name, active: true };
    }
    if (options.method === 'DELETE') device.active = false;
    return { ok: true, json: async () => ({ device: device && { ...device } }) };
  };
  vm.runInNewContext(fs.readFileSync('assets/notifications.js', 'utf8'), {
    document: { querySelector: () => page }, window: { isSecureContext: true, PushManager: {}, Notification },
    navigator, Notification, fetch, crypto: webcrypto, Uint8Array, atob,
    localStorage: { getItem: (key) => store.get(key) || null, setItem: (key, value) => store.set(key, value) },
  });
  await until(() => status.textContent.includes('pas inscrit'));
  assert.equal(permissionRequests, 0);
  assert.equal(registrations, 0);
  await callbacks.submit({ preventDefault() {} });
  assert.equal(permissionRequests, 1);
  assert.equal(registrations, 1);
  assert.equal(posts, 1);
  assert.match(status.textContent, /actives/);
  device.active = false;
  callbacks.message({ data: { type: 'push-subscription-changed' } });
  await until(() => status.textContent.includes('désactivé'));
  assert.equal(posts, 1);
  assert.equal(disable.hidden, false);
  await callbacks.disable();
  assert.equal(subscription, null);
});

test('manual send uses the local identity, reports errors and only confirms queueing', async () => {
  const callbacks = {};
  const status = {};
  const sendStatus = {};
  const sendButton = {};
  const sendForm = {
    elements: { title: { value: ' Titre ' }, message: { value: ' Message ' } },
    querySelector: () => sendButton,
    addEventListener: (event, fn) => { callbacks.send = fn; },
    reset() { this.resetCalled = true; },
  };
  const form = { elements: { name: {} }, addEventListener() {} };
  const nodes = {
    '[data-push-status]': status, '[data-push-form]': form, '[data-push-enable]': {},
    '[data-push-disable]': { addEventListener() {} }, '[data-push-send]': sendForm, '[data-push-send-status]': sendStatus,
  };
  const page = { dataset: {}, querySelector: (selector) => nodes[selector], querySelectorAll: () => [] };
  const identity = { installation: 'a'.repeat(64), credential: 'b'.repeat(64) };
  const requests = [];
  let error = 'Aucun autre appareil actif.';
  const fetch = async (url, options) => {
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 'csrf' }) };
    requests.push({ url, options, body: JSON.parse(options.body) });
    return { ok: !error, json: async () => error ? { error } : { status: 'accepted' } };
  };
  vm.runInNewContext(fs.readFileSync('assets/notifications.js', 'utf8'), {
    document: { querySelector: () => page }, window: { isSecureContext: false }, navigator: {}, fetch,
    localStorage: { getItem: () => JSON.stringify(identity) },
  });
  await callbacks.send({ preventDefault() {} });
  assert.equal(sendStatus.textContent, error);
  assert.equal(sendForm.resetCalled, undefined);
  assert.equal(requests[0].url, '/api/push/send');
  assert.equal(requests[0].options.headers['X-Push-Installation'], identity.installation);
  assert.equal(requests[0].options.headers['X-Push-Credential'], identity.credential);
  assert.equal(requests[0].options.headers['X-CSRF-Token'], 'csrf');
  assert.deepEqual(requests[0].body, { title: 'Titre', message: 'Message' });
  error = null;
  await callbacks.send({ preventDefault() {} });
  assert.match(sendStatus.textContent, /mise en file.*réception n’est pas garantie/);
  assert.equal(sendForm.resetCalled, true);
  assert.equal(sendButton.disabled, false);
});
