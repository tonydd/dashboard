import './styles/chat.css';
import './chatLogic.js';
import './chatGame.js';
import './chatGameView.js';

const logic = globalThis.ChatLogic;
const gameView = globalThis.ChatGameView;
const chatPage = document.querySelector('[data-chat-page]');

if (chatPage) {
  const conversationList = chatPage.querySelector('[data-chat-conversation-list]');
  const sidebarStatus = chatPage.querySelector('[data-chat-sidebar-status]');
  const newButton = chatPage.querySelector('[data-chat-new]');
  const tabButtons = [...chatPage.querySelectorAll('[data-chat-tab]')];
  const archiveButton = chatPage.querySelector('[data-chat-archive]');
  const deleteButton = chatPage.querySelector('[data-chat-delete]');
  const titleEl = chatPage.querySelector('[data-chat-title]');
  const messagesEl = chatPage.querySelector('[data-chat-messages]');
  const statusEl = chatPage.querySelector('[data-chat-status]');
  const form = chatPage.querySelector('[data-chat-form]');
  const input = form.querySelector('[data-chat-input]');
  const sendButton = form.querySelector('[data-chat-send]');
  const counterEl = form.querySelector('[data-chat-counter]');
  const quotaEl = chatPage.querySelector('[data-chat-quota]');
  const priorityInput = chatPage.querySelector('[data-chat-priority-input]');
  const prioritySave = chatPage.querySelector('[data-chat-priority-save]');
  const priorityStatus = chatPage.querySelector('[data-chat-priority-status]');
  const similarEl = chatPage.querySelector('[data-chat-similar]');
  const gameToggle = chatPage.querySelector('[data-chat-game-toggle]');
  const menuButton = chatPage.querySelector('[data-chat-menu]');
  const scrimEl = chatPage.querySelector('[data-chat-scrim]');
  const modePicker = form.querySelector('[data-chat-mode-picker]');
  const modeTrigger = form.querySelector('[data-chat-mode-trigger]');
  const modeMenu = form.querySelector('[data-chat-mode-menu]');
  const modeTriggerIcon = form.querySelector('[data-chat-mode-icon]');
  const jumpButton = chatPage.querySelector('[data-chat-jump]');

  const MODE_STORAGE_KEY = 'minichat-mode';
  const SIMILAR_DEBOUNCE_MS = 400;

  let conversations = [];
  let activeId = null;
  let activeConversation = null;
  let pollTimer = null;
  let sending = false;
  let creating = false;
  let showArchived = false;
  // Flux SSE en cours : { conversationId, messageId, text, stageMessage, steps,
  // progress, etaSeconds, startedAt } ou null. steps est le journal des étapes
  // (une ligne par étape, la précédente marquée « terminé »), stageMessage le
  // libellé de repli tant qu'aucune étape n'est arrivée, startedAt sert au
  // temps écoulé quand l'ETA est inconnue.
  let liveStream = null;
  // Conversation propriétaire du flux attaché (null si détaché) : garde des
  // handlers SSE (aucun rendu croisé entre conversations) et cible du
  // détachement à la bascule.
  let streamingConversationId = null;
  // Génération connue en cours { conversationId, messageId } : survit au
  // détachement du flux (le worker continue) et reflète le verrou serveur par
  // utilisateur (une seule génération à la fois). Pilote le bouton Stop et la
  // pastille « en cours » du volet.
  let generating = null;
  // Éléments du flux affiché, capturés au rendu pour le mettre à jour en place :
  // reconstruire la conversation à chaque token la faisait clignoter et
  // remettait son défilement à zéro.
  let liveBubble = null;
  let liveProgressLabel = null;
  let liveProgressFill = null;
  // Le fil suit-il le texte qui arrive ? Vrai au démarrage d'un flux, faux dès
  // que l'utilisateur remonte lire plus haut (c'est lui qui a la main), vrai de
  // nouveau quand il redescend sur le message en cours ou utilise la pastille
  // « Nouveau texte ». Une intention explicite remplace l'ancienne heuristique
  // de distance, qui coupait le suivi dès qu'un bloc dépassait son seuil.
  let followStream = true;
  // Nombre de poses de défilement programmatiques dont l'événement `scroll`
  // n'est pas encore arrivé : ils ne traduisent aucune intention et sont donc
  // ignorés par l'écouteur. Le navigateur peut coalescer deux poses en un seul
  // événement, d'où la remise à zéro différée (voir expectScroll).
  let pendingScrolls = 0;
  let pendingScrollTimer = null;
  // Signature du dernier volet rendu : un rendu identique est ignoré.
  let renderedSidebar = '';
  // Séquence de sélection : une réponse API obsolète (clics rapides) est ignorée.
  let selectSeq = 0;
  // Échecs consécutifs du polling (backoff du repli réseau).
  let pollFailures = 0;
  // Le Stop annule la génération côté serveur puis détache le flux : le
  // ré-attachement automatique (selectConversation) ne doit pas reprendre le
  // stream aussitôt. Drapeau à consommation unique, réarmé à chaque
  // sélection de conversation.
  let detachRequested = false;
  // AbortController du flux SSE en cours (coupure réseau), ou null.
  let activeAbort = null;
  // Arrêt demandé pour la génération en cours : le POST de stop n'est envoyé
  // qu'une fois, les clics suivants sont ignorés jusqu'au flux suivant.
  let stopRequested = false;
  // Clés des messages déjà animés à l'apparition (voir enterClassFor) : la liste
  // est reconstruite à chaque token, on n'anime donc que les nouveaux messages.
  let animatedMessageKeys = new Set();
  const seenTempMessages = new WeakSet();
  // Suggestions de conversations similaires : debounce du dernier typing,
  // séquence pour ne rendre que la réponse la plus récente.
  let similarTimer = null;
  let similarSeq = 0;
  // Blocs de sources dépliés par l'utilisateur, par clé de message (`id-<id>`
  // ou l'objet message temporaire du flux). Le fil est reconstruit à chaque
  // rendu : sans cette mémoire, un dépliage pendant le live flux serait refermé
  // au token suivant.
  const expandedSources = new Set();
  // Carte de jeu de l'attente : le nœud est construit une fois, puis réinséré
  // dans le fil après chaque rendu. La fin de génération ne la referme pas,
  // seule la croix (ou le bouton d'en-tête) la ferme.
  const gameCard = gameView ? gameView.mount({ onClose: syncGameToggle }) : null;

  /**
   * Identité push locale (dashboard.push.identity, partagée avec la page
   * notifications) pour signaler au serveur quel appareil envoie la
   * requête : il recevra la notification de fin de génération. Null si
   * l'appareil n'est pas identifié.
   */
  function pushInstallation() {
    try {
      const parsed = JSON.parse(localStorage.getItem('dashboard.push.identity') || 'null');
      return parsed && /^[a-f0-9]{64}$/.test(parsed.installation) ? parsed.installation : null;
    } catch {
      return null;
    }
  }

  async function api(url, method = 'GET', body = null) {
    const headers = {};
    if (method !== 'GET') {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour utiliser le chat.');
      headers['X-CSRF-Token'] = session.csrfToken;
      if (body !== null) headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, { method, headers, credentials: 'same-origin', cache: 'no-store', body: body === null ? null : JSON.stringify(body) });
    const result = await response.json().catch(() => ({}));
    return { ok: response.ok, status: response.status, data: result };
  }

  function setStatus(text) {
    statusEl.textContent = text;
  }

  /* ---------- Suivi du bas du fil ---------- */

  // Tolérance (px) : en deçà, le fil est considéré comme posé sur le bas.
  const BOTTOM_TOLERANCE = 24;
  // Marge (px) laissée sous le message en cours quand le fil le suit.
  const FOLLOW_MARGIN = 16;

  /** Annonce une pose de défilement programmatique, ignorée par l'écouteur. */
  function expectScroll() {
    // Une pose = au plus un événement `scroll` (le navigateur peut aussi
    // coalescer deux poses d'une même tâche) : un compteur remis à 1 ne peut
    // donc pas avaler plusieurs gestes de l'utilisateur.
    pendingScrolls = 1;
    if (pendingScrollTimer !== null) clearTimeout(pendingScrollTimer);
    pendingScrollTimer = setTimeout(() => {
      pendingScrolls = 0;
      pendingScrollTimer = null;
    }, 150);
  }

  /** Applique une position de défilement voulue par le code. */
  function scrollMessagesTo(target) {
    expectScroll();
    messagesEl.scrollTop = target;
  }

  /** Défilement maximal de la liste des messages. */
  function maxScrollTop() {
    return Math.max(0, messagesEl.scrollHeight - messagesEl.clientHeight);
  }

  /**
   * Position qui garde le texte en cours visible ; à défaut de message en cours
   * rendu, le bas du fil. L'ancre est le bas du message (progress, étapes,
   * sources, heure) quand cet habillage tient dans la zone visible, sinon le bas
   * de la bulle : un journal d'étapes plus haut que l'écran ne doit pas repousser
   * le texte streamé hors du champ. Viser la bulle et non le bas absolu évite
   * aussi que la carte de jeu, montée après elle, le pousse hors de l'écran.
   */
  function followScrollTarget() {
    const bubble = liveBubble;
    const row = bubble !== null ? bubble.closest('.chat-message') : null;
    const max = maxScrollTop();
    if (row === null) return max;
    const listRect = messagesEl.getBoundingClientRect();
    const rowRect = row.getBoundingClientRect();
    const bubbleRect = bubble.getBoundingClientRect();
    const visible = messagesEl.clientHeight;
    const chrome = rowRect.bottom - bubbleRect.bottom;
    const anchorBottom = chrome <= visible - 2 * FOLLOW_MARGIN ? rowRect.bottom : bubbleRect.bottom;
    return logic.followTarget({
      scrollTop: messagesEl.scrollTop,
      rowBottom: anchorBottom - listRect.top,
      clientHeight: visible,
      maxScroll: max,
      margin: FOLLOW_MARGIN,
    });
  }

  /**
   * Ramène le fil sur le message en cours quand l'utilisateur suit la
   * génération. Le suivi tient une position (le bas du message), dans les deux
   * sens : un bloc markdown qui grandit d'un coup ne peut plus laisser le texte
   * hors de l'écran, ni sous le bas, ni au-dessus du haut.
   */
  function followLive({ force = false } = {}) {
    if (force || followStream) {
      const target = followScrollTarget();
      if (Math.abs(messagesEl.scrollTop - target) > 1) scrollMessagesTo(target);
    }
    syncJumpButton();
  }

  /**
   * Pastille « Nouveau texte » : visible seulement pendant une génération que
   * l'utilisateur ne suit plus, pour lui rendre le bas du fil d'un geste.
   */
  function syncJumpButton() {
    if (jumpButton === null) return;
    const busy = sending || generating !== null || liveStream !== null;
    jumpButton.hidden = !busy || followStream;
  }

  // Seul l'utilisateur qui défile exprime une intention : il suit tant qu'il
  // reste sur la position du message en cours, et reprend la main dès qu'il
  // s'en écarte (pour relire plus haut ou regarder la carte de jeu).
  messagesEl.addEventListener('scroll', () => {
    if (pendingScrolls > 0) {
      pendingScrolls -= 1;
      return;
    }
    followStream = Math.abs(messagesEl.scrollTop - followScrollTarget()) <= BOTTOM_TOLERANCE;
    syncJumpButton();
  }, { passive: true });

  if (jumpButton !== null) {
    jumpButton.addEventListener('click', () => {
      followStream = true;
      followLive({ force: true });
    });
  }

  /* ---------- Tiroir latéral mobile (off-canvas) ---------- */

  const mobileQuery = window.matchMedia('(max-width: 860px)');

  /** Ouvre/ferme le tiroir des conversations (mobile uniquement). */
  function setSidebarOpen(open) {
    chatPage.classList.toggle('chat-sidebar-open', open);
    menuButton.setAttribute('aria-expanded', String(open));
    scrimEl.hidden = !open;
  }

  menuButton.addEventListener('click', () => {
    setSidebarOpen(!chatPage.classList.contains('chat-sidebar-open'));
  });

  scrimEl.addEventListener('click', () => setSidebarOpen(false));

  if (gameToggle !== null) {
    gameToggle.addEventListener('click', () => {
      if (gameView.isOpen()) {
        gameView.close();
        return;
      }
      openGame();
    });
  }

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      if (chatPage.classList.contains('chat-sidebar-open')) setSidebarOpen(false);
      if (!modeMenu.hidden) setModeMenuOpen(false);
    }
  });

  // Redimensionnement qui quitte le mode mobile : on referme le tiroir.
  mobileQuery.addEventListener('change', () => {
    setSidebarOpen(false);
    syncVisualViewport();
  });

  /**
   * Clavier virtuel (iOS) : 100dvh ne suit pas le clavier. On cale la hauteur
   * de la page sur le viewport visuel pour garder le composeur visible, et on
   * remonte les messages quand la saisie est active. Hors mobile, la hauteur
   * CSS reprend la main. Les hauteurs transitoires (rubber-band du
   * pull-to-refresh, clavier fermé) sont ignorées : une valeur périmée laissait
   * la page plus courte que l'écran, d'où une bande de fond en haut et un
   * composeur hors de portée.
   */
  function syncVisualViewport() {
    const height = mobileQuery.matches
      ? logic.clampPageHeight(globalThis.visualViewport, globalThis.innerHeight)
      : null;
    chatPage.style.height = height === null ? '' : `${height}px`;
    if (height !== null && document.activeElement === input) followLive();
  }

  if (globalThis.visualViewport) {
    globalThis.visualViewport.addEventListener('resize', syncVisualViewport);
  }
  window.addEventListener('orientationchange', syncVisualViewport);

  const SEND_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M3.4 20.4 21.9 12 3.4 3.6l-.01 6.53L15 12 3.39 13.87z"/></svg>';
  const STOP_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2" fill="currentColor"/></svg>';

  /** Bascule le bouton rond entre Envoyer (repos) et Stop (génération en cours). */
  function setSendMode(stop) {
    sendButton.innerHTML = stop ? STOP_ICON : SEND_ICON;
    sendButton.classList.toggle('chat-send-stop', stop);
    sendButton.setAttribute('aria-label', stop ? 'Arrêter la génération' : 'Envoyer');
    sendButton.title = stop ? 'Arrêter la génération' : 'Envoyer';
    // Le champ est vidé dès l'envoi : la validation native du textarea
    // bloquerait alors le submit du bouton Stop. Elle ne vaut que pour un
    // envoi (le JS valide de toute façon le contenu).
    input.required = !stop;
  }

  /**
   * État du bouton rond d'après la génération connue : le verrou de génération
   * est par utilisateur côté serveur, le bouton reste donc Stop même sur une
   * autre conversation — et le Stop vise la conversation propriétaire.
   */
  function syncSendMode() {
    setSendMode(generating !== null);
    syncGameOffer();
  }

  /** Reflète l'état ouvert/fermé de la carte sur le bouton d'en-tête. */
  function syncGameToggle() {
    if (gameToggle === null || gameCard === null) return;
    const open = gameView.isOpen();
    gameToggle.classList.toggle('is-active', open);
    gameToggle.setAttribute('aria-pressed', String(open));
  }

  /** Réinsère la carte en fin de fil : le fil est reconstruit à chaque étape. */
  function mountGameCard() {
    if (gameCard === null || !gameView.isOpen()) return;
    messagesEl.append(gameCard);
  }

  /**
   * Ouvre la carte dès qu'une génération démarre (à l'envoi du message, sans
   * délai). Proposée une fois, elle reste ensuite ouverte : elle ne dépend plus
   * de la génération. Fermée par l'utilisateur, elle n'est pas reproposée dans
   * la session (d'où le bouton d'en-tête pour la rouvrir).
   */
  function syncGameOffer() {
    const busy = sending || generating !== null || liveStream !== null;
    if (!busy) return;
    if (gameCard === null || gameView.isOpen() || gameView.isDismissed()) return;
    openGame();
  }

  function openGame() {
    if (gameCard === null || gameView.isOpen()) return;
    gameView.open(messagesEl);
    scrollMessagesTo(maxScrollTop());
    syncGameToggle();
  }

  /** Enregistre la génération connue en cours (conversation + message). */
  function trackGeneration(conversationId, messageId) {
    generating = { conversationId, messageId };
    stopRequested = false;
    syncSendMode();
    // Pastille « en cours » du volet : elle dépend de `generating`.
    renderSidebar();
    syncJumpButton();
  }

  /** Oublie la génération connue (terminée, en erreur ou arrêtée). */
  function clearGeneration() {
    generating = null;
    stopRequested = false;
    syncSendMode();
    renderSidebar();
    syncJumpButton();
  }

  /**
   * Classe d'animation d'apparition pour un message, uniquement la première
   * fois qu'il est rendu (les rendus suivants, un par token, restent statiques).
   */
  function enterClassFor(raw) {
    if (raw.id !== null && raw.id !== undefined) {
      const key = `id-${raw.id}`;
      if (animatedMessageKeys.has(key)) return '';
      animatedMessageKeys.add(key);
    } else if (seenTempMessages.has(raw)) {
      return '';
    } else {
      seenTempMessages.add(raw);
    }
    return ' chat-enter';
  }

  function stopPolling() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
  }

  function currentModeSelection() {
    const checked = form.querySelector('input[name="chat-mode"]:checked');
    return checked ? checked.value : 'local';
  }

  function restoreModeSelection() {
    // Le mode par défaut défini par utilisateur (admin « Chat IA », rendu par le
    // serveur) prime sur le dernier mode mémorisé par ce navigateur : la mémoire
    // locale ne sert plus que de repli quand aucun défaut n'est configuré.
    const saved = globalThis.localStorage ? localStorage.getItem(MODE_STORAGE_KEY) : null;
    const selection = logic.initialModeSelection(form.dataset.chatDefaultMode || '', saved);
    const radio = form.querySelector(`input[name="chat-mode"][value="${selection}"]`);
    if (radio) radio.checked = true;
  }

  /* ---------- Sélecteur de mode : picto + menu déroulant ---------- */

  const MODE_ICONS = {
    local: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M10 2a8 8 0 1 0 4.9 14.32l5.39 5.39 1.42-1.42-5.39-5.39A8 8 0 0 0 10 2zm0 2a6 6 0 1 1 0 12 6 6 0 0 1 0-12z"/></svg>',
    'local:assistant': '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M12 2a7 7 0 0 0-7 7v6a2 2 0 0 0 2 2h2v-7H7.5A5.5 5.5 0 0 1 17.5 10H15v7h2.5a2 2 0 0 0 2-2V9a7 7 0 0 0-7-7z"/></svg>',
    pro: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M13 2 3 14h7l-1 8 10-12h-7z"/></svg>',
  };

  /** Ouvre/ferme le menu des modes (le choix lui-même passe par les radios). */
  function setModeMenuOpen(open) {
    modeMenu.hidden = !open;
    modeTrigger.setAttribute('aria-expanded', String(open));
  }

  /** Synchronise le picto du bouton et surligne l'item actif du menu. */
  function updateModeTrigger() {
    const selection = currentModeSelection();
    modeTriggerIcon.innerHTML = MODE_ICONS[selection] || MODE_ICONS.local;
    for (const item of modeMenu.querySelectorAll('.chat-mode-item')) {
      const input = item.querySelector('input');
      item.classList.toggle('active', input.checked);
    }
  }

  modeTrigger.addEventListener('click', () => setModeMenuOpen(modeMenu.hidden));

  document.addEventListener('click', (event) => {
    if (!modeMenu.hidden && !modePicker.contains(event.target)) setModeMenuOpen(false);
  });

  function updateCounter() {
    // Longueur en unités UTF-16, comme l'attribut maxlength du textarea.
    const length = input.value.length;
    counterEl.textContent = length > 0 ? `${length}/${logic.MAX_CONTENT_LENGTH}` : '';
  }

  /** Vide le composeur : le brouillon est consommé dès que l'envoi est accepté. */
  function clearComposer() {
    input.value = '';
    input.style.height = 'auto';
    updateCounter();
    hideSimilar();
  }

  /** Restaure le brouillon quand l'envoi a échoué avant d'être accepté. */
  function restoreComposer(draft) {
    if (typeof draft !== 'string' || draft === '' || input.value !== '') return;
    input.value = draft;
    updateCounter();
  }

  function renderSidebar() {
    const visible = logic.sortConversations(logic.filterConversations(conversations, showArchived));
    sidebarStatus.textContent = visible.length === 0
      ? (showArchived ? 'Aucune conversation archivée.' : 'Aucune conversation active pour le moment.')
      : '';
    // Reconstruction de toute la liste : à ne faire que si le rendu change
    // (chaque token repeignait le volet, ce qui le faisait clignoter et perdait
    // les clics en cours).
    const signature = logic.sidebarSignature(visible, activeId, generating && generating.conversationId, showArchived);
    if (signature === renderedSidebar) return;
    renderedSidebar = signature;
    conversationList.replaceChildren();
    if (visible.length === 0) return;
    for (const conversation of visible) {
      const item = document.createElement('li');
      item.className = 'chat-conversation-item' + (conversation.id === activeId ? ' active' : '');
      item.dataset.conversationId = String(conversation.id);
      const button = document.createElement('button');
      button.type = 'button';
      const title = document.createElement('span');
      title.className = 'chat-conversation-title';
      title.textContent = conversation.title;
      const meta = document.createElement('span');
      meta.className = 'chat-conversation-meta';
      const date = document.createElement('span');
      date.textContent = logic.formatRelativeDate(conversation.updatedAt);
      meta.append(date);
      if (conversation.lastMessagePreview) {
        const preview = document.createElement('span');
        preview.className = 'chat-conversation-preview';
        preview.textContent = conversation.lastMessagePreview;
        meta.append(preview);
      }
      // Pastille « en cours » : la conversation affichée se fie à l'état réel
      // de ses messages, les autres à la génération connue (flux détaché).
      const pendingHere = activeConversation && activeConversation.id === conversation.id
        ? logic.hasPendingAssistant(activeConversation)
        : Boolean(generating && generating.conversationId === conversation.id);
      if (pendingHere) {
        const badge = document.createElement('span');
        badge.className = 'chat-badge-en-cours';
        badge.textContent = 'en cours';
        meta.append(badge);
      }
      button.append(title, meta);
      button.addEventListener('click', () => selectConversation(conversation.id));
      item.append(button);
      conversationList.append(item);
    }
  }

  /**
   * Bouton dépliant des sources d'une réponse assistant : replié par défaut,
   * la liste n'est construite qu'une fois (liens ouverts dans un nouvel onglet,
   * attributs de sécurité inchangés).
   */
  function appendSourceLinks(wrap, sources, key) {
    if (!sources || sources.length === 0) return;
    const container = document.createElement('div');
    container.className = 'chat-sources-block';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'chat-sources-toggle';
    toggle.textContent = logic.sourcesLabel(sources.length);
    const expanded = expandedSources.has(key);
    toggle.setAttribute('aria-expanded', String(expanded));
    const chevron = document.createElement('span');
    chevron.className = 'chat-sources-chevron';
    chevron.setAttribute('aria-hidden', 'true');
    chevron.textContent = expanded ? '▾' : '▸';
    toggle.append(chevron);
    const list = document.createElement('div');
    list.className = 'chat-sources';
    list.hidden = !expanded;
    for (const source of sources) {
      const link = document.createElement('a');
      link.href = source.url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      // Libellé textuel uniquement : jamais d'HTML injecté.
      link.textContent = `[${source.id}] ${source.title}`;
      list.append(link);
    }
    toggle.addEventListener('click', () => {
      const open = !list.hidden;
      list.hidden = open;
      toggle.setAttribute('aria-expanded', String(!list.hidden));
      chevron.textContent = list.hidden ? '▸' : '▾';
      // L'état survit aux re-rendus (flux live) : mémorisé par clé de message.
      if (list.hidden) expandedSources.delete(key);
      else expandedSources.add(key);
    });
    container.append(toggle, list);
    wrap.append(container);
  }

  /**
   * Progression monotone + ETA lissée : la barre ne recule jamais, l'ETA est
   * moyennée. Au changement d'étape (reset), la nouvelle estimation du serveur
   * est reprise telle quelle : lisser par-dessus fausserait la valeur.
   */
  function applyStreamProgress(progress, etaSeconds, resetEta = false) {
    if (liveStream === null) return;
    if (Number.isFinite(Number(progress))) {
      liveStream.progress = Math.max(liveStream.progress || 0, Number(progress));
    }
    if (etaSeconds !== undefined) {
      const value = Number(etaSeconds);
      liveStream.etaSeconds = resetEta
        ? (Number.isFinite(value) ? Math.round(value) : null)
        : logic.smoothEta(liveStream.etaSeconds, etaSeconds);
    }
  }

  /** Bloc « journal d'étapes » du flux en cours : une ligne par étape + liens. */
  function buildStepsBlock(steps, elapsedSeconds) {
    const list = document.createElement('ol');
    list.className = 'chat-progress-steps';
    for (const step of steps) {
      const item = document.createElement('li');
      item.className = 'chat-progress-step' + (step.done ? ' is-done' : '');
      const line = document.createElement('span');
      line.className = step.done ? 'chat-progress-step-label' : 'chat-progress-label';
      line.textContent = logic.formatStepLabel(step, liveStream.progress, liveStream.etaSeconds, elapsedSeconds);
      if (!step.done) line.setAttribute('role', 'status');
      item.append(line);
      const links = Array.isArray(step.links) ? step.links : [];
      if (links.length > 0) {
        // Liens consultés, affichés dès la sortie de SearXNG (texte brut : le
        // libellé est l'URL, jamais d'HTML injecté).
        const wrap = document.createElement('span');
        wrap.className = 'chat-progress-links';
        for (const link of links) {
          const anchor = document.createElement('a');
          anchor.href = link.url;
          anchor.target = '_blank';
          anchor.rel = 'noopener noreferrer';
          anchor.title = link.title || link.url;
          anchor.textContent = `[${link.id}] ${link.url}`;
          wrap.append(anchor);
        }
        item.append(wrap);
      }
      list.append(item);
    }

    return list;
  }

  /**
   * Rattache le payload d'une trame done/stopped au message assistant de la
   * conversation affichée (dernier message assistant) : le libellé « payload »
   * apparaît dès la fin du flux, avant même le rechargement éventuel.
   */
  function attachFramePayload(frame) {
    const payload = Array.isArray(frame.payload) ? frame.payload : null;
    if (payload === null || !activeConversation || !Array.isArray(activeConversation.messages)) return;
    for (let i = activeConversation.messages.length - 1; i >= 0; i -= 1) {
      const message = activeConversation.messages[i];
      if (message.role === 'assistant') {
        message.payload = payload;
        break;
      }
    }
  }

  /**
   * Bouton de copie du texte brut d'un message (utilisateur ou assistant,
   * y compris pendant le flux). Clipboard API avec repli execCommand ;
   * retour visuel bref et zone aria-live pour les lecteurs d'écran.
   */
  function buildCopyButton(message) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'chat-copy';
    button.textContent = 'Copier';
    button.setAttribute('aria-label', message.role === 'user' ? "Copier le message de l'utilisateur" : 'Copier la réponse de l’assistant');
    const live = document.createElement('span');
    live.className = 'visually-hidden';
    live.setAttribute('aria-live', 'polite');
    button.append(live);
    let resetTimer = null;
    button.addEventListener('click', async () => {
      const text = logic.buildCopyText(message);
      let ok = false;
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        try {
          await navigator.clipboard.writeText(text);
          ok = true;
        } catch {
          ok = false;
        }
      }
      if (!ok) {
        // Repli : un textarea éphémère sélectionné + execCommand('copy').
        const fallback = document.createElement('textarea');
        fallback.value = text;
        fallback.setAttribute('readonly', '');
        fallback.style.position = 'fixed';
        fallback.style.opacity = '0';
        document.body.append(fallback);
        fallback.select();
        try {
          ok = document.execCommand('copy');
        } catch {
          ok = false;
        }
        fallback.remove();
      }
      button.textContent = ok ? 'Copie' : 'Échec';
      live.textContent = ok ? 'Texte copié dans le presse-papiers' : 'Copie impossible';
      clearTimeout(resetTimer);
      resetTimer = setTimeout(() => {
        button.textContent = 'Copier';
        live.textContent = '';
      }, 1500);
    });
    return button;
  }

  /**
   * Lien « payload » dépliable sous une réponse assistant : affiche les corps
   * JSON envoyés au middleware, en textContent uniquement (aucune injection).
   */
  function buildPayloadBlock(message) {
    const label = logic.formatPayloadLabel(message.payload);
    if (label === null) return null;
    const container = document.createElement('div');
    container.className = 'chat-payload';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'chat-payload-toggle';
    toggle.setAttribute('aria-expanded', 'false');
    toggle.textContent = label;
    const details = document.createElement('pre');
    details.className = 'chat-payload-body';
    details.hidden = true;
    const code = document.createElement('code');
    // Rendu sûr : textContent, jamais innerHTML.
    code.textContent = logic.formatPayloadText(message.payload);
    details.append(code);
    toggle.addEventListener('click', () => {
      const open = details.hidden;
      details.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
    });
    container.append(toggle, details);
    return container;
  }

  function renderMessages() {
    // Le suivi n'est rétabli qu'en fin de rendu et seulement si l'utilisateur
    // suivait déjà : un rendu ne doit pas lui reprendre la main pendant qu'il
    // relit plus haut. Vider la liste remet le défilement à zéro, d'où la pose
    // annoncée avant (sinon l'utilisateur serait censé avoir remonté).
    const follow = followStream;
    // Le fil est vidé, donc la carte de jeu en est détachée : elle perd le
    // focus s'il était dedans. Le nœud survit, on le réinsère et on rend le
    // focus au même élément.
    const focused = gameCard !== null && gameCard.contains(document.activeElement)
      ? document.activeElement
      : null;
    expectScroll();
    messagesEl.replaceChildren();
    liveBubble = null;
    liveProgressLabel = null;
    liveProgressFill = null;
    if (!activeConversation || !Array.isArray(activeConversation.messages) || activeConversation.messages.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'chat-empty';
      empty.textContent = 'Posez votre question : la réponse est générée localement, avec ses sources.';
      messagesEl.append(empty);
      mountGameCard();
      if (focused !== null) focused.focus({ preventScroll: true });
      return;
    }
    for (const raw of activeConversation.messages) {
      const message = logic.formatMessage(raw);
      // Message du flux affiché : la source de texte est le flux, pas la
      // copie serveur (vide tant que la génération court).
      const isLive = message.role === 'assistant'
        && liveStream !== null
        && liveStream.conversationId === activeId
        && liveStream.messageId === message.id;
      if (isLive) {
        message.text = liveStream.text;
        // Sources reçues pendant le flux (trames « links », rattachées aux
        // étapes) : dédoublonnées par URL pour le bloc repliable, l'étape
        // affichant déjà ses propres liens.
        const live = [];
        const seenUrls = new Set();
        for (const step of liveStream.steps) {
          for (const link of Array.isArray(step.links) ? step.links : []) {
            if (seenUrls.has(link.url)) continue;
            seenUrls.add(link.url);
            live.push(link);
          }
        }
        if (live.length > 0) message.sources = live;
      }
      const row = document.createElement('div');
      row.className = `chat-message chat-message-${message.role}${enterClassFor(raw)}`;
      const avatar = document.createElement('span');
      avatar.className = 'chat-avatar';
      avatar.textContent = message.role === 'user' ? 'toi' : 'IA';
      const wrap = document.createElement('div');
      wrap.className = 'chat-bubble-wrap';
      const bubble = document.createElement('div');
      bubble.className = `chat-bubble chat-bubble-${message.role}` + (message.status === 'error' ? ' chat-bubble-error' : '');
      if (message.role === 'assistant') {
        // Réponse LLM : markdown rendu en HTML échappé (renderMarkdown n'injecte
        // que des balises sûres après échappement complet du texte). Pendant le
        // flux, l'accusé de réception « génération lente » (frame notice) est
        // affiché en tête de la bulle, avant le premier token.
        bubble.innerHTML = isLive ? liveBubbleHtml() : (message.text ? logic.renderMarkdown(message.text) : '');
      } else {
        // Message utilisateur : texte brut uniquement, jamais d'HTML.
        bubble.textContent = message.text;
      }
      wrap.append(bubble);
      if (isLive) liveBubble = bubble;
      if (message.role === 'assistant' && (message.status === 'pending' || message.status === 'running')) {
        // Barre de progression + ETA pendant le flux SSE (liveStream), sinon
        // simple indicateur « typing » (polling de secours).
        if (isLive) {
          const progress = document.createElement('div');
          progress.className = 'chat-progress';
          const elapsed = liveStream.startedAt ? (Date.now() - liveStream.startedAt) / 1000 : undefined;
          const steps = Array.isArray(liveStream.steps) ? liveStream.steps : [];
          if (steps.length > 0) {
            progress.append(buildStepsBlock(steps, elapsed));
          } else {
            const label = document.createElement('div');
            label.className = 'chat-progress-label';
            label.setAttribute('role', 'status');
            label.textContent = logic.formatProgressLabel(
              liveStream.stageMessage || 'Génération en cours…',
              liveStream.progress,
              liveStream.etaSeconds,
              elapsed,
            );
            progress.append(label);
            // Capturé pour la mise à jour en place sur les tokens suivants.
            liveProgressLabel = label;
          }
          const bar = document.createElement('div');
          bar.className = 'chat-progress-bar';
          const fill = document.createElement('span');
          fill.style.width = `${Math.max(0, Math.min(100, Number(liveStream.progress) || 0))}%`;
          bar.append(fill);
          progress.append(bar);
          wrap.append(progress);
          liveProgressFill = fill;
        }
        const typing = document.createElement('div');
        typing.className = 'chat-typing';
        typing.setAttribute('aria-label', 'Génération en cours');
        typing.append(document.createElement('span'), document.createElement('span'), document.createElement('span'));
        wrap.append(typing);
      }
      if (message.role === 'assistant' && (message.statusLabel || message.error)) {
        const status = document.createElement('div');
        status.className = 'chat-bubble-status' + (message.error ? ' chat-error-text' : '');
        status.textContent = message.error ? `${message.statusLabel} : ${message.error}` : message.statusLabel;
        wrap.append(status);
        // Réponse en erreur + dernier message de la conversation : bouton de
        // relance (le serveur régénère en flux SSE, comme un envoi). Une
        // réponse simplement arrêtée ou en attente n'est pas relançable.
        const isLast = activeConversation.messages[activeConversation.messages.length - 1] === raw;
        if (isLast && message.status === 'error' && !sending && generating === null) {
          const retry = document.createElement('button');
          retry.type = 'button';
          retry.className = 'chat-retry';
          retry.textContent = 'Réessayer';
          retry.addEventListener('click', () => retryMessage(message.id));
          wrap.append(retry);
        }
      }
      appendSourceLinks(
        wrap,
        message.role === 'assistant' ? message.sources : [],
        raw.id !== null && raw.id !== undefined ? `id-${raw.id}` : raw,
      );
      const meta = document.createElement('div');
      meta.className = 'chat-meta';
      if (message.role === 'assistant') {
        const badge = document.createElement('span');
        badge.className = 'chat-mode-badge';
        badge.textContent = message.modeLabel;
        meta.append(badge);
        const payloadBlock = buildPayloadBlock(message);
        if (payloadBlock !== null) meta.append(payloadBlock);
      }
      const time = document.createElement('span');
      time.textContent = logic.formatTime(message.createdAt);
      meta.append(time);
      // Copie du texte brut disponible sur les deux rôles, y compris pendant
      // le flux (le texte affiché vient de liveStream).
      meta.append(buildCopyButton(message));
      wrap.append(meta);
      row.append(avatar, wrap);
      messagesEl.append(row);
    }
    mountGameCard();
    if (focused !== null) focused.focus({ preventScroll: true });
    if (follow) followLive({ force: true });
    else syncJumpButton();
  }

  /**
   * Contenu HTML de la bulle en cours de flux : la notice « génération lente »
   * (non persistée, reçue en frame `notice` juste après `created`) en tête,
   * puis le markdown du texte déjà reçu. La notice disparaît avec le
   * placeholder quand la réponse finale est rendue depuis l'état serveur.
   */
  function liveBubbleHtml() {
    const notice = liveStream && liveStream.notice
      ? `<p class="chat-notice">${logic.escapeHtml(liveStream.notice)}</p>`
      : '';
    return notice + (liveStream.text ? logic.renderMarkdown(liveStream.text) : '');
  }

  /**
   * Met à jour le flux affiché en place (texte + progression) au lieu de
   * reconstruire la conversation à chaque token. Retourne false si le bloc
   * attendu n'est pas celui du flux : le rendu complet est alors nécessaire.
   */
  function updateStreamingFrame() {
    if (liveStream === null) return false;
    if (liveBubble === null) return false;
    liveBubble.innerHTML = liveBubbleHtml();
    if (liveProgressLabel !== null) {
      const elapsed = liveStream.startedAt ? (Date.now() - liveStream.startedAt) / 1000 : undefined;
      liveProgressLabel.textContent = logic.formatProgressLabel(
        liveStream.stageMessage || 'Génération en cours…',
        liveStream.progress,
        liveStream.etaSeconds,
        elapsed,
      );
    }
    if (liveProgressFill !== null) {
      liveProgressFill.style.width = `${Math.max(0, Math.min(100, Number(liveStream.progress) || 0))}%`;
    }
    // Le texte vient de grandir : on recolle le fil dessus si l'utilisateur le
    // suit. Aucune mesure de distance ici, sinon un bloc plus haut que le seuil
    // arrêterait définitivement le suivi.
    followLive();
    return true;
  }

  function renderActive() {
    if (!activeConversation) {
      titleEl.textContent = 'Aucune conversation sélectionnée';
      archiveButton.hidden = true;
      deleteButton.hidden = true;
      renderMessages();
      return;
    }
    titleEl.textContent = activeConversation.title;
    archiveButton.hidden = false;
    const archiveLabel = logic.archiveToggleLabel(activeConversation.archived);
    archiveButton.querySelector('[data-chat-archive-label]').textContent = archiveLabel;
    archiveButton.setAttribute('aria-label', archiveLabel);
    deleteButton.hidden = false;
    renderMessages();
    renderSidebar();
  }

  function schedulePolling() {
    stopPolling();
    if (!activeConversation || !Array.isArray(activeConversation.messages) || activeConversation.messages.length === 0) return;
    const last = activeConversation.messages[activeConversation.messages.length - 1];
    if (last.role !== 'assistant') return;
    if (logic.shouldStopPolling(last.status)) {
      // Message d'erreur « Connexion interrompue » = génération arrêtée par l'utilisateur.
      const interrupted = last.status === 'error' && typeof last.error === 'string' && last.error.startsWith('Connexion interrompue');
      setStatus(interrupted ? 'Génération arrêtée.' : (last.status === 'error' ? 'La génération a échoué.' : ''));
      return;
    }
    pollFailures = 0;
    setStatus('Génération en cours…');
    pollTimer = setTimeout(pollActive, logic.nextPollDelay(last.status));
  }

  async function pollActive() {
    pollTimer = null;
    if (activeId === null) return;
    try {
      const response = await api(`/api/chat/conversations/${activeId}`);
      if (!response.ok) return;
      pollFailures = 0;
      activeConversation = response.data;
      renderActive();
      schedulePolling();
      // Rafraîchit l'usage pro à chaque cycle de polling (réponse terminée comprise).
      loadQuota().catch(() => {});
    } catch {
      // Réseau indisponible : repli avec backoff (3 s, 6 s, 12 s, 24 s, 30 s
      // au maximum) au lieu d'une boucle à intervalle fixe.
      if (!activeConversation) return;
      pollFailures += 1;
      pollTimer = setTimeout(pollActive, Math.min(30000, logic.POLL_DELAY_MS * 2 ** (pollFailures - 1)));
    }
  }

  async function loadQuota() {
    const response = await api('/api/chat/quota');
    if (!response.ok) return;
    quotaEl.textContent = logic.formatQuota(response.data);
  }

  async function loadConversations() {
    const [active, archived] = await Promise.all([
      api('/api/chat/conversations'),
      api('/api/chat/conversations?archived=1'),
    ]);
    if (!active.ok || !archived.ok) {
      sidebarStatus.textContent = 'Impossible de charger les conversations.';
      return;
    }
    conversations = [...(active.data.conversations || []), ...(archived.data.conversations || [])];
    renderSidebar();
  }

  async function loadPriorityEngines() {
    const response = await api('/api/chat/priority-engines');
    if (!response.ok) return;
    priorityInput.value = (response.data.engines || []).join(', ');
  }

  function selectTab(archived) {
    showArchived = archived;
    for (const button of tabButtons) {
      const isActiveTab = (button.dataset.chatTab === 'archived') === archived;
      button.classList.toggle('active', isActiveTab);
      button.setAttribute('aria-selected', String(isActiveTab));
    }
    renderSidebar();
  }

  /* ---------- Suggestions de conversations similaires (pré-envoi) ---------- */

  function hideSimilar() {
    if (similarTimer !== null) {
      clearTimeout(similarTimer);
      similarTimer = null;
    }
    similarSeq++;
    similarEl.replaceChildren();
    similarEl.hidden = true;
  }

  /** Recherche (debounce) les conversations proches du brouillon courant. */
  function scheduleSimilar() {
    if (similarTimer !== null) clearTimeout(similarTimer);
    if (!logic.hasSignificantWord(input.value)) {
      hideSimilar();
      return;
    }
    similarTimer = setTimeout(runSimilar, SIMILAR_DEBOUNCE_MS);
  }

  async function runSimilar() {
    similarTimer = null;
    if (sending) return;
    const content = input.value;
    const seq = ++similarSeq;
    try {
      const response = await api('/api/chat/similar-conversations', 'POST', {
        content,
        excludeConversationId: activeId,
      });
      if (seq !== similarSeq) return;
      if (response.ok) renderSimilar(response.data.conversations || []);
    } catch {
      // Best effort : une suggestion ratée ne doit jamais gêner la saisie.
    }
  }

  function renderSimilar(list) {
    similarEl.replaceChildren();
    if (!Array.isArray(list) || list.length === 0) {
      similarEl.hidden = true;
      return;
    }
    const hint = document.createElement('p');
    hint.className = 'chat-similar-hint';
    hint.textContent = 'Conversations similaires — peut-être déjà répondues :';
    similarEl.append(hint);
    for (const similar of list) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'chat-similar-item';
      const title = document.createElement('span');
      title.className = 'chat-similar-title';
      title.textContent = similar.title;
      const date = document.createElement('small');
      date.textContent = logic.formatRelativeDate(similar.updatedAt);
      button.append(title, date);
      button.addEventListener('click', async () => {
        input.value = '';
        updateCounter();
        hideSimilar();
        await selectConversation(similar.id).catch(() => {});
        input.focus();
      });
      similarEl.append(button);
    }
    similarEl.hidden = false;
  }

  /**
   * Détache le flux SSE en cours sans annuler la génération : le worker
   * Messenger continue, la conversation reste marquée « en cours » et le flux
   * sera ré-attaché au retour (attachRunningStream). Utilisé à la bascule de
   * conversation — laisser le flux ouvert faisait rendre l'ancienne
   * génération dans la conversation affichée (clignotement, points perdus).
   */
  function detachStream() {
    if (activeAbort !== null) {
      activeAbort.abort();
      activeAbort = null;
    }
    liveStream = null;
    streamingConversationId = null;
    liveBubble = null;
    liveProgressLabel = null;
    liveProgressFill = null;
    sending = false;
    syncSendMode();
  }

  async function selectConversation(id) {
    stopPolling();
    const seq = ++selectSeq;
    const response = await api(`/api/chat/conversations/${id}`);
    // Réponse obsolète (clics rapides) : la sélection la plus récente gagne.
    if (seq !== selectSeq) return;
    if (!response.ok) {
      setStatus('Conversation introuvable.');
      return;
    }
    // On quitte la conversation propriétaire du flux : détachement explicite.
    // La génération continue en arrière-plan (worker) : on le signale.
    let leftGeneratingStream = false;
    if (streamingConversationId !== null && streamingConversationId !== id) {
      detachStream();
      leftGeneratingStream = true;
    }
    // Nouvelle conversation affichée : on repart du bas du fil. Un simple
    // rafraîchissement de la même conversation (fin de génération) ne doit pas
    // ramener de force celui qui relit plus haut.
    if (activeId !== id) followStream = true;
    activeId = id;
    // Réanime l'apparition des bulles à chaque changement de conversation.
    animatedMessageKeys = new Set();
    activeConversation = response.data;
    // Sélection depuis le tiroir mobile : on le referme.
    if (mobileQuery.matches) setSidebarOpen(false);
    setStatus(leftGeneratingStream
      ? 'La réponse continue de se générer en arrière-plan ; vous recevrez une notification à la fin.'
      : '');
    renderActive();
    schedulePolling();
    // Génération en cours sur cette conversation (changement de conversation,
    // rechargement de page, flux interrompu) : reprise du flux en direct via
    // le relais SSE, sauf détachement volontaire (Stop). Le polling reste en
    // repli si le ré-attachement échoue.
    const runningId = logic.pendingAssistantId(activeConversation);
    const blocked = detachRequested;
    detachRequested = false;
    if (logic.shouldAttachStream({ activeId, runningId, streamingConversationId, detachRequested: blocked, sending })) {
      // Pas d'await : le flux dure toute la génération, la sélection doit être
      // rendue tout de suite.
      attachRunningStream(runningId).catch(() => {});
    }
    // La conversation exclue de la recherche vient de changer : on réévalue.
    scheduleSimilar();
  }

  for (const button of tabButtons) {
    button.addEventListener('click', () => selectTab(button.dataset.chatTab === 'archived'));
  }

  archiveButton.addEventListener('click', async () => {
    if (!activeConversation) return;
    const target = !activeConversation.archived;
    try {
      const response = await api(`/api/chat/conversations/${activeConversation.id}/archive`, 'PATCH', logic.buildArchivePayload(target));
      if (!response.ok) {
        setStatus(response.data.error || 'Archivage impossible.');
        return;
      }
      activeConversation = response.data;
      await loadConversations();
      renderActive();
      setStatus(target ? 'Conversation archivée.' : 'Conversation désarchivée.');
    } catch (error) {
      setStatus(error.message);
    }
  });

  /**
   * Crée une conversation et la sélectionne. Retourne son id, ou null en cas
   * d'échec. Le drapeau `creating` évite de spammer des conversations si on
   * clique plusieurs fois pendant la requête.
   */
  async function createConversation() {
    if (creating) return null;
    creating = true;
    newButton.disabled = true;
    try {
      const response = await api('/api/chat/conversations', 'POST', {});
      if (!response.ok) {
        setStatus(response.data.error || 'Création impossible.');
        return null;
      }
      await loadConversations();
      await selectConversation(response.data.id);

      return response.data.id;
    } catch (error) {
      setStatus(error.message);

      return null;
    } finally {
      creating = false;
      newButton.disabled = false;
    }
  }

  /**
   * Sélection initiale au chargement : la conversation active la plus récente,
   * ou une conversation créée à la volée s'il n'y en a aucune (pour que le
   * premier clic sur « Envoyer » fonctionne immédiatement).
   */
  async function ensureInitialSelection() {
    if (activeId !== null) return;
    const initial = logic.pickInitialConversation(conversations);
    if (initial) {
      await selectConversation(initial.id);
      return;
    }
    await createConversation();
  }

  deleteButton.addEventListener('click', async () => {
    if (!activeConversation) return;
    if (!window.confirm(`Supprimer définitivement « ${activeConversation.title} » et tous ses messages ?`)) return;
    const deletedId = activeConversation.id;
    try {
      const response = await api(`/api/chat/conversations/${deletedId}`, 'DELETE');
      if (!response.ok) {
        setStatus(response.data.error || 'Suppression impossible.');
        return;
      }
      activeId = null;
      activeConversation = null;
      await loadConversations();
      renderActive();
      setStatus('Conversation supprimée.');
      // Sélectionne la plus récente restante (ou en crée une s'il n'y en a plus).
      await ensureInitialSelection();
    } catch (error) {
      setStatus(error.message);
    }
  });

  newButton.addEventListener('click', async () => {
    setStatus('');
    await createConversation();
  });

  prioritySave.addEventListener('click', async () => {
    const engines = priorityInput.value
      .split(',')
      .map((e) => e.trim().toLowerCase())
      .filter((e) => e !== '');
    try {
      const response = await api('/api/chat/priority-engines', 'PUT', { engines });
      if (!response.ok) {
        priorityStatus.textContent = response.data.error || 'Enregistrement impossible.';
        return;
      }
      priorityInput.value = (response.data.engines || []).join(', ');
      priorityStatus.textContent = 'Sources prioritaires enregistrées.';
    } catch (error) {
      priorityStatus.textContent = error.message;
    }
  });

  /**
   * Lit un flux SSE de génération jusqu'à l'événement done (une frame error
   * lève immédiatement). Lève aussi si le flux s'interrompt avant la fin.
   *
   * @param {Response} response réponse SSE du serveur
   * @param {(frame: {event: string, data: object}) => Promise<void>|void} onFrame
   */
  async function consumeSse(response, onFrame) {
    if (!response.body) throw new Error('Le navigateur ne permet pas de lire le flux SSE.');
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    let completed = false;
    /** Traite les frames complètes du tampon et retourne l'état terminé. */
    const drain = async (final) => {
      const parsed = logic.parseSseBuffer(buffer);
      buffer = final ? '' : parsed.rest;
      for (const frame of parsed.frames) {
        if (frame.event === 'error') {
          throw new Error(frame.data.message || 'Erreur pendant la génération.');
        }
        if (frame.event === 'done' || frame.event === 'stopped') {
          completed = true;
        }
        await onFrame(frame);
      }
    };
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      await drain(false);
    }
    // Dernier caractère multi-octets éventuellement en attente.
    buffer += decoder.decode();
    await drain(true);
    if (!completed) {
      throw new Error("Le flux s'est interrompu avant la fin de la génération.");
    }
  }

  /**
   * Gestionnaire commun des frames SSE (envoi, relance, ré-attachement) :
   * `target` est le message affichant le texte en direct (bulle temporaire
   * ou message réel). `guardedConversationId` fixe la conversation
   * propriétaire du flux : toute frame reçue après un changement de
   * conversation (flux détaché, réponse obsolète) est ignorée sans rendu.
   * `guardedMessageId` ajoute la garde sur le message pour le ré-attachement.
   */
  function makeStreamHandler(target, guardedConversationId, guardedMessageId) {
    return async (frame) => {
      if (!logic.isLiveStreamFrame(liveStream, guardedConversationId, guardedMessageId)) return;
      if (frame.event === 'created') {
        liveStream.messageId = frame.data.messageId ?? liveStream.messageId;
        trackGeneration(guardedConversationId, liveStream.messageId);
        if (target && target.id == null) {
          target.id = frame.data.messageId;
          // Le message temporaire reçoit son id : pas de seconde animation.
          animatedMessageKeys.add(`id-${frame.data.messageId}`);
          // Migration de l'état des sources dépliées : la clé de rendu passe de
          // l'objet temporaire à « id-<id> » au moment où l'id arrive.
          if (expandedSources.has(target)) {
            expandedSources.delete(target);
            expandedSources.add(`id-${frame.data.messageId}`);
          }
        }
      } else if (frame.event === 'notice') {
        // Accusé de réception « génération lente » : affiché en tête de la
        // bulle en cours, une seule fois (le ré-attachement rejoue la frame
        // depuis le curseur 0, sans doublon).
        if (!liveStream.notice) {
          liveStream.notice = String(frame.data.message || '');
          renderActive();
        }
      } else if (frame.event === 'stage') {
        // Nouvelle étape : la précédente reste affichée et passe « terminé ».
        liveStream.steps = logic.appendStageStep(liveStream.steps, frame.data.message);
        liveStream.stageMessage = frame.data.message || 'Traitement…';
        applyStreamProgress(frame.data.progress, frame.data.eta_seconds, true);
        renderActive();
      } else if (frame.event === 'links') {
        // Liens consultés dès la sortie de SearXNG : rattachés à l'étape en cours.
        liveStream.steps = logic.appendStepLinks(liveStream.steps, frame.data.links);
        renderActive();
      } else if (frame.event === 'token') {
        liveStream.text += frame.data.text || '';
        if (target) target.content = liveStream.text;
        applyStreamProgress(frame.data.progress, frame.data.eta_seconds);
        if (liveStream.steps.length === 0) {
          // Première étape implicite : le bloc de progression n'existe pas
          // encore, il faut un rendu structurel.
          liveStream.steps = logic.appendStageStep(liveStream.steps, 'Génération de la réponse…');
          renderActive();
        } else if (!updateStreamingFrame()) {
          renderActive();
        }
      } else if (frame.event === 'waiting') {
        const retry = Number(frame.data.retry_seconds);
        const message = Number.isFinite(retry) && retry > 0
          ? `${frame.data.message || 'Modèle indisponible, requête en attente…'} Nouvelle tentative dans ~${Math.round(retry)} s.`
          : (frame.data.message || 'Modèle indisponible, requête en attente…');
        liveStream.steps = logic.appendStageStep(liveStream.steps, message);
        liveStream.stageMessage = message;
        liveStream.progress = 2;
        liveStream.etaSeconds = null;
        renderActive();
      } else if (frame.event === 'stopped') {
        // Payload joint à la trame : rattaché au message assistant affiché pour
        // que le libellé apparaisse immédiatement, sans rechargement.
        attachFramePayload(frame);
        // Génération annulée (bouton Stop) : le worker conserve le texte
        // partiel, le rechargement affiche l'état réel du message.
        liveStream = null;
        streamingConversationId = null;
        clearGeneration();
        if (activeId === guardedConversationId) await selectConversation(activeId);
        setStatus('Génération arrêtée.');
      } else if (frame.event === 'done') {
        attachFramePayload(frame);
        liveStream = null;
        streamingConversationId = null;
        clearGeneration();
        if (activeId === guardedConversationId) await selectConversation(activeId);
        setStatus('');
      }
    };
  }

  /**
   * Ré-attachement SSE à une génération en cours : changement de conversation,
   * rechargement de page ou flux interrompu. Le bus rejoue tous les événements
   * depuis le début du message : la bulle retrouve le texte déjà généré puis
   * suit la fin en direct, au lieu du polling qui n'affiche rien avant la fin.
   * Échec silencieux : le polling de secours reprend le relais.
   */
  async function attachRunningStream(messageId) {
    const conversationId = activeId;
    if (conversationId === null || !Number.isInteger(messageId)) return;
    stopPolling();
    const controller = new AbortController();
    activeAbort = controller;
    streamingConversationId = conversationId;
    followStream = true;
    liveStream = { conversationId, messageId, text: '', stageMessage: 'Reconnexion au flux…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
    trackGeneration(conversationId, messageId);
    renderActive();
    try {
      const response = await fetch(`/api/chat/conversations/${conversationId}/messages/${messageId}/stream`, {
        headers: { Accept: 'text/event-stream' },
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal,
      });
      if (!response.ok) throw new Error('attach-failed');
      // Cible du rendu en direct : le message réel de la conversation
      // sélectionnée (déjà affiché, contenu vide tant que la génération court).
      const target = (activeConversation && activeConversation.messages || []).find((m) => m.id === messageId) || null;
      await consumeSse(response, makeStreamHandler(target, conversationId, messageId));
    } catch (error) {
      if (liveStream !== null && liveStream.conversationId === conversationId && liveStream.messageId === messageId) {
        liveStream = null;
        streamingConversationId = null;
        renderActive();
      }
      // Détachement volontaire (bascule de conversation ou Stop) : rien à
      // signaler, la génération continue côté worker.
      if (error && error.name === 'AbortError') return;
      // Frame « error » : la génération a échoué côté serveur, on rafraîchit
      // pour afficher l'état réel du message.
      if (error && error.message && error.message !== 'attach-failed' && activeId === conversationId) {
        clearGeneration();
        setStatus(error.message);
        await selectConversation(activeId).catch(() => {});
        return;
      }
      if (error && error.message === 'attach-failed') {
        clearGeneration();
      }
      if (activeId === conversationId) schedulePolling();
    } finally {
      if (activeAbort === controller) activeAbort = null;
    }
  }

  /**
   * Envoie le message via l'endpoint SSE /messages/stream et met à jour la bulle
   * assistant en direct : barre de progression + ETA (events stage/token), puis
   * rechargement propre de la conversation à la fin (event done).
   * En cas d'échec avant le premier événement, retombe sur l'affichage serveur.
   */
  async function streamMessage(payload, controller) {
    const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
    if (!sessionResponse.ok) throw new Error('Session indisponible.');
    const session = await sessionResponse.json();
    if (!session.authenticated) throw new Error('Reconnectez-vous pour utiliser le chat.');

    const conversationId = activeId;
    if (conversationId === null) throw new Error('Aucune conversation sélectionnée.');
    // Messages locaux temporaires pour un rendu immédiat (remplacés au done).
    const now = new Date().toISOString();
    const tempUser = { id: null, role: 'user', content: payload.content, mode: payload.mode, level: payload.level, status: 'done', error: '', sources: [], createdAt: now };
    const tempAssistant = { id: null, role: 'assistant', content: '', mode: payload.mode, level: payload.level, status: 'running', error: '', sources: [], createdAt: now };
    activeConversation.messages.push(tempUser, tempAssistant);
    streamingConversationId = conversationId;
    followStream = true;
    liveStream = { conversationId, messageId: null, text: '', stageMessage: 'Envoi…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
    renderActive();
    setStatus('Génération en cours…');

    let response;
    try {
      const headers = {
        'X-CSRF-Token': session.csrfToken,
        'Content-Type': 'application/json',
        'Accept': 'text/event-stream',
      };
      const installation = pushInstallation();
      if (installation) headers['X-Push-Installation'] = installation;
      response = await fetch(`/api/chat/conversations/${conversationId}/messages/stream`, {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        cache: 'no-store',
        body: JSON.stringify(payload),
        signal: controller.signal,
      });
    } catch (error) {
      liveStream = null;
      streamingConversationId = null;
      if (error && error.name === 'AbortError') return;
      restoreComposer(payload.content);
      if (activeId === conversationId) await selectConversation(conversationId).catch(() => {});
      throw error;
    }
    if (!response.ok) {
      const data = await response.json().catch(() => ({}));
      liveStream = null;
      streamingConversationId = null;
      if (activeId === conversationId) await selectConversation(conversationId).catch(() => {});
      if (response.status === 409) {
        restoreComposer(payload.content);
        setStatus(logic.interpret409(data));
        return;
      }
      restoreComposer(payload.content);
      setStatus(data.error || 'Envoi impossible.');
      return;
    }

    // Le serveur a accepté le message : le brouillon est consommé tout de
    // suite (et non à la fin de la génération, qui dure des minutes).
    clearComposer();

    try {
      await consumeSse(response, makeStreamHandler(tempAssistant, conversationId));
    } catch (error) {
      liveStream = null;
      streamingConversationId = null;
      // Détachement volontaire (bascule de conversation) : la génération
      // continue côté worker, rien à signaler.
      if (error && error.name === 'AbortError') return;
      // Recharge l'état réel (message en erreur ou encore en cours côté
      // serveur : schedulePolling relance alors le polling de secours).
      clearGeneration();
      if (activeId === conversationId) await selectConversation(conversationId).catch(() => {});
      throw error;
    }
  }

  /**
   * Relance la génération du dernier message assistant en erreur (bouton
   * « Réessayer ») : même flux SSE qu'un envoi, sans recréer de messages —
   * le message existant est réinitialisé puis régénéré côté serveur.
   */
  async function retryMessage(messageId) {
    if (sending || generating !== null || activeId === null) return;
    const conversationId = activeId;
    sending = true;
    const controller = new AbortController();
    activeAbort = controller;
    setStatus('Relance…');
    const target = (activeConversation && activeConversation.messages || []).find((m) => m.id === messageId);
    if (target) {
      target.status = 'running';
      target.content = '';
      target.error = '';
    }
    streamingConversationId = conversationId;
    followStream = true;
    liveStream = { conversationId, messageId, text: '', stageMessage: 'Relance…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
    trackGeneration(conversationId, messageId);
    renderActive();
    try {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour utiliser le chat.');
      const retryHeaders = { 'X-CSRF-Token': session.csrfToken, 'Accept': 'text/event-stream' };
      const installation = pushInstallation();
      if (installation) retryHeaders['X-Push-Installation'] = installation;
      const response = await fetch(`/api/chat/conversations/${conversationId}/messages/${messageId}/retry`, {
        method: 'POST',
        headers: retryHeaders,
        credentials: 'same-origin',
        cache: 'no-store',
        signal: controller.signal,
      });
      if (!response.ok) {
        const data = await response.json().catch(() => ({}));
        throw new Error(data.error || 'Relance impossible.');
      }
      await consumeSse(response, makeStreamHandler(target, conversationId, messageId));
    } catch (error) {
      liveStream = null;
      streamingConversationId = null;
      clearGeneration();
      // Détachement volontaire (bascule de conversation) : la génération
      // continue côté worker.
      if (error && error.name === 'AbortError') return;
      // Recharge l'état réel du message : après un Stop le message reste en
      // cours côté serveur (génération asynchrone), le polling prend le relais.
      if (activeId === conversationId) await selectConversation(conversationId).catch(() => {});
      setStatus(error.message);
    } finally {
      if (activeAbort === controller) activeAbort = null;
      sending = false;
      syncSendMode();
      input.focus();
    }
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    // Génération en cours (le verrou est par utilisateur côté serveur, le
    // bouton rond est donc Stop même sur une autre conversation) : annulation
    // réelle côté serveur (statut stopped) visant la conversation propriétaire
    // du message, pas celle qui est affichée. Le flux SSE reste ouvert : le
    // worker détecte l'annulation en moins d'une seconde (sonde interrogée
    // pendant chaque lecture réseau du middleware, y compris les appels non
    // streamés de planification et d'évaluation), persiste le texte partiel et
    // publie « stopped » — le rechargement affiche l'état final cohérent.
    if (sending || generating !== null) {
      if (stopRequested) return;
      const target = logic.stopTarget(generating);
      if (target !== null) {
        stopRequested = true;
        setStatus('Arrêt de la génération…');
        api(`/api/chat/conversations/${target.conversationId}/messages/${target.messageId}/stop`, 'POST')
          .then(async (result) => {
            if (!result.ok && result.status !== 409) setStatus(result.data.error || 'Arrêt impossible.');
            // Flux détaché : aucun « stopped » ne viendra, on rafraîchit l'état
            // affiché (statut + texte partiel conservé côté worker).
            if (streamingConversationId === null && activeId !== null) {
              await selectConversation(activeId).catch(() => {});
            }
          })
          .catch(() => {});
      } else if (activeAbort !== null) {
        // Arrêt demandé avant même l'événement « created » : repli sur le
        // détachement, la génération se terminera d'elle-même.
        detachRequested = true;
        activeAbort.abort();
      }
      return;
    }
    const selection = currentModeSelection();
    let payload;
    try {
      payload = logic.buildMessagesPayload(input.value, selection);
    } catch (error) {
      setStatus(error.message);
      return;
    }
    sending = true;
    stopRequested = false;
    setSendMode(true);
    // La carte de jeu apparaît dès la saisie du message, sans attendre le
    // premier événement du flux.
    syncGameOffer();
    const controller = new AbortController();
    activeAbort = controller;
    setStatus('Envoi…');
    try {
      // Aucune conversation sélectionnée (ex. 1er envoi avant le chargement) :
      // on en crée une à la volée au lieu de ne rien faire.
      if (activeId === null) {
        const created = await createConversation();
        if (created === null) return;
      }
      await streamMessage(payload, controller);
      if (globalThis.localStorage) localStorage.setItem(MODE_STORAGE_KEY, selection);
    } catch (error) {
      setStatus(error.message);
    } finally {
      if (activeAbort === controller) activeAbort = null;
      sending = false;
      syncSendMode();
      input.focus();
    }
  });

  form.addEventListener('input', (event) => {
    if (event.target === input) {
      updateCounter();
      input.style.height = 'auto';
      input.style.height = `${Math.min(input.scrollHeight, 160)}px`;
      scheduleSimilar();
    }
    if (event.target && event.target.name === 'chat-mode') {
      if (globalThis.localStorage) localStorage.setItem(MODE_STORAGE_KEY, currentModeSelection());
      updateModeTrigger();
      setModeMenuOpen(false);
    }
  });

  /* ---------- Envoi au clavier ---------- */

  /**
   * Entrée envoie, Maj+Entrée insère un saut de ligne (comportement attendu
   * d'un composeur). Pas d'interception au clavier tactile : Entrée y insère
   * un retour à la ligne.
   */
  input.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter') return;
    if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey || event.isComposing) return;
    if (mobileQuery.matches) return;
    event.preventDefault();
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.dispatchEvent(new Event('submit', { cancelable: true }));
    }
  });

  /* ---------- Retour sur la page : hauteur et flux ---------- */

  /**
   * Reprise après un pull-to-refresh (pageshow restauré depuis le bfcache),
   * un retour d'onglet ou le retour du réseau : la hauteur inline est
   * recalculée (une valeur périmée laissait une bande de fond en haut et un
   * composeur inaccessible) et le flux SSE de la conversation affichée est
   * ré-attaché si une génération tourne.
   */
  function resumeAfterIdle() {
    syncVisualViewport();
    if (activeId === null || activeConversation === null) return;
    if (streamingConversationId === activeId) return;
    const runningId = logic.pendingAssistantId(activeConversation);
    if (logic.shouldAttachStream({ activeId, runningId, streamingConversationId, detachRequested, sending })) {
      attachRunningStream(runningId).catch(() => {});
      return;
    }
    // Aucune génération connue : on resynchronise l'état de la conversation
    // affichée (une génération a pu démarrer ou se terminer pendant l'absence).
    if (generating === null && !detachRequested) selectConversation(activeId).catch(() => {});
  }

  window.addEventListener('pageshow', resumeAfterIdle);
  window.addEventListener('online', resumeAfterIdle);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') resumeAfterIdle();
  });

  // Arrêt propre du polling et des suggestions si l'utilisateur quitte la page.
  window.addEventListener('pagehide', () => {
    stopPolling();
    hideSimilar();
  });

  restoreModeSelection();
  updateModeTrigger();
  updateCounter();
  syncGameToggle();
  syncVisualViewport();
  loadConversations().then(ensureInitialSelection).catch(() => {});
  loadQuota().catch(() => {});
  loadPriorityEngines().catch(() => {});
}
