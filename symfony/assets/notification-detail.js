const detail = document.querySelector('[data-notification-detail]');

if (detail) {
  const storageKey = 'dashboard-push-detail';
  const title = detail.querySelector('[data-notification-title]');
  const message = detail.querySelector('[data-notification-message]');
  const link = detail.querySelector('[data-notification-link]');

  function render() {
    let data = null;
    if (location.hash) {
      try {
        data = JSON.parse(decodeURIComponent(location.hash.slice(1)));
      } catch (error) {
        console.warn('Notification detail could not be decoded', error.name);
      }
      history.replaceState(null, '', location.pathname + location.search);
      try {
        if (data) sessionStorage.setItem(storageKey, JSON.stringify(data));
        else sessionStorage.removeItem(storageKey);
      } catch (error) {
        console.warn('Notification detail storage write failed', error.name);
      }
    } else {
      try {
        data = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
      } catch (error) {
        console.warn('Notification detail storage read failed', error.name);
      }
    }

    title.textContent = 'Notification indisponible';
    message.textContent = 'Ouvrez une notification pour afficher son contenu.';
    link.setAttribute('href', '/tablet');
    if (data && typeof data.title === 'string' && typeof data.message === 'string') {
      title.textContent = data.title;
      message.textContent = data.message;
      if (typeof data.url === 'string' && data.url.startsWith('/') && !data.url.startsWith('//')) {
        try {
          const target = new URL(data.url, location.origin);
          if (target.origin === location.origin) link.href = target.href;
        } catch (error) {
          console.warn('Notification destination is invalid', error.name);
        }
      }
    }
  }
  window.addEventListener('hashchange', render);
  render();
}
