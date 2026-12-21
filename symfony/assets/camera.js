// Fallback used while the server announces no ICE servers (see the token
// endpoint in docs/CAMERA_WEBSERVICE.md).
const ICE_SERVERS = [
  { urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302'] },
];

// Servers announced by the token endpoint: the same STUN entries plus, when the
// server has coturn configured, a TURN relay with ephemeral credentials. Kept
// per token because those credentials expire with it.
let announcedIceServers = null;

const CONNECTION_RETRY_DELAY_MS = 3000;
const CAMERA_RETRY_DELAY_MS = 5000;
const HEALTHCHECK_INTERVAL_MS = 5000;
// Watchdog du lien de signalisation : un socket silencieusement tombé reste
// OPEN côté navigateur, seul un ping resté sans pong permet de le détecter.
const HEARTBEAT_INTERVAL_MS = 15000;
const HEARTBEAT_TIMEOUT_MS = 10000;
// La tablette mémorise son choix de partage pour survivre à un rechargement.
const SHARING_STORAGE_KEY = 'camera-sharing-enabled';

const logClientFailure = (action, error) => {
  console.warn(`${action} failed`, error && error.name ? error.name : 'Error');
};

function cameraSocketUrl() {
  // {host} is substituted client-side so LAN devices reach the signaling server too.
  const configured = document.querySelector('meta[name="camera-ws-url"]')?.content.replace('{host}', window.location.hostname);
  if (configured) return configured;
  const scheme = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${scheme}//${window.location.host}/camera-ws`;
}

async function cameraWebSocketToken(role) {
  const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
  if (!sessionResponse.ok) throw new Error('Session introuvable.');
  const session = await sessionResponse.json();
  if (session.authenticated !== true) throw new Error('Session expirée.');

  const response = await fetch('/api/camera/token', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': session.csrfToken },
    body: JSON.stringify({ role }),
  });
  if (!response.ok) throw new Error(`Jeton de signalisation refusé (HTTP ${response.status}).`);

  return response.json();
}

async function openCameraSocket(role, onMessage, extraParams = {}) {
  const { token, iceServers } = await cameraWebSocketToken(role);
  const announced = Array.isArray(iceServers) ? iceServers.filter((server) => server && server.urls) : [];
  announcedIceServers = announced.length > 0 ? announced : null;
  const params = new URLSearchParams({ token, ...extraParams });
  const socket = new WebSocket(`${cameraSocketUrl()}?${params}`);
  socket.onmessage = (event) => {
    try {
      const handled = onMessage(JSON.parse(event.data));
      if (handled instanceof Promise) {
        handled.catch((error) => logClientFailure(`Camera signal async (${role})`, error));
      }
    } catch (error) {
      logClientFailure(`Camera signal parse (${role})`, error);
    }
  };
  return socket;
}

function createPeerConnection() {
  // No iceTransportPolicy: ICE keeps trying host and STUN candidates first and
  // only falls back to relay candidates when the direct path fails.
  return new RTCPeerConnection({ iceServers: announcedIceServers ?? ICE_SERVERS });
}

/**
 * Display name of this camera client, persisted so a page reload evicts its
 * own previous session instead of piling up duplicate entries. `/slideshow?
 * name=Cuisine` renames the device.
 */
function cameraClientName() {
  const requested = new URLSearchParams(window.location.search).get('name');
  if (requested) {
    localStorage.setItem('camera-client-name', requested.trim());

    return requested.trim();
  }
  const stored = localStorage.getItem('camera-client-name');
  if (stored) return stored;
  const generated = `${document.querySelector('[data-camera-node]') ? 'Cam' : 'Tablette'}-${Math.random().toString(36).slice(2, 6)}`;
  localStorage.setItem('camera-client-name', generated);

  return generated;
}

/**
 * Facing mode of the camera to share, persisted like the client name.
 * `/camera-node?facing=user` switches a node to its front camera; camera
 * nodes default to the rear camera (wall-mounted phones), tablets to the front.
 */
function cameraFacingMode() {
  const requested = new URLSearchParams(window.location.search).get('facing');
  if (requested === 'user' || requested === 'environment') {
    localStorage.setItem('camera-facing-mode', requested);

    return requested;
  }
  const stored = localStorage.getItem('camera-facing-mode');
  if (stored === 'user' || stored === 'environment') return stored;
  const fallback = document.querySelector('[data-camera-node]') ? 'environment' : 'user';
  localStorage.setItem('camera-facing-mode', fallback);

  return fallback;
}

// ---------------------------------------------------------------------------
// Publisher side: the slideshow page, the dedicated camera nodes and the
// /tablet toggle register on the signaling server as soon as they open and
// share their camera with viewers that ask to watch it.
// ---------------------------------------------------------------------------

function initCameraPublisher() {
  // The shared stage derives headless sharing from its stable view. The
  // manual tablet choice, headless slideshow sharing and camera nodes remain
  // independent so an automatic view change never rewrites the user's choice.
  const stage = document.querySelector('.dashboard-stage');
  const node = Boolean(document.querySelector('[data-camera-node]'));
  const toggle = document.querySelector('[data-camera-toggle]');
  let headlessSharingEnabled = stage?.dataset.view === 'slideshow';
  let manualSharingEnabled = Boolean(toggle && localStorage.getItem(SHARING_STORAGE_KEY) === '1');
  if (!headlessSharingEnabled && !node && !toggle) return;
  const sharingWanted = () => node || headlessSharingEnabled || manualSharingEnabled;

  const label = toggle?.querySelector('[data-camera-label]') ?? document.querySelector('[data-camera-label]');
  const wsLabel = document.querySelector('[data-ws-state]');
  // Without a strong reference the browser may garbage-collect the socket and
  // silently drop the signaling connection seconds after registering.
  let socket = null;
  let mediaStream = null;
  let socketState = 'off';
  let sessionExpired = false;
  let retryTimer = null;
  let cameraRetryTimer = null;
  let heartbeatTimer = null;
  let heartbeatTimeoutTimer = null;
  // viewerId -> RTCPeerConnection, or null while waiting for the camera to be ON.
  const viewers = new Map();

  const send = (payload) => {
    if (socket && socketState === 'open') {
      socket.send(JSON.stringify(payload));
    }
  };

  const sendStatus = () => {
    send({ type: 'status', cameraOn: mediaStream !== null });
  };

  const hasLiveVideoTrack = () => Boolean(mediaStream)
    && mediaStream.getVideoTracks().some((track) => track.readyState === 'live');

  // Un flux mort (pistes terminées pendant une coupure : veille du téléphone,
  // caméra reprise par le système) ne publie plus rien et produirait une offre
  // morte aux viewers liés : on le libère avant de ré-acquérir ou de rebrancher.
  const releaseDeadStream = () => {
    if (!mediaStream || hasLiveVideoTrack()) return;
    mediaStream.getTracks().forEach((track) => track.stop());
    mediaStream = null;
  };

  const setLabelState = (state) => {
    if (label) {
      label.textContent = state === 'on' ? 'ON' : state === 'ko' ? 'KO' : 'OFF';
      if (node) label.dataset.cameraState = state;
    }
  };

  // data-camera-state va sur le bouton quand il existe, sinon sur le label des
  // pages node ; le texte du label suit l'état dans tous les cas.
  const setToggleState = (state) => {
    if (toggle) {
      toggle.dataset.cameraState = state;
      setLabelState(state);
    } else if (node) {
      setLabelState(state);
    }
  };

  const setWsState = (state, text) => {
    if (!wsLabel) return;
    wsLabel.dataset.wsState = state;
    wsLabel.textContent = text;
  };

  const nameEl = document.querySelector('[data-camera-node-name]');
  if (nameEl) nameEl.textContent = cameraClientName();

  const closePeerFor = (viewerId) => {
    const peer = viewers.get(viewerId);
    if (peer) {
      peer.onicecandidate = null;
      peer.close();
      viewers.set(viewerId, null);
    }
  };

  const createPeerAndOffer = async (viewerId) => {
    if (!mediaStream || viewers.get(viewerId)) return;
    const peer = createPeerConnection();
    viewers.set(viewerId, peer);
    mediaStream.getTracks().forEach((track) => peer.addTrack(track, mediaStream));
    peer.onicecandidate = (event) => {
      if (event.candidate) send({ type: 'ice', to: viewerId, candidate: event.candidate.toJSON() });
    };
    peer.onconnectionstatechange = () => {
      if (['failed', 'closed', 'disconnected'].includes(peer.connectionState)) {
        closePeerFor(viewerId);
      }
    };
    try {
      const offer = await peer.createOffer();
      await peer.setLocalDescription(offer);
      send({ type: 'offer', to: viewerId, sdp: offer.sdp });
    } catch (error) {
      logClientFailure('Camera publisher offer', error);
      closePeerFor(viewerId);
    }
  };

  const onMessage = (message) => {
    switch (message.type) {
      case 'registered':
        socketState = 'open';
        setWsState('on', 'connecté');
        scheduleHeartbeat();
        // Avant de rebrancher les viewers liés : un flux mort leur donnerait un
        // pair figé, que leur healthcheck ne rejouerait pas.
        releaseDeadStream();
        // Re-announce the camera state; the server hands back any viewer
        // still bound to us (signaling server restart or page reload).
        (message.viewers || []).forEach((viewerId) => {
          if (!viewers.has(viewerId)) viewers.set(viewerId, null);
          if (mediaStream) createPeerAndOffer(viewerId);
        });
        // Après une reconnexion, re-acquérir la caméra si le partage est
        // toujours voulu mais que le flux a disparu avec l'ancien socket
        // (tracks terminées) ; sinon se ré-annoncer simplement.
        if (sharingWanted() && !mediaStream) {
          activateSharing({ persist: false });
        } else {
          // Le flux est toujours vivant : remettre le label ON (posé à OFF par
          // onclose) avant de se ré-annoncer.
          if (mediaStream) setToggleState('on');
          sendStatus();
        }
        break;
      case 'pong':
        // Sonde répondue : annuler le délai d'expiration, la prochaine sonde
        // part au prochain battement du cœur.
        if (heartbeatTimeoutTimer) {
          clearTimeout(heartbeatTimeoutTimer);
          heartbeatTimeoutTimer = null;
          scheduleHeartbeat();
        }
        break;
      case 'evicted': {
        // Another page registered under the same name; stop sharing and let
        // the new page own the camera without fighting over reconnects.
        sessionExpired = true;
        // Les sondes du cœur d'un socket mort ne doivent plus tirer.
        clearHeartbeat();
        if (mediaStream) {
          mediaStream.getTracks().forEach((track) => track.stop());
          mediaStream = null;
        }
        viewers.forEach((_, viewerId) => closePeerFor(viewerId));
        viewers.clear();
        setToggleState('off');
        // Ne PAS effacer le choix mémorisé : /slideshow publie sous le même nom
        // client persistant et évince donc la tablette à chaque bascule vers le
        // diaporama ; effacer ici désactiverait silencieusement la fonctionnalité.
        break;
      }
      case 'viewer-joined':
        viewers.set(message.viewerId, null);
        if (mediaStream) createPeerAndOffer(message.viewerId);
        break;
      case 'viewer-left':
        closePeerFor(message.viewerId);
        viewers.delete(message.viewerId);
        break;
      case 'answer': {
        const peer = viewers.get(message.viewerId);
        if (peer && peer.signalingState !== 'stable') {
          peer.setRemoteDescription({ type: 'answer', sdp: message.sdp })
            .catch((error) => logClientFailure('Camera publisher answer', error));
        }
        break;
      }
      case 'ice': {
        const peer = viewers.get(message.viewerId);
        if (peer) {
          peer.addIceCandidate(message.candidate).catch((error) => logClientFailure('Camera publisher ICE', error));
        }
        break;
      }
    }
  };

  const connect = () => {
    if (sessionExpired || socketState === 'open' || socketState === 'connecting') return;
    socketState = 'connecting';
    setWsState('connecting', 'connexion…');
    openCameraSocket('publisher', onMessage, { name: cameraClientName() })
      .then((connection) => {
        socket = connection;
        socket.onopen = () => {
          socketState = 'open';
          setWsState('on', 'connecté');
          scheduleHeartbeat();
        };
        socket.onclose = () => {
          socketState = 'closed';
          // Les sondes d'un socket mort ne doivent plus tirer.
          clearHeartbeat();
          setWsState('off', 'déconnecté');
          // The server dropped our registration with it; while sharing stays
          // enabled, keep the local stream running so a tablet does not
          // re-prompt (and does not flicker): the 'registered' message
          // re-acquires the camera if the tracks died. Otherwise release it.
          if (mediaStream && !sharingWanted()) {
            mediaStream.getTracks().forEach((track) => track.stop());
            mediaStream = null;
          }
          setToggleState('off');
          viewers.clear();
          scheduleReconnect();
          // Un getUserMedia en échec doit être retenté sur les pages collantes
          // (node, headless, toggle partagé) aussi, pas seulement sur node.
          scheduleCameraRetry();
        };
      })
      .catch((error) => {
        socketState = 'closed';
        clearHeartbeat();
        setWsState('off', 'déconnecté');
        logClientFailure('Camera publisher connect', error);
        if (error instanceof Error && error.message.includes('Session expirée')) {
          window.location.reload();
          sessionExpired = true;

          return;
        }
        scheduleReconnect();
        scheduleCameraRetry();
      });
  };

  const scheduleReconnect = () => {
    if (sessionExpired || retryTimer) return;
    retryTimer = setTimeout(() => {
      retryTimer = null;
      connect();
    }, CONNECTION_RETRY_DELAY_MS);
  };

  // Pages « collantes » (node, headless, toggle partagé) : un getUserMedia en
  // échec (téléphone fraîchement réinitialisé, permission en attente) doit être
  // retenté au lieu de laisser la caméra morte.
  const scheduleCameraRetry = () => {
    if (!sharingWanted() || cameraRetryTimer || sessionExpired) return;
    cameraRetryTimer = setTimeout(() => {
      cameraRetryTimer = null;
      activateSharing({ persist: false });
    }, CAMERA_RETRY_DELAY_MS);
  };

  // Watchdog : toutes les 15 s envoyer un ping ; sans pong dans les 10 s, le
  // lien est considéré mort (readyState reste OPEN sur un lien silencieusement
  // tombé) et on ferme le socket pour déclencher le chemin de reconnexion
  // existant (onclose -> scheduleReconnect). Les sondes se chevauchent sont
  // évitées en ré-armant le battement après chaque pong, et un pong d'un
  // ancien socket ne peut pas entretenir un socket mort (comparaison
  // d'instance).
  const clearHeartbeat = () => {
    if (heartbeatTimer) clearTimeout(heartbeatTimer);
    if (heartbeatTimeoutTimer) clearTimeout(heartbeatTimeoutTimer);
    heartbeatTimer = null;
    heartbeatTimeoutTimer = null;
  };

  const scheduleHeartbeat = () => {
    const probed = socket;
    clearHeartbeat();
    if (!probed) return;
    heartbeatTimer = setTimeout(() => {
      heartbeatTimer = null;
      if (socket !== probed || socketState !== 'open') return;
      heartbeatTimeoutTimer = setTimeout(() => {
        heartbeatTimeoutTimer = null;
        if (socket !== probed || socketState !== 'open') return;
        socketState = 'closed';
        clearHeartbeat();
        socket.close();
      }, HEARTBEAT_TIMEOUT_MS);
      send({ type: 'ping' });
    }, HEARTBEAT_INTERVAL_MS);
  };

  const activateSharing = async ({ persist = true } = {}) => {
    // L'appel venant de 'registered' arrive précisément quand les pistes ont pu
    // mourir pendant la coupure : le early return laisserait la caméra morte.
    releaseDeadStream();
    if (mediaStream) {
      if (persist && toggle) {
        manualSharingEnabled = true;
        localStorage.setItem(SHARING_STORAGE_KEY, '1');
      }
      setToggleState('on');
      return;
    }

    try {
      mediaStream = await navigator.mediaDevices.getUserMedia({
        audio: false,
        video: { facingMode: cameraFacingMode(), width: { ideal: 1280 }, height: { ideal: 720 } },
      });
    } catch (error) {
      logClientFailure('Camera activation', error);
      setToggleState('ko');
      if (sharingWanted()) scheduleCameraRetry();
      return;
    }

    if (persist && toggle) {
      manualSharingEnabled = true;
      localStorage.setItem(SHARING_STORAGE_KEY, '1');
    }
    // A rapid slideshow -> tablet change can happen while getUserMedia is
    // pending. Do not leave a headless-only stream running after the return.
    if (!sharingWanted()) {
      mediaStream.getTracks().forEach((track) => track.stop());
      mediaStream = null;
      setToggleState('off');
      sendStatus();
      return;
    }
    setToggleState('on');
    connect();
    sendStatus();
  };

  // Arrêt sans fermer le socket : le publisher reste enregistré avec
  // cameraOn:false. Les changements de vue ne touchent pas au choix manuel.
  const stopSharing = ({ persist = true } = {}) => {
    if (persist && toggle) {
      manualSharingEnabled = false;
      localStorage.setItem(SHARING_STORAGE_KEY, '0');
    }
    if (mediaStream) {
      mediaStream.getTracks().forEach((track) => track.stop());
      mediaStream = null;
      viewers.forEach((_, viewerId) => closePeerFor(viewerId));
      viewers.clear();
    }
    setToggleState('off');
    sendStatus();
  };

  const reconcileView = (view) => {
    if (view === 'slideshow') {
      headlessSharingEnabled = true;
      if (!mediaStream) activateSharing({ persist: false });
      return;
    }
    if (view !== 'tablet') return;
    headlessSharingEnabled = false;
    if (!sharingWanted()) {
      if (mediaStream) stopSharing({ persist: false });
      else setToggleState('off');
    } else if (!mediaStream) {
      activateSharing({ persist: false });
    } else {
      setToggleState('on');
    }
  };
  stage?.addEventListener('dashboard:viewwillchange', (event) => reconcileView(event.detail?.view));

  toggle?.addEventListener('click', () => {
    if (mediaStream) stopSharing();
    else activateSharing();
  });

  connect();
  setToggleState('off');
  // Direct /slideshow and camera nodes auto-share without persisting a manual
  // choice; /tablet only starts when the stored manual choice is ON.
  if (sharingWanted()) activateSharing({ persist: false });
}

// ---------------------------------------------------------------------------
// Viewer side: watch one of the registered cameras from another device.
// ---------------------------------------------------------------------------

function initCameraViewer() {
  const video = document.querySelector('[data-camera-viewer]');
  const listEl = document.querySelector('[data-camera-list]');
  if (!video) return;

  const status = document.querySelector('[data-camera-status]');
  let socket = null;
  let socketState = 'off';
  let peer = null;
  let retryTimer = null;
  let stopped = false;
  let selectedId = null;
  let selectedName = '';
  // Camera id whose watch request the server acknowledged; a pending
  // (unacknowledged) watch is retried by the healthcheck, an acknowledged
  // binding must never be restarted (it would kill the pending negotiation).
  let boundId = null;
  let lastCameras = [];

  const setStatus = (text) => {
    if (status) status.textContent = text;
  };

  const closePeer = () => {
    if (peer) {
      peer.close();
      peer = null;
    }
    video.srcObject = null;
  };

  const watchCamera = (camera) => {
    if (socketState !== 'open') return;
    if (camera.id === selectedId && camera.id === boundId) return;
    if (camera.id !== selectedId) closePeer();
    selectedId = camera.id;
    selectedName = camera.name;
    socket.send(JSON.stringify({ type: 'watch', to: camera.id }));
    renderCameras(lastCameras);
    setStatus(`Connexion à ${camera.name}…`);
  };

  const renderCameras = (cameras) => {
    if (!listEl) return;
    listEl.textContent = '';
    cameras.forEach((camera) => {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      button.classList.toggle('is-selected', camera.id === selectedId);
      button.disabled = !camera.cameraOn;
      button.title = camera.cameraOn
        ? `Voir le flux de ${camera.name}`
        : `${camera.name} : caméra inactive ou déconnectée`;
      button.textContent = camera.cameraOn ? `${camera.name} ●` : `${camera.name} ○`;
      button.addEventListener('click', () => watchCamera(camera));
      item.appendChild(button);
      listEl.appendChild(item);
    });
  };

  const onMessage = async (message) => {
    switch (message.type) {
      case 'cameras': {
        const cameras = message.list || [];
        lastCameras = cameras;
        renderCameras(cameras);

        // A camera vanished (server restart, disconnect): give up on it.
        if (selectedId !== null && !cameras.some((camera) => camera.id === selectedId)) {
          closePeer();
          setStatus(`${selectedName} est déconnectée; nouvel essai dès son retour…`);
          selectedId = null;
          selectedName = '';
          boundId = null;
        }

        const active = cameras.filter((camera) => camera.cameraOn);
        if (cameras.length === 0) {
          setStatus('Aucune caméra enregistrée.');
          break;
        }
        if (active.length === 0) {
          setStatus(selectedId !== null
            ? `${selectedName} a arrêté le partage; en attente…`
            : 'Aucune caméra active.');
          break;
        }

        // Re-attach automatically (after a signaling restart the selection
        // survives but the binding does not; the healthcheck re-establishes it).
        if (selectedId === null) {
          if (active.length === 1) {
            // Single usable camera: connect to it right away, no click needed.
            watchCamera(active[0]);
          } else {
            const noun = `caméra${active.length > 1 ? 's' : ''}`;
            setStatus(`${active.length} ${noun} disponible${active.length > 1 ? 's' : ''} — cliquez sur une caméra.`);
          }
          break;
        }

        const current = cameras.find((camera) => camera.id === selectedId);
        if (current && current.cameraOn) {
          watchCamera(current);
        }
        break;
      }
      case 'watching':
        boundId = message.to;
        break;
      case 'offer':
        setStatus(`Connexion à ${selectedName}…`);
        await acceptOffer(message.sdp);
        break;
      case 'ice':
        if (peer) {
          await peer.addIceCandidate(message.candidate).catch((error) => logClientFailure('Camera viewer ICE', error));
        }
        break;
      case 'publisher-left':
        // The healthcheck re-watches as soon as the camera registers again.
        setStatus(`${selectedName} est déconnectée; nouvel essai dès son retour…`);
        closePeer();
        break;
      case 'publisher-stopped':
        setStatus(`${selectedName} a arrêté le partage; en attente…`);
        closePeer();
        break;
      case 'error':
        setStatus(message.message || 'Erreur de signalisation.');
        break;
    }
  };

  const acceptOffer = async (offerSdp) => {
    const pc = createPeerConnection();
    closePeer();
    peer = pc;
    pc.ontrack = (event) => {
      if (video.srcObject !== event.streams[0]) {
        video.srcObject = event.streams[0];
        video.play().catch((error) => logClientFailure('Camera viewer play', error));
        setStatus('');
      }
    };
    pc.onconnectionstatechange = () => {
      // Dropping the dead peer lets the healthcheck re-watch the camera.
      if (pc && ['failed', 'disconnected', 'closed'].includes(pc.connectionState)) {
        closePeer();
      }
    };
    pc.onicecandidate = (event) => {
      if (event.candidate) {
        socketState === 'open' && socket.send(JSON.stringify({ type: 'ice', candidate: event.candidate.toJSON() }));
      }
    };
    await pc.setRemoteDescription({ type: 'offer', sdp: offerSdp });
    // A newer offer may have replaced this negotiation while we awaited.
    if (peer !== pc) {
      pc.close();

      return;
    }
    const answer = await pc.createAnswer();
    await pc.setLocalDescription(answer);
    if (peer !== pc) {
      pc.close();

      return;
    }
    socketState === 'open' && socket.send(JSON.stringify({ type: 'answer', sdp: answer.sdp }));
  };

  const disconnect = () => {
    stopped = true;
    if (retryTimer) clearTimeout(retryTimer);
    socket?.close();
    closePeer();
  };

  const connect = () => {
    if (stopped || socketState === 'open' || socketState === 'connecting') return;
    socketState = 'connecting';
    setStatus('Connexion au serveur…');
    openCameraSocket('viewer', onMessage)
      .then((connection) => {
        socket = connection;
        socket.onopen = () => {
          socketState = 'open';
          setStatus('Recherche des caméras…');
        };
        socket.onclose = () => {
          socketState = 'closed';
          // The signaling server dropped our bindings with it.
          boundId = null;
          if (!stopped) {
            closePeer();
            retryTimer = setTimeout(connect, CONNECTION_RETRY_DELAY_MS);
          }
        };
      })
      .catch((error) => {
        logClientFailure('Camera viewer connect', error);
        socketState = 'closed';
        if (error instanceof Error && error.message.includes('Session expirée')) {
          window.location.reload();
          stopped = true;

          return;
        }
        setStatus('Serveur de signalisation injoignable, nouvel essai…');
        retryTimer = setTimeout(connect, CONNECTION_RETRY_DELAY_MS);
      });
  };

  // Healthcheck: poll the registered cameras every 5 seconds. The server only
  // reports connections that are still open on its side with their camera ON,
  // so the list tracks what is actually usable.
  setInterval(() => {
    if (!stopped && socketState === 'open') {
      socket.send(JSON.stringify({ type: 'cameras' }));
    }
  }, HEALTHCHECK_INTERVAL_MS);

  connect();
  window.addEventListener('beforeunload', disconnect);
}

initCameraPublisher();
initCameraViewer();
