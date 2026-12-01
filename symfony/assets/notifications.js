const page = document.querySelector('[data-push-page]');

if (page) {
  const status = page.querySelector('[data-push-status]');
  const form = page.querySelector('[data-push-form]');
  const nameInput = form.elements.name;
  const enable = page.querySelector('[data-push-enable]');
  const disable = page.querySelector('[data-push-disable]');
  const vapidKey = page.dataset.vapidPublicKey;
  const storageKey = 'dashboard.push.identity';
  let identity;
  let currentDevice;

  const supported = window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const show = (message) => { status.textContent = message; };
  const decodeKey = (key) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
  const randomHex = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (n) => n.toString(16).padStart(2, '0')).join('');

  function getIdentity() {
    if (identity) return identity;
    const stored = localStorage.getItem(storageKey);
    if (stored) {
      const parsed = JSON.parse(stored);
      if (!/^[a-f0-9]{64}$/.test(parsed.installation) || !/^[a-f0-9]{64}$/.test(parsed.credential)) throw new Error('Identité locale invalide.');
      identity = parsed;
    } else {
      identity = { installation: randomHex(), credential: randomHex() };
      localStorage.setItem(storageKey, JSON.stringify(identity));
    }
    return identity;
  }

  async function api(url, method = 'GET', body = null, withIdentity = false) {
    const headers = {};
    if (withIdentity) {
      const local = getIdentity();
      headers['X-Push-Installation'] = local.installation;
      headers['X-Push-Credential'] = local.credential;
    }
    if (method !== 'GET') {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour gérer les notifications.');
      headers['X-CSRF-Token'] = session.csrfToken;
      if (body !== null) headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, { method, headers, credentials: 'same-origin', cache: 'no-store', body: body === null ? null : JSON.stringify(body) });
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Opération impossible.');
    return result;
  }

  function updateDevice(device) {
    currentDevice = device;
    disable.hidden = !device?.active;
    enable.textContent = device?.active ? 'Mettre à jour cet appareil' : 'Activer les notifications';
    if (device) nameInput.value = device.name;
  }

  async function refresh() {
    if (!supported) {
      enable.disabled = true;
      show('Notifications indisponibles : navigateur non compatible ou connexion non sécurisée.');
      return;
    }
    const result = await api('/api/push/device', 'GET', null, true);
    updateDevice(result.device);
    const registration = await navigator.serviceWorker.getRegistration('/');
    const subscription = registration && await registration.pushManager.getSubscription();
    disable.hidden = !currentDevice?.active && !subscription;
    if (!vapidKey) {
      enable.disabled = true;
      show('Notifications non configurées sur le serveur.');
      return;
    }
    if (Notification.permission === 'denied') {
      show('Notifications refusées : autorisez-les dans les réglages du navigateur.');
      return;
    }
    if (!currentDevice?.active) {
      show(currentDevice ? `Appareil « ${currentDevice.name} » désactivé ou abonnement expiré : réactivez-le si nécessaire.` : 'Cet appareil n’est pas inscrit.');
      return;
    }
    if (!subscription || Notification.permission !== 'granted') {
      show('Abonnement manquant : réactivez les notifications sur cet appareil.');
      return;
    }
    const key = subscription.options.applicationServerKey;
    const expected = decodeKey(vapidKey);
    if (!key || !new Uint8Array(key).every((byte, i) => byte === expected[i]) || key.byteLength !== expected.length) {
      show('La clé du serveur a changé : réactivez les notifications sur cet appareil.');
      return;
    }
    await api('/api/push/device', 'POST', { name: currentDevice.name, subscription: subscription.toJSON(), activate: false }, true);
    show(`Notifications actives sur « ${currentDevice.name} ».`);
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    enable.disabled = true;
    try {
      if (!supported || !vapidKey) throw new Error('Notifications indisponibles ou non configurées.');
      const permission = await Notification.requestPermission();
      if (permission !== 'granted') throw new Error('Permission refusée ou non accordée.');
      const registration = await navigator.serviceWorker.register('/notification-worker.js', { scope: '/' });
      let subscription = await registration.pushManager.getSubscription();
      const expected = decodeKey(vapidKey);
      const key = subscription?.options.applicationServerKey;
      if (subscription && (!key || key.byteLength !== expected.length || !new Uint8Array(key).every((byte, i) => byte === expected[i]))) {
        if (!await subscription.unsubscribe()) throw new Error('Impossible de remplacer l’ancien abonnement.');
        subscription = null;
      }
      if (!subscription) subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: expected });
      disable.hidden = false;
      const result = await api('/api/push/device', 'POST', { name: nameInput.value.trim(), subscription: subscription.toJSON(), activate: true }, true);
      updateDevice(result.device);
      show(`Notifications actives sur « ${result.device.name} ».`);
      if (page.querySelector('[data-push-device]')) window.location.reload();
    } catch (error) {
      show(error.message || 'Impossible d’activer les notifications.');
    } finally {
      enable.disabled = !supported || !vapidKey;
    }
  });

  disable.addEventListener('click', async () => {
    disable.disabled = true;
    try {
      if (currentDevice?.active) {
        const result = await api('/api/push/device', 'DELETE', null, true);
        updateDevice(result.device);
      }
      const registration = await navigator.serviceWorker.getRegistration('/');
      const subscription = registration && await registration.pushManager.getSubscription();
      if (subscription) disable.hidden = false;
      if (subscription && !await subscription.unsubscribe()) throw new Error('Appareil désactivé sur le serveur, mais désabonnement local impossible.');
      disable.hidden = true;
      show('Notifications désactivées sur cet appareil.');
      if (page.querySelector('[data-push-device]')) window.location.reload();
    } catch (error) {
      show(error.message || 'Impossible de désactiver les notifications.');
    } finally {
      disable.disabled = false;
    }
  });

  const sendForm = page.querySelector('[data-push-send]');
  if (sendForm) {
    const sendStatus = page.querySelector('[data-push-send-status]');
    const sendButton = sendForm.querySelector('button[type="submit"]');
    sendForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      sendButton.disabled = true;
      try {
        await api('/api/push/send', 'POST', {
          title: sendForm.elements.title.value.trim(),
          message: sendForm.elements.message.value.trim(),
        }, true);
        sendForm.reset();
        sendStatus.textContent = 'Notification mise en file pour les autres appareils actifs ; la réception n’est pas garantie.';
      } catch (error) {
        sendStatus.textContent = error.message || 'Impossible d’envoyer la notification.';
      } finally {
        sendButton.disabled = false;
      }
    });
  }

  for (const device of page.querySelectorAll('[data-push-device]')) {
    const id = device.dataset.pushDevice;
    device.querySelector('[data-push-rename]').addEventListener('submit', async (event) => {
      event.preventDefault();
      try {
        await api(`/api/push/devices/${id}`, 'PATCH', { name: event.currentTarget.elements.name.value.trim() });
        window.location.reload();
      } catch (error) { show(error.message); }
    });
    device.querySelector('[data-push-revoke]')?.addEventListener('click', async () => {
      try {
        await api(`/api/push/devices/${id}`, 'DELETE');
        window.location.reload();
      } catch (error) { show(error.message); }
    });
  }

  if (supported) navigator.serviceWorker.addEventListener('message', (event) => {
    if (event.data?.type === 'push-subscription-changed') refresh().catch((error) => show(error.message));
  });
  refresh().catch((error) => show(error.message || 'État des notifications indisponible.'));
}
