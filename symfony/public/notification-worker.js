// Cache d'app-shell pour le fonctionnement hors-ligne / démarrage rapide.
// Les routes /api/ ne sont JAMAIS mises en cache (network-only).
const CACHE_NAME = 'dashboard-app-v1';
const PRECACHE_URLS = [
  '/manifest.json',
  '/app-icons/icon-192.png',
  '/app-icons/icon-512.png',
];

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const cache = await caches.open(CACHE_NAME);
    await cache.addAll(PRECACHE_URLS);
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key)));
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  // API et authentification : toujours réseau, jamais de cache.
  if (url.pathname.startsWith('/api/')) return;

  // Navigations : network-first, repli sur le cache puis sur /tablet (hors-ligne).
  if (request.mode === 'navigate') {
    event.respondWith((async () => {
      try {
        const response = await fetch(request);
        if (response.ok) {
          const cache = await caches.open(CACHE_NAME);
          cache.put(request, response.clone());
        }
        return response;
      } catch {
        const cached = await caches.match(request);
        if (cached) return cached;
        const fallback = await caches.match('/tablet');
        if (fallback) return fallback;
        return Response.error();
      }
    })());
    return;
  }

  // Assets statiques (assets compilés, icônes, manifest, worker) : cache-first
  // avec revalidation en arrière-plan (stale-while-revalidate).
  if (url.pathname.startsWith('/assets/') || url.pathname.startsWith('/app-icons/')
      || url.pathname === '/manifest.json' || url.pathname === '/manifest-camera-node.json'
      || url.pathname === '/notification-worker.js') {
    event.respondWith((async () => {
      const cached = await caches.match(request);
      const network = fetch(request).then((response) => {
        if (response.ok) {
          const cache = caches.open(CACHE_NAME);
          cache.then((c) => c.put(request, response.clone()));
        }
        return response;
      }).catch(() => cached);
      return cached || network;
    })());
  }
});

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
    icon: '/app-icons/icon-192.png',
    data: { url },
  };
  if (typeof payload.id === 'string' && payload.id.length <= 128) options.tag = payload.id;
  const title = typeof payload.title === 'string' && payload.title ? payload.title : 'Dashboard';
  event.waitUntil((async () => {
    await self.registration.showNotification(title, options);
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const window of windows) {
      const clientUrl = new URL(window.url);
      if (clientUrl.origin === self.location.origin && ['/tablet', '/slideshow'].includes(clientUrl.pathname)) {
        window.postMessage({ type: 'push-notification', title, message: options.body, id: options.tag || null });
      }
    }
  })());
});

self.addEventListener('notificationclick', (event) => {
  const notification = event.notification;
  let destination = '/tablet';
  try {
    const target = new URL(notification.data?.url || '/tablet', self.location.origin);
    if (target.origin === self.location.origin) destination = target.pathname + target.search + target.hash;
  } catch {
    // Keep the dashboard destination for malformed URLs.
  }
  const details = { title: notification.title || 'Dashboard', message: notification.body || '', url: destination };
  const url = new URL('/notification-detail#' + encodeURIComponent(JSON.stringify(details)), self.location.origin).href;
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const client = windows.find((window) => new URL(window.url).origin === self.location.origin);
    if (client) {
      const navigated = await client.navigate(url);
      if (navigated) await navigated.focus();
      else if (!await self.clients.openWindow(url)) throw new Error('Unable to open notification details');
    } else {
      if (!await self.clients.openWindow(url)) throw new Error('Unable to open notification details');
    }
    notification.close();
  })());
});

self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const window of windows) window.postMessage({ type: 'push-subscription-changed' });
  })());
});
