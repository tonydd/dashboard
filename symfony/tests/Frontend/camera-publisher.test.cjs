const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

// Le module utilise des minuteurs réels (battement de cœur 15 s, expiration
// 10 s, reprise 5 s, reconnexion 3 s) : on les enregistre au lieu de les
// exécuter, et chaque test déclenche le délai qu'il veut, sans attente réelle.
function makeTimers() {
  const timers = [];
  return {
    timers,
    setTimeout(fn, delay) {
      const timer = { delay, fn, cleared: false };
      timers.push(timer);

      return timer;
    },
    clearTimeout(timer) {
      if (timer) timer.cleared = true;
    },
    setInterval(fn, delay) {
      const timer = { delay, fn, cleared: false, interval: true };
      timers.push(timer);

      return timer;
    },
    clearInterval(timer) {
      if (timer) timer.cleared = true;
    },
    fireTimers(delay) {
      for (let pass = 0; pass < 50; pass++) {
        const pending = timers.filter((timer) => !timer.cleared && timer.delay === delay);
        if (pending.length === 0) return;
        pending.forEach((timer) => {
          timer.cleared = true;
          timer.fn();
        });
      }
    },
    fireAllTimers() {
      for (let pass = 0; pass < 50; pass++) {
        const pending = timers.filter((timer) => !timer.cleared);
        if (pending.length === 0) return;
        pending.forEach((timer) => {
          timer.cleared = true;
          timer.fn();
        });
      }
    },
  };
}

// Recréé pour le contexte vm (les globales Node n'y entrent pas) : le module
// ne s'en sert que pour construire la chaîne de requête du WebSocket, que le
// test vérifie par préfixe — pas besoin du vrai décodage des paramètres.
class URLSearchParams {
  constructor(init) { this.params = init; }

  get(key) { return this.params ? this.params.get(key) : null; }
}

async function until(predicate) {
  for (let i = 0; i < 50; i++) {
    if (predicate()) return;
    await new Promise((resolve) => setImmediate(resolve));
  }
  throw new Error('Timed out waiting for UI state');
}

function element(extra = {}) {
  return {
    textContent: '',
    dataset: {},
    children: [],
    addEventListener(event, callback) { this[event] = callback; },
    ...extra,
  };
}

// Bac à sable déterministe : DOM minimal, fetch, WebSocket, getUserMedia et
// localStorage sur Map ; chaque test repart d'un setup() neuf.
function setup({ stored = null, kind = 'toggle', view = null } = {}) {
  const timers = makeTimers();
  const gumCalls = [];
  const frames = [];
  const sockets = [];
  const fetchCalls = [];
  const warnings = [];
  const storage = new Map();

  const label = element();
  const toggle = element({
    querySelector: (selector) => (selector === '[data-camera-label]' ? label : null),
  });
  const nameEl = element();
  const nodes = kind === 'node'
    ? {
        '[data-camera-publish]': null,
        '[data-camera-node]': element(),
        '[data-camera-toggle]': null,
        '[data-camera-label]': label,
        '[data-camera-node-name]': nameEl,
        '[data-ws-state]': null,
        'meta[name="camera-ws-url"]': null,
      }
    : {
        '[data-camera-publish]': null,
        '[data-camera-node]': null,
        '[data-camera-toggle]': toggle,
        '[data-camera-label]': label,
        '[data-camera-node-name]': nameEl,
        '[data-ws-state]': null,
        'meta[name="camera-ws-url"]': null,
      };
  const stage = view
    ? element({
        dataset: { view },
        addEventListener(event, callback) { this[event] = callback; },
      })
    : null;
  if (stage) nodes['.dashboard-stage'] = stage;
  if (stored !== null) storage.set('camera-sharing-enabled', stored);

  // Un flux stable par appel getUserMedia : getTracks/getVideoTracks rendent
  // toujours les MÊMES instances de pistes, et le test peut marquer une piste
  // morte (track.readyState = 'ended') comme le ferait le navigateur.
  const streams = [];
  const makeTrack = () => ({
    stop() { this.stopped = true; },
    readyState: 'live',
    toJSON() { return {}; },
  });

  class WebSocket {
    constructor() {
      this.readyState = 0;
      this.closed = false;
      sockets.push(this);
    }

    send(data) { frames.push(JSON.parse(data)); }

    close() {
      this.closed = true;
      this.readyState = 3;
    }

    onmessage(event) { this._onmessage && this._onmessage(event); }
  }

  const fetch = async (url, options) => {
    fetchCalls.push(url);
    if (url === '/api/session') return { ok: true, json: async () => ({ authenticated: true, csrfToken: 't' }) };
    if (url === '/api/camera/token') return { ok: true, json: async () => ({ token: 'j', iceServers: [] }) };

    return { ok: false, status: 404, json: async () => ({}) };
  };

  const sandbox = {
    document: { querySelector: (selector) => nodes[selector] ?? null },
    window: { location: { protocol: 'https:', host: 'test', hostname: 'test', search: '' } },
    localStorage: {
      getItem: (key) => (storage.has(key) ? storage.get(key) : null),
      setItem: (key, value) => storage.set(key, String(value)),
    },
    navigator: {
      mediaDevices: {
        getUserMedia: async () => {
          gumCalls.push(1);
          const trackList = [makeTrack()];
          streams.push({ tracks: trackList, getTracks: () => trackList, getVideoTracks: () => trackList });

          return streams[streams.length - 1];
        },
      },
    },
    fetch,
    WebSocket,
    setTimeout: timers.setTimeout,
    clearTimeout: timers.clearTimeout,
    setInterval: timers.setInterval,
    clearInterval: timers.clearInterval,
    console: { warn: (message) => warnings.push(String(message)) },
    URLSearchParams,
  };

  vm.runInNewContext(fs.readFileSync('assets/camera.js', 'utf8'), sandbox);

  const socket = sockets[0] ?? null;

  return {
    timers, frames, storage, label, toggle, sockets, warnings, fetchCalls, streams,
    get gumCalls() { return gumCalls.length; },
    get socket() { return sockets[0] ?? null; },
    get clicks() { return toggle.click ?? null; },
    send(message) { sockets[0].onmessage({ data: JSON.stringify(message) }); },
    emitView(nextView) { stage?.['dashboard:viewwillchange']?.({ detail: { view: nextView } }); },
    fireTimers: timers.fireTimers,
    fireAllTimers: timers.fireAllTimers,
  };
}

// Ouvre le socket de signalisation et le passe en état « open » (l'appel du
// module connecte dès le chargement) : /api/session puis /api/camera/token.
async function openSocket(ui) {
  await until(() => ui.socket);
  ui.socket.onopen();
}

function fireClick(ui) { ui.clicks(); }

test('tablette sans choix mémorisé : la caméra reste éteinte au chargement', async () => {
  const ui = setup({ stored: null });
  await openSocket(ui);

  assert.equal(ui.gumCalls, 0);
  assert.equal(ui.label.textContent, 'OFF');
});

test('clic sur le bouton : partage démarré, choix mémorisé et status envoyé', async () => {
  const ui = setup({ stored: null });
  await openSocket(ui);

  fireClick(ui);
  // dataset 'on' est posé après l'affectation de mediaStream : garantit que
  // le partage est réellement actif avant les assertions qui suivent.
  await until(() => ui.gumCalls === 1 && ui.toggle.dataset.cameraState === 'on');
  assert.equal(ui.gumCalls, 1);
  assert.equal(ui.storage.get('camera-sharing-enabled'), '1');
  assert.equal(ui.label.textContent, 'ON');
  assert.equal(ui.toggle.dataset.cameraState, 'on');
  await until(() => ui.frames.some((frame) => frame.type === 'status'));
  assert.deepEqual(
    ui.frames.find((frame) => frame.type === 'status'),
    { type: 'status', cameraOn: true },
  );
});

test('rechargement avec choix mémorisé : getUserMedia appelé sans clic', async () => {
  const ui = setup({ stored: '1' });
  await openSocket(ui);

  await until(() => ui.gumCalls === 1);
  assert.equal(ui.gumCalls, 1);
  assert.equal(ui.label.textContent, 'ON');
});

test('second clic : pistes stoppées et relance de la caméra impossible', async () => {
  const ui = setup({ stored: null });
  await openSocket(ui);

  fireClick(ui);
  await until(() => ui.gumCalls === 1 && ui.toggle.dataset.cameraState === 'on');
  fireClick(ui);
  await until(() => ui.frames.some((frame) => frame.type === 'status' && frame.cameraOn === false));

  assert.equal(ui.frames.filter((frame) => frame.type === 'status').at(-1).cameraOn, false);
  assert.equal(ui.label.textContent, 'OFF');
  assert.equal(ui.storage.get('camera-sharing-enabled'), '0');
  // Une caméra arrêtée par l'utilisateur ne doit jamais se rallumer seule,
  // même si le minuteur de reprise (5000 ms) ou la reconnexion (3000 ms) tiraient.
  ui.fireAllTimers();
  await until(() => !ui.timers.timers.some((timer) => !timer.cleared));
  assert.equal(ui.gumCalls, 1);
});

test('battement de cœur : ping toutes les 15 s, fermeture après 10 s sans pong, survit avec pong', async () => {
  const ui = setup({ stored: null });
  await openSocket(ui);

  fireClick(ui);
  await until(() => ui.gumCalls === 1);

  // Battement : après 15 s un ping part, et sans pong les 10 s suivantes
  // ferment le socket, déclenchant le chemin de reconnexion.
  ui.fireTimers(15000);
  await until(() => ui.frames.some((frame) => frame.type === 'ping'));
  assert.equal(ui.frames.filter((frame) => frame.type === 'ping').length, 1);
  ui.fireTimers(10000);
  await until(() => ui.socket.closed);
  assert.equal(ui.socket.closed, true);
  ui.socket.onclose();
  await until(() => ui.timers.timers.some((timer) => !timer.cleared && timer.delay === 3000));

  // Un pong reçu avant les 10 s ré-arme le battement et garde le socket ouvert.
  const other = setup({ stored: null });
  await openSocket(other);
  fireClick(other);
  await until(() => other.gumCalls === 1);
  other.fireTimers(15000);
  await until(() => other.frames.some((frame) => frame.type === 'ping'));
  other.send({ type: 'pong' });
  other.fireTimers(10000);
  assert.equal(other.socket.closed, false);
  // Le pong ré-arme le battement : un second ping part au battement suivant.
  other.fireTimers(15000);
  await until(() => other.frames.filter((frame) => frame.type === 'ping').length === 2);
});

test('reconnexion après coupure : les pistes mortes sont libérées et la caméra ré-acquise', async () => {
  const ui = setup({ stored: '1' });
  await openSocket(ui);

  // Partage relancé automatiquement au chargement (choix mémorisé).
  await until(() => ui.gumCalls === 1 && ui.label.textContent === 'ON');

  // Coupure sale : le socket meurt sans que le serveur le sache. Le partage
  // restant voulu, la tablette garde son flux local (sinon elle redemanderait
  // la permission à l'utilisateur) et le label retombe à OFF.
  ui.socket.onclose();
  assert.equal(ui.streams[0].tracks.some((track) => track.stopped), false);
  assert.equal(ui.label.textContent, 'OFF');

  // Pendant la coupure, les pistes meurent (veille du téléphone, caméra
  // reprise par le système).
  ui.streams[0].tracks.forEach((track) => { track.readyState = 'ended'; });

  // Reconnexion : la messagerie 'registered' doit libérer le flux mort puis
  // ré-acquérir la caméra, sans jamais émettre d'offre sur une piste morte.
  ui.fireTimers(3000);
  await until(() => ui.sockets.length === 2);
  ui.sockets[1].onopen();
  ui.send({ type: 'registered', id: 'camera-1', viewers: [] });
  await until(() => ui.gumCalls === 2 && ui.label.textContent === 'ON');

  assert.equal(ui.gumCalls, 2);
  assert.equal(ui.streams[0].tracks.every((track) => track.stopped), true);
  assert.equal(ui.label.textContent, 'ON');
  assert.equal(ui.frames.some((frame) => frame.type === 'offer'), false);
});

test('non-régression /camera-node : partage automatique sans bouton', async () => {
  const ui = setup({ kind: 'node' });
  await openSocket(ui);

  await until(() => ui.gumCalls === 1);
  assert.equal(ui.gumCalls, 1);
  assert.equal(ui.label.textContent, 'ON');
  assert.equal(ui.label.dataset.cameraState, 'on');
});

test('diaporama direct : partage headless sans écrire la préférence manuelle', async () => {
  const ui = setup({ view: 'slideshow', stored: null });
  await openSocket(ui);

  await until(() => ui.gumCalls === 1 && ui.label.textContent === 'ON');
  assert.equal(ui.storage.has('camera-sharing-enabled'), false);
});

test('retour tablette avec préférence OFF : le flux headless s’arrête sans persister OFF', async () => {
  const ui = setup({ view: 'tablet', stored: null });
  await openSocket(ui);
  assert.equal(ui.gumCalls, 0);

  ui.emitView('slideshow');
  await until(() => ui.gumCalls === 1 && ui.label.textContent === 'ON');
  assert.equal(ui.storage.has('camera-sharing-enabled'), false);

  ui.emitView('tablet');
  await until(() => ui.frames.some((frame) => frame.type === 'status' && frame.cameraOn === false));
  assert.equal(ui.streams[0].tracks.every((track) => track.stopped), true);
  assert.equal(ui.storage.has('camera-sharing-enabled'), false);
  assert.equal(ui.label.textContent, 'OFF');
});

test('retour tablette avec préférence ON : le flux manuel reste actif', async () => {
  const ui = setup({ view: 'tablet', stored: '1' });
  await openSocket(ui);
  await until(() => ui.gumCalls === 1 && ui.label.textContent === 'ON');

  ui.emitView('slideshow');
  await until(() => ui.label.textContent === 'ON');
  ui.emitView('tablet');
  await until(() => ui.label.textContent === 'ON');
  assert.equal(ui.gumCalls, 1);
  assert.equal(ui.streams[0].tracks.every((track) => !track.stopped), true);
  assert.equal(ui.storage.get('camera-sharing-enabled'), '1');
});
