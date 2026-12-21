const { test, expect } = require('@playwright/test');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');

test('updates the notification worker while an existing page is controlled', async ({ page }) => {
  const worker = fs.readFileSync(path.join(__dirname, '../../symfony/public/notification-worker.js'), 'utf8');
  const updater = fs.readFileSync(path.join(__dirname, '../../symfony/assets/notification-worker-update.js'), 'utf8');
  let version = 'old';
  const server = http.createServer((request, response) => {
    response.setHeader('Cache-Control', 'no-store');
    if (request.url === '/notification-worker.js') {
      response.setHeader('Content-Type', 'text/javascript');
      response.end((version === 'old' ? '' : worker) + `
        self.addEventListener('message', (event) => event.ports[0].postMessage('${version}'));
      `);
    } else if (request.url === '/update.js') {
      response.setHeader('Content-Type', 'text/javascript');
      response.end(updater);
    } else {
      response.setHeader('Content-Type', 'text/html');
      response.end('<!doctype html><script type="module" src="/update.js"></script>');
    }
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  try {
    await page.goto(`http://127.0.0.1:${server.address().port}/`);
    await page.evaluate(async () => {
      await navigator.serviceWorker.register('/notification-worker.js', { scope: '/' });
      await navigator.serviceWorker.ready;
    });
    await page.reload();
    await expect.poll(() => page.evaluate(() => Boolean(navigator.serviceWorker.controller))).toBe(true);
    await page.evaluate(async () => {
      await (await navigator.serviceWorker.getRegistration('/')).update();
    });
    version = 'new';
    await page.evaluate(() => {
      sessionStorage.removeItem('dashboard-push-worker-update');
      document.dispatchEvent(new Event('visibilitychange'));
    });
    await expect.poll(() => page.evaluate(async () => {
      if (!navigator.serviceWorker.controller) return null;
      return await new Promise((resolve) => {
        const channel = new MessageChannel();
        channel.port1.onmessage = (event) => resolve(event.data);
        navigator.serviceWorker.controller.postMessage('version', [channel.port2]);
      });
    })).toBe('new');
  } finally {
    await page.goto('about:blank');
    await new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
  }
});

test('notification detail displays the full message and keeps it on reload', async ({ page }) => {
  const details = { title: 'Rappel <important>', message: 'Première ligne\n<b>Message complet</b>', url: '/tablet' };
  const fragment = encodeURIComponent(JSON.stringify(details));
  const response = await page.goto(`/notification-detail#${fragment}`);
  expect(response.status()).toBe(200);
  await expect(page.locator('[data-notification-title]')).toHaveText(details.title);
  await expect(page.locator('[data-notification-message]')).toHaveText(details.message);
  await expect(page.locator('[data-notification-message] b')).toHaveCount(0);
  await expect(page).toHaveURL(/\/notification-detail$/);
  await page.reload();
  await expect(page.locator('[data-notification-message]')).toHaveText(details.message);
  await expect(page.locator('[data-notification-link]')).toHaveAttribute('href', 'http://127.0.0.1:8001/tablet');

  const invalid = encodeURIComponent(JSON.stringify({ title: 'Test', message: 'Texte', url: '//evil.example/' }));
  await page.goto(`/notification-detail#${invalid}`);
  await expect(page.locator('[data-notification-title]')).toHaveText('Test');
  await expect(page.locator('[data-notification-message]')).toHaveText('Texte');
  await expect(page.locator('[data-notification-link]')).toHaveAttribute('href', '/tablet');
  await page.goto('/notification-detail#not-json');
  await expect(page.locator('[data-notification-title]')).toHaveText('Notification indisponible');
  await page.reload();
  await expect(page.locator('[data-notification-title]')).toHaveText('Notification indisponible');
});

test('tablet and slideshow keep push overlays until individually dismissed', async ({ page }) => {
  await page.route('**/api/slideshow/image**', (route) => route.fulfill({
    status: 200,
    contentType: 'image/svg+xml',
    body: '<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="800"></svg>',
  }));
  expect((await page.goto('/tablet')).status()).toBe(200);
  await expect(page.locator('.notification-overlays')).toHaveCount(1);
  await page.evaluate(async () => {
    const registration = await navigator.serviceWorker.register('/notification-worker.js', { scope: '/' });
    await navigator.serviceWorker.ready;
    const send = (id, title, message) => navigator.serviceWorker.dispatchEvent(new MessageEvent('message', {
      source: registration.active,
      data: { type: 'push-notification', id, title, message },
    }));
    send('one', 'Premier', '<b>Texte</b>');
    send('one', 'Premier', '<b>Texte</b>');
    send('two', 'Second', 'Autre message');
  });
  const overlays = page.locator('.notification-overlay');
  await expect(overlays).toHaveCount(2);
  await expect(overlays.first()).toContainText('<b>Texte</b>');
  await expect(overlays.first().locator('b')).toHaveCount(0);
  const overlayStyle = await overlays.first().evaluate((element) => ({
    color: getComputedStyle(element).color,
    backgroundColor: getComputedStyle(element).backgroundColor,
    animationName: getComputedStyle(element).animationName,
    ringContent: getComputedStyle(element, '::after').content,
  }));
  expect(overlayStyle.color).toBe('rgb(248, 250, 252)');
  expect(overlayStyle.backgroundColor).toContain('13, 20, 36');
  expect(overlayStyle.animationName).toBe('notification-pulse');
  expect(overlayStyle.ringContent).toBe('none');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await expect(overlays.first()).toHaveCSS('animation-name', 'none');
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await expect(overlays.first()).toHaveCSS('animation-name', 'notification-pulse');

  await page.evaluate(() => { window.__notificationDocumentMarker = 'same-document'; });
  await page.locator('.stage-header [data-stage-toggle]').click();
  await expect(page.locator('.dashboard-stage')).toHaveAttribute('data-view', 'slideshow');
  await expect(page).toHaveURL(/\/slideshow$/);
  expect(await page.evaluate(() => window.__notificationDocumentMarker)).toBe('same-document');
  await expect(overlays).toHaveCount(2);
  await overlays.first().click();
  await expect(overlays).toHaveCount(1);
  await expect(overlays.first()).toContainText('Second');
  await page.goto('/tablet');
  await expect(overlays).toHaveCount(1);
  await overlays.first().click();
  await page.reload();
  await expect(overlays).toHaveCount(0);
});

test('registers and removes a simulated push subscription', async ({ page }) => {
  let device = null;
  let permissionRequests = 0;
  let sendAttempts = 0;
  await page.route('**/notifications', async (route) => {
    const response = await route.fetch();
    const body = (await response.text()).replace(/data-vapid-public-key="[^"]*"/, 'data-vapid-public-key="AQID"');
    await route.fulfill({ response, body });
  });
  await page.route('**/api/push/device', async (route) => {
    const request = route.request();
    if (request.method() === 'POST') {
      expect(request.headers()['x-csrf-token']).toBeTruthy();
      expect(request.headers()['x-push-installation']).toMatch(/^[a-f0-9]{64}$/);
      expect(request.headers()['x-push-credential']).toMatch(/^[a-f0-9]{64}$/);
      device = { id: 1, name: request.postDataJSON().name, active: true };
    } else if (request.method() === 'DELETE') {
      device.active = false;
    }
    await route.fulfill({ json: { device } });
  });
  await page.route('**/api/push/send', async (route) => {
    const request = route.request();
    expect(request.headers()['x-csrf-token']).toBeTruthy();
    expect(request.headers()['x-push-installation']).toMatch(/^[a-f0-9]{64}$/);
    expect(request.headers()['x-push-credential']).toMatch(/^[a-f0-9]{64}$/);
    expect(request.postDataJSON()).toEqual({ title: 'Test', message: 'Message' });
    sendAttempts++;
    await route.fulfill(sendAttempts === 1
      ? { status: 409, json: { error: 'Aucun autre appareil actif.' } }
      : { status: 202, json: { accepted: true } });
  });
  await page.exposeFunction('recordPermissionRequest', () => { permissionRequests++; });
  await page.addInitScript(() => {
    let subscription = null;
    Object.defineProperty(window, 'Notification', { value: {
      permission: 'granted',
      requestPermission: async () => { await window.recordPermissionRequest(); return 'granted'; },
    } });
    Object.defineProperty(ServiceWorkerRegistration.prototype, 'pushManager', { get: () => ({
      getSubscription: async () => subscription,
      subscribe: async ({ applicationServerKey }) => {
        subscription = {
          options: { applicationServerKey },
          toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/simulated', keys: { p256dh: 'simulated', auth: 'simulated' } }),
          unsubscribe: async () => { subscription = null; return true; },
        };
        return subscription;
      },
    }) });
  });

  expect((await page.goto('/notifications')).status()).toBe(200);
  await expect(page.locator('[data-push-status]')).toContainText('pas inscrit');
  expect(permissionRequests).toBe(0);
  await page.getByLabel('Nom de l’appareil').fill('Tablette E2E');
  await page.getByRole('button', { name: 'Activer les notifications' }).click();
  await expect(page.locator('[data-push-status]')).toContainText('Notifications actives sur « Tablette E2E »');
  expect(permissionRequests).toBe(1);
  expect(await page.evaluate(async () => (await navigator.serviceWorker.ready).active.scriptURL)).toContain('/notification-worker.js');
  const send = page.locator('[data-push-send]');
  await send.locator('[name=title]').fill('Test');
  await send.locator('[name=message]').fill('Message');
  await send.getByRole('button', { name: 'Envoyer' }).click();
  await expect(page.locator('[data-push-send-status]')).toContainText('Aucun autre appareil actif.');
  await send.getByRole('button', { name: 'Envoyer' }).click();
  await expect(page.locator('[data-push-send-status]')).toContainText('mise en file');
  await expect(page.locator('[data-push-send-status]')).toContainText('réception n’est pas garantie');
  await page.getByRole('button', { name: 'Désactiver sur cet appareil' }).click();
  await expect(page.locator('[data-push-status]')).toContainText('Notifications désactivées');
  expect(device.active).toBe(false);
});

test('creates and deletes a reminder and a conditional rule', async ({ page }) => {
  const created = [];
  const session = await (await page.request.get('/api/session')).json();
  try {
    expect((await page.goto('/notifications')).status()).toBe(200);
    const reminder = page.locator('[data-reminder-form]');
    await reminder.locator('[name=title]').fill('Rappel E2E');
    await reminder.locator('[name=message]').fill('Message E2E');
    await reminder.locator('[name=start]').fill('2099-01-15T12:00');
    await reminder.locator('[name=enabled]').uncheck();
    await page.locator('[data-reminder-preview]').click();
    await expect(page.locator('[data-reminder-status]')).toContainText('2099-01-15 12:00');
    const reminderResponse = page.waitForResponse((response) =>
      response.url().endsWith('/api/push/reminders') && response.request().method() === 'POST');
    await reminder.getByRole('button', { name: 'Enregistrer' }).click();
    const savedReminder = await reminderResponse;
    expect(savedReminder.status()).toBe(201);
    created.push(`/api/push/reminders/${(await savedReminder.json()).id}`);
    await expect(page.locator('[data-reminder-list]')).toContainText('Rappel E2E');

    const rule = page.locator('[data-rule-form]');
    await expect(page.locator('[data-rule-save]')).toBeEnabled();
    await rule.locator('[name=name]').fill('Gel E2E');
    await rule.locator('[name=title]').fill('Gel');
    await rule.locator('[name=message]').fill('Température négative');
    await rule.locator('[name=source]').selectOption('outdoor');
    await rule.locator('[name=operator]').selectOption('lt');
    await rule.locator('[name=threshold]').fill('0');
    await rule.locator('[name=enabled]').uncheck();
    const ruleResponse = page.waitForResponse((response) =>
      response.url().endsWith('/api/push/rules') && response.request().method() === 'POST');
    await rule.getByRole('button', { name: 'Enregistrer' }).click();
    const savedRule = await ruleResponse;
    expect(savedRule.status()).toBe(201);
    created.push(`/api/push/rules/${(await savedRule.json()).id}`);
    await expect(page.locator('[data-rule-list]')).toContainText('Gel E2E');

    page.on('dialog', (dialog) => dialog.accept());
    await page.locator('[data-rule-list] li').filter({ hasText: 'Gel E2E' }).getByRole('button', { name: 'Supprimer' }).click();
    await expect(page.locator('[data-rule-list]')).not.toContainText('Gel E2E');
    await page.locator('[data-reminder-list] li').filter({ hasText: 'Rappel E2E' }).getByRole('button', { name: 'Supprimer' }).click();
    await expect(page.locator('[data-reminder-list]')).not.toContainText('Rappel E2E');
  } finally {
    for (const url of created) {
      const response = await page.request.delete(url, { headers: { 'X-CSRF-Token': session.csrfToken } });
      expect([200, 404]).toContain(response.status());
    }
  }
});
