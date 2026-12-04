import './styles/pwa.css';
import './pwaLogic.cjs';

// Enregistrement du service worker racine (app-shell hors-ligne + push) sur
// toutes les pages ; l'enregistrement est idempotent.
if (window.isSecureContext && 'serviceWorker' in navigator) {
  navigator.serviceWorker.register('/notification-worker.js', { scope: '/' }).catch(() => {
    // Hors-ligne ou contexte non sécurisé : l'app continue de fonctionner en ligne.
  });
}

const logic = globalThis.PwaLogic;

function readFlag(key) {
  try {
    return window.localStorage.getItem(key) === '1';
  } catch {
    return false;
  }
}

function writeFlag(key) {
  try {
    window.localStorage.setItem(key, '1');
  } catch {
    // Stockage indisponible : la bannière réapparaîtra à la prochaine visite.
  }
}

function currentDisplayMode() {
  for (const mode of ['fullscreen', 'standalone', 'minimal-ui', 'browser']) {
    if (window.matchMedia && window.matchMedia(`(display-mode: ${mode})`).matches) return mode;
  }
  return 'browser';
}

function isStandaloneNow() {
  return logic.isStandalone(Boolean(navigator.standalone), currentDisplayMode());
}

function removeBanner(banner) {
  if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
}

function showBanner(kind) {
  if (!kind || isStandaloneNow()) return;
  const texts = logic.bannerTexts(kind);
  const banner = document.createElement('div');
  banner.className = `pwa-banner pwa-banner-${kind}`;
  banner.setAttribute('role', 'dialog');
  banner.setAttribute('aria-live', 'polite');
  const message = document.createElement('p');
  message.textContent = texts.message;
  banner.append(message);
  const actions = document.createElement('div');
  actions.className = 'pwa-banner-actions';
  const accept = document.createElement('button');
  accept.type = 'button';
  accept.className = 'pwa-banner-accept';
  accept.textContent = texts.accept;
  actions.append(accept);
  if (texts.dismiss) {
    const dismiss = document.createElement('button');
    dismiss.type = 'button';
    dismiss.className = 'pwa-banner-dismiss';
    dismiss.textContent = texts.dismiss;
    actions.append(dismiss);
    dismiss.addEventListener('click', () => {
      writeFlag(logic.DISMISS_KEY);
      removeBanner(banner);
    });
  }
  banner.append(actions);
  document.body.append(banner);
  return { banner, accept };
}

let deferredPrompt = null;
let installBanner = null;

window.addEventListener('beforeinstallprompt', (event) => {
  // On prend la main sur le prompt natif pour afficher notre bannière.
  event.preventDefault();
  deferredPrompt = event;
  if (readFlag(logic.DISMISS_KEY) || readFlag(logic.INSTALLED_KEY) || isStandaloneNow()) return;
  if (installBanner) removeBanner(installBanner.banner);
  installBanner = showBanner('install');
  if (installBanner) {
    installBanner.accept.addEventListener('click', async () => {
      deferredPrompt.prompt();
      const choice = await deferredPrompt.userChoice;
      if (choice && choice.outcome === 'accepted') writeFlag(logic.INSTALLED_KEY);
      deferredPrompt = null;
      removeBanner(installBanner.banner);
      installBanner = null;
    });
  }
});

window.addEventListener('appinstalled', () => {
  writeFlag(logic.INSTALLED_KEY);
  deferredPrompt = null;
  if (installBanner) {
    removeBanner(installBanner.banner);
    installBanner = null;
  }
});

// iOS Safari ne déclenche pas beforeinstallprompt : hint manuel discret.
const iosSafari = logic.isIosSafari(navigator.userAgent, isStandaloneNow());
const hint = logic.shouldShowInstallHint({
  standalone: isStandaloneNow(),
  iosSafari,
  promptAvailable: false,
  dismissed: readFlag(logic.DISMISS_KEY),
  installed: readFlag(logic.INSTALLED_KEY),
});
if (hint === 'ios-hint') {
  installBanner = showBanner('ios-hint');
  if (installBanner) {
    installBanner.accept.addEventListener('click', () => {
      writeFlag(logic.DISMISS_KEY);
      removeBanner(installBanner.banner);
      installBanner = null;
    });
  }
}
