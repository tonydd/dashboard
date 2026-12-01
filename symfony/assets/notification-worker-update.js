if ('serviceWorker' in navigator) {
  const interval = 5 * 60 * 1000;
  const storageKey = 'dashboard-push-worker-update';
  let lastCheck = 0;
  let checking = false;

  async function updateWorker() {
    if (checking) return;
    try {
      const stored = Number(sessionStorage.getItem(storageKey)) || 0;
      if (Date.now() - Math.max(lastCheck, stored) < interval) return;
    } catch (error) {
      console.warn('Notification worker update storage read failed', error.name);
      if (Date.now() - lastCheck < interval) return;
    }

    checking = true;
    try {
      const registration = await navigator.serviceWorker.getRegistration('/');
      const script = new URL('/notification-worker.js', location.origin).href;
      if (registration && [registration.active, registration.waiting, registration.installing]
        .some((worker) => worker?.scriptURL === script)) {
        await registration.update();
      }
      lastCheck = Date.now();
      try {
        sessionStorage.setItem(storageKey, String(lastCheck));
      } catch (error) {
        console.warn('Notification worker update storage write failed', error.name);
      }
    } catch (error) {
      console.warn('Notification worker update failed', error.name);
    } finally {
      checking = false;
    }
  }

  updateWorker();
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') updateWorker();
  });
}
