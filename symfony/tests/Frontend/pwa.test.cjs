const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const logic = require(path.join(__dirname, '..', '..', 'assets', 'pwaLogic.cjs'));

test('isStandalone détecte les modes installés et navigator.standalone', () => {
  assert.equal(logic.isStandalone(true, 'browser'), true);
  assert.equal(logic.isStandalone(false, 'standalone'), true);
  assert.equal(logic.isStandalone(false, 'fullscreen'), true);
  assert.equal(logic.isStandalone(false, 'minimal-ui'), true);
  assert.equal(logic.isStandalone(false, 'browser'), false);
  assert.equal(logic.isStandalone(false, ''), false);
  assert.equal(logic.isStandalone(false, undefined), false);
});

test('isIosSafari ne cible que iOS non installé', () => {
  const iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';
  const android = 'Mozilla/5.0 (Linux; Android 14) Chrome/120.0 Mobile Safari/537.36';
  assert.equal(logic.isIosSafari(iphone, false), true);
  assert.equal(logic.isIosSafari(iphone, true), false, 'déjà installé = plus de hint');
  assert.equal(logic.isIosSafari(android, false), false);
  assert.equal(logic.isIosSafari('', false), false);
});

test('shouldShowInstallHint : priorité install > ios-hint > rien', () => {
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: false, promptAvailable: true }), 'install');
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: true, promptAvailable: false }), 'ios-hint');
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: true, promptAvailable: true }), 'install');
  assert.equal(logic.shouldShowInstallHint({ standalone: true, iosSafari: true, promptAvailable: true }), null);
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: true, promptAvailable: false, dismissed: true }), null);
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: true, promptAvailable: false, installed: true }), null);
  assert.equal(logic.shouldShowInstallHint({ standalone: false, iosSafari: false, promptAvailable: false }), null);
  assert.equal(logic.shouldShowInstallHint(null), null);
});

test('bannerTexts fournit des libellés français cohérents', () => {
  const install = logic.bannerTexts('install');
  assert.match(install.message, /Installer/);
  assert.equal(install.accept, 'Installer');
  assert.equal(install.dismiss, 'Plus tard');
  const ios = logic.bannerTexts('ios-hint');
  assert.match(ios.message, /écran d’accueil/);
  assert.equal(ios.accept, 'Compris');
  assert.deepEqual(logic.bannerTexts('inconnu'), { message: '', accept: '', dismiss: '' });
});
