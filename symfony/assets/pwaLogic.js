/**
 * Logique pure PWA (sans DOM) : testable en Node via require, utilisable
 * dans le navigateur via `globalThis.PwaLogic` (chargé comme module ES).
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  root.PwaLogic = api;
})(typeof self !== 'undefined' ? self : globalThis, function () {
  'use strict';

  const DISMISS_KEY = 'dashboard-pwa-install-dismissed';
  const INSTALLED_KEY = 'dashboard-pwa-installed';
  const DISPLAY_MODES_STANDALONE = ['standalone', 'fullscreen', 'minimal-ui'];

  /**
   * true si l'app tourne déjà en mode installé (standalone/fullscreen côté
   * Android, navigator.standalone côté iOS).
   */
  function isStandalone(iosStandalone, displayMode) {
    if (iosStandalone) return true;
    return DISPLAY_MODES_STANDALONE.includes(String(displayMode || ''));
  }

  /** true pour un navigateur iOS (iPhone/iPad/iPod) non encore installé. */
  function isIosSafari(userAgent, standalone) {
    if (standalone) return false;
    return /iPad|iPhone|iPod/.test(String(userAgent || ''));
  }

  /**
   * Quelle bannière afficher :
   *  - 'install'   : beforeinstallprompt disponible (Android/Chrome)
   *  - 'ios-hint'  : iOS Safari, installation manuelle via le menu Partager
   *  - null        : rien à proposer (déjà installé, refusé, ou non applicable)
   */
  function shouldShowInstallHint(state) {
    const s = state || {};
    if (s.standalone) return null;
    if (s.dismissed || s.installed) return null;
    if (s.promptAvailable) return 'install';
    if (s.iosSafari) return 'ios-hint';
    return null;
  }

  /** Textes français des bannières. */
  function bannerTexts(kind) {
    if (kind === 'install') {
      return {
        message: 'Installer Dashboard sur cet appareil pour un accès rapide, même hors-ligne.',
        accept: 'Installer',
        dismiss: 'Plus tard',
      };
    }
    if (kind === 'ios-hint') {
      return {
        message: 'Installez Dashboard : touchez Partager, puis « Sur l’écran d’accueil ».',
        accept: 'Compris',
        dismiss: '',
      };
    }
    return { message: '', accept: '', dismiss: '' };
  }

  return {
    DISMISS_KEY,
    INSTALLED_KEY,
    isStandalone,
    isIosSafari,
    shouldShowInstallHint,
    bannerTexts,
  };
});
