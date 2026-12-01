self.addEventListener('push', (event) => {
  let payload = {};
  try {
    payload = event.data ? event.data.json() : {};
  } catch {
    payload = {};
  }
  if (!payload || typeof payload !== 'object') payload = {};
  let url = '/tablet';
  if (typeof payload.url === 'string') {
    try {
      const candidate = new URL(payload.url, self.location.origin);
      if (candidate.origin === self.location.origin && payload.url.startsWith('/') && !payload.url.startsWith('//')) {
        url = candidate.pathname + candidate.search + candidate.hash;
      }
    } catch {
      // Keep the default dashboard URL.
    }
  }
  const options = {
    body: typeof payload.message === 'string' ? payload.message : '',
    icon: '/icons/icon-192.png',
    data: { url },
  };
  if (typeof payload.id === 'string' && payload.id.length <= 128) options.tag = payload.id;
  event.waitUntil(self.registration.showNotification(
    typeof payload.title === 'string' && payload.title ? payload.title : 'Dashboard',
    options,
  ));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = new URL(event.notification.data?.url || '/tablet', self.location.origin);
  const url = target.origin === self.location.origin ? target.href : new URL('/tablet', self.location.origin).href;
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const client = windows.find((window) => new URL(window.url).origin === self.location.origin);
    if (client) {
      await client.navigate(url);
      await client.focus();
    } else {
      await self.clients.openWindow(url);
    }
  })());
});

self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const window of windows) window.postMessage({ type: 'push-subscription-changed' });
  })());
});
