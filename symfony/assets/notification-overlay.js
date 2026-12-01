const page = document.querySelector('.tablet-page, .slideshow-page');

if (page && 'serviceWorker' in navigator) {
  const storageKey = 'dashboard-push-overlays';
  const container = document.createElement('div');
  container.className = 'notification-overlays';
  container.setAttribute('aria-live', 'polite');
  document.body.appendChild(container);

  let notifications = [];
  try {
    const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
    if (Array.isArray(stored)) {
      notifications = stored.filter((item) => item && typeof item.title === 'string'
        && typeof item.message === 'string' && (item.id === null || typeof item.id === 'string'));
    }
  } catch (error) {
    console.warn('Notification overlay storage read failed', error.name);
  }

  function save() {
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(notifications));
    } catch (error) {
      console.warn('Notification overlay storage write failed', error.name);
    }
  }

  function render() {
    container.replaceChildren();
    for (const notification of notifications) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'widget notification-overlay';
      button.dataset.state = 'notification';
      button.setAttribute('aria-label', `${notification.title} : ${notification.message} — Fermer`);
      const title = document.createElement('strong');
      title.textContent = notification.title;
      const message = document.createElement('span');
      message.textContent = notification.message;
      button.append(title, message);
      button.addEventListener('click', () => {
        notifications = notifications.filter((item) => item !== notification);
        save();
        render();
      });
      container.appendChild(button);
    }
  }

  render();
  navigator.serviceWorker.addEventListener('message', (event) => {
    if (event.source?.scriptURL !== new URL('/notification-worker.js', location.origin).href) return;
    const data = event.data;
    if (data?.type !== 'push-notification' || typeof data.title !== 'string'
      || typeof data.message !== 'string' || (data.id !== null && typeof data.id !== 'string')) return;
    if (data.id && notifications.some((item) => item.id === data.id)) return;
    notifications.push({ id: data.id, title: data.title, message: data.message });
    save();
    render();
  });
}
