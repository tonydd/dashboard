import './styles/chat.css';
import './chatLogic.js';

const logic = globalThis.ChatLogic;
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
  const menuButton = chatPage.querySelector('[data-chat-menu]');
  const scrimEl = chatPage.querySelector('[data-chat-scrim]');
  const modePicker = form.querySelector('[data-chat-mode-picker]');
  const modeTrigger = form.querySelector('[data-chat-mode-trigger]');
  const modeMenu = form.querySelector('[data-chat-mode-menu]');
  const modeTriggerIcon = form.querySelector('[data-chat-mode-icon]');

  const MODE_STORAGE_KEY = 'minichat-mode';
  const SIMILAR_DEBOUNCE_MS = 400;

  let conversations = [];
  let activeId = null;
  let activeConversation = null;
  let pollTimer = null;
  let sending = false;
  let creating = false;
  let showArchived = false;
  // Flux SSE en cours : { messageId, text, stageMessage, steps, progress, etaSeconds, startedAt }
  // ou null. steps est le journal des étapes (une ligne par étape, la précédente
  // marquée « terminé »), stageMessage le libellé de repli tant qu'aucune étape
  // n'est arrivée, startedAt sert au temps écoulé quand l'ETA est inconnue.
  let liveStream = null;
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
   * CSS reprend la main.
   */
  function syncVisualViewport() {
    if (!mobileQuery.matches || !globalThis.visualViewport) {
      chatPage.style.height = '';
      return;
    }
    chatPage.style.height = `${globalThis.visualViewport.height}px`;
    if (document.activeElement === input) {
      messagesEl.scrollTop = messagesEl.scrollHeight;
    }
  }

  if (globalThis.visualViewport) {
    globalThis.visualViewport.addEventListener('resize', syncVisualViewport);
  }

  const SEND_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M3.4 20.4 21.9 12 3.4 3.6l-.01 6.53L15 12 3.39 13.87z"/></svg>';
  const STOP_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2" fill="currentColor"/></svg>';

  /** Bascule le bouton rond entre Envoyer (repos) et Stop (génération en cours). */
  function setSendMode(stop) {
    sendButton.innerHTML = stop ? STOP_ICON : SEND_ICON;
    sendButton.classList.toggle('chat-send-stop', stop);
    sendButton.setAttribute('aria-label', stop ? 'Arrêter la génération' : 'Envoyer');
    sendButton.title = stop ? 'Arrêter la génération' : 'Envoyer';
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
    return checked ? checked.value : 'local:standard';
  }

  function restoreModeSelection() {
    const saved = globalThis.localStorage ? localStorage.getItem(MODE_STORAGE_KEY) : null;
    if (!saved) return;
    const radio = form.querySelector(`input[name="chat-mode"][value="${saved}"]`);
    if (radio) radio.checked = true;
  }

  /* ---------- Sélecteur de mode : picto + menu déroulant ---------- */

  const MODE_ICONS = {
    'local:standard': '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M10 2a8 8 0 1 0 4.9 14.32l5.39 5.39 1.42-1.42-5.39-5.39A8 8 0 0 0 10 2zm0 2a6 6 0 1 1 0 12 6 6 0 0 1 0-12z"/></svg>',
    'local:deep': '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M9 21h6a1 1 0 0 0 0-2H9a1 1 0 0 0 0 2zm3-19a7 7 0 0 0-4.1 12.7c.7.6 1.1 1.5 1.1 2.3v1h6v-1c0-.8.4-1.7 1.1-2.3A7 7 0 0 0 12 2z"/></svg>',
    'local:research': '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="12" cy="12" r="6.5" fill="none" stroke="currentColor" stroke-width="2"/><circle cx="12" cy="12" r="1.6" fill="currentColor"/><path stroke="currentColor" stroke-width="2" d="M12 1.2v3.4M12 19.4v3.4M1.2 12h3.4M19.4 12h3.4"/></svg>',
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
    modeTriggerIcon.innerHTML = MODE_ICONS[selection] || MODE_ICONS['local:standard'];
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
    const length = [...input.value].length;
    counterEl.textContent = length > 0 ? `${length}/${logic.MAX_CONTENT_LENGTH}` : '';
  }

  function renderSidebar() {
    conversationList.replaceChildren();
    const visible = logic.sortConversations(logic.filterConversations(conversations, showArchived));
    if (visible.length === 0) {
      sidebarStatus.textContent = showArchived
        ? 'Aucune conversation archivée.'
        : 'Aucune conversation active pour le moment.';
      return;
    }
    sidebarStatus.textContent = '';
    for (const conversation of visible) {
      const item = document.createElement('li');
      item.className = 'chat-conversation-item' + (conversation.id === activeId ? ' active' : '');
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
      if (activeConversation && activeConversation.id === conversation.id && logic.hasPendingAssistant(activeConversation)) {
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

  function appendSourceLinks(wrap, sources) {
    if (!sources || sources.length === 0) return;
    const list = document.createElement('div');
    list.className = 'chat-sources';
    for (const source of sources) {
      const link = document.createElement('a');
      link.href = source.url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      // Libellé textuel uniquement : jamais d'HTML injecté.
      link.textContent = `[${source.id}] ${source.title}`;
      list.append(link);
    }
    wrap.append(list);
  }

  /**
   * Progression monotone + ETA lissée : la barre ne recule jamais, l'ETA est
   * moyennée. Au changement d'étape (reset), la nouvelle estimation du serveur
   * est reprise telle quelle : lisser par-dessus fausserait la valeur.
   */
  function applyStreamProgress(progress, etaSeconds, resetEta = false) {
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

  function renderMessages() {
    messagesEl.replaceChildren();
    if (!activeConversation || !Array.isArray(activeConversation.messages) || activeConversation.messages.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'chat-empty';
      empty.textContent = 'Posez votre question : une recherche web est effectuée, puis une réponse synthétisée avec ses sources.';
      messagesEl.append(empty);
      return;
    }
    for (const raw of activeConversation.messages) {
      const message = logic.formatMessage(raw);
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
        // que des balises sûres après échappement complet du texte).
        bubble.innerHTML = message.text ? logic.renderMarkdown(message.text) : '';
      } else {
        // Message utilisateur : texte brut uniquement, jamais d'HTML.
        bubble.textContent = message.text;
      }
      wrap.append(bubble);
      if (message.role === 'assistant' && (message.status === 'pending' || message.status === 'running')) {
        // Barre de progression + ETA pendant le flux SSE (liveStream), sinon
        // simple indicateur « typing » (polling de secours).
        const isLive = liveStream !== null && liveStream.messageId === message.id;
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
          }
          const bar = document.createElement('div');
          bar.className = 'chat-progress-bar';
          const fill = document.createElement('span');
          fill.style.width = `${Math.max(0, Math.min(100, Number(liveStream.progress) || 0))}%`;
          bar.append(fill);
          progress.append(bar);
          wrap.append(progress);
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
        // Réponse en erreur + dernier message de la conversation : bouton
        // de relance (le serveur régénère en flux SSE, comme un envoi).
        const isLast = activeConversation.messages[activeConversation.messages.length - 1] === raw;
        if (isLast && !sending) {
          const retry = document.createElement('button');
          retry.type = 'button';
          retry.className = 'chat-retry';
          retry.textContent = 'Réessayer';
          retry.addEventListener('click', () => retryMessage(message.id));
          wrap.append(retry);
        }
      }
      appendSourceLinks(wrap, message.role === 'assistant' ? message.sources : []);
      const meta = document.createElement('div');
      meta.className = 'chat-meta';
      if (message.role === 'assistant') {
        const badge = document.createElement('span');
        badge.className = 'chat-mode-badge';
        badge.textContent = message.modeLabel;
        meta.append(badge);
      }
      const time = document.createElement('span');
      time.textContent = logic.formatTime(message.createdAt);
      meta.append(time);
      wrap.append(meta);
      row.append(avatar, wrap);
      messagesEl.append(row);
    }
    messagesEl.scrollTop = messagesEl.scrollHeight;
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
    const delay = logic.nextPollDelay(last.status);
    if (delay <= 0) {
      // Message d'erreur « Connexion interrompue » = génération arrêtée par l'utilisateur.
      const interrupted = last.status === 'error' && typeof last.error === 'string' && last.error.startsWith('Connexion interrompue');
      setStatus(interrupted ? 'Génération arrêtée.' : (last.status === 'error' ? 'La génération a échoué.' : ''));
      return;
    }
    setStatus('Génération en cours…');
    pollTimer = setTimeout(pollActive, delay);
  }

  async function pollActive() {
    pollTimer = null;
    if (activeId === null) return;
    try {
      const response = await api(`/api/chat/conversations/${activeId}`);
      if (!response.ok) return;
      activeConversation = response.data;
      renderActive();
      schedulePolling();
      // Rafraîchit l'usage pro à chaque cycle de polling (réponse terminée comprise).
      loadQuota();
    } catch {
      // Réseau indisponible : on retente au prochain cycle.
      if (activeConversation) schedulePolling();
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

  async function selectConversation(id) {
    stopPolling();
    const response = await api(`/api/chat/conversations/${id}`);
    if (!response.ok) {
      setStatus('Conversation introuvable.');
      return;
    }
    activeId = id;
    // Réanime l'apparition des bulles à chaque changement de conversation.
    animatedMessageKeys = new Set();
    activeConversation = response.data;
    // Sélection depuis le tiroir mobile : on le referme.
    if (mobileQuery.matches) setSidebarOpen(false);
    setStatus('');
    renderActive();
    schedulePolling();
    // Génération en cours sur cette conversation (changement de conversation,
    // rechargement de page, flux interrompu) : reprise du flux en direct via
    // le relais SSE, sauf détachement volontaire (Stop). Le polling reste en
    // repli si le ré-attachement échoue.
    const runningId = logic.pendingAssistantId(activeConversation);
    const blocked = detachRequested;
    detachRequested = false;
    if (!blocked && !sending && liveStream === null && runningId !== null) {
      attachRunningStream(runningId);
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
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      const parsed = logic.parseSseBuffer(buffer);
      buffer = parsed.rest;
      for (const frame of parsed.frames) {
        if (frame.event === 'error') {
          throw new Error(frame.data.message || 'Erreur pendant la génération.');
        }
        if (frame.event === 'done' || frame.event === 'stopped') {
          completed = true;
        }
        await onFrame(frame);
      }
    }
    if (!completed) {
      throw new Error("Le flux s'est interrompu avant la fin de la génération.");
    }
  }

  /**
   * Gestionnaire commun des frames SSE (envoi, relance, ré-attachement) :
   * `target` est le message affichant le texte en direct (bulle temporaire
   * ou message réel). Pour le ré-attachement (target réel déjà affiché et
   * possiblement remplacé par une autre sélection), les frames d'un stream
   * obsolète sont ignorées.
   */
  function makeStreamHandler(target, guardedMessageId) {
    return async (frame) => {
      if (guardedMessageId !== undefined && (liveStream === null || liveStream.messageId !== guardedMessageId)) {
        return;
      }
      if (frame.event === 'created') {
        liveStream.messageId = frame.data.messageId ?? liveStream.messageId;
        if (target && target.id == null) {
          target.id = frame.data.messageId;
          // Le message temporaire reçoit son id : pas de seconde animation.
          animatedMessageKeys.add(`id-${frame.data.messageId}`);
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
          liveStream.steps = logic.appendStageStep(liveStream.steps, 'Génération de la réponse…');
        }
        renderActive();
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
        // Génération annulée (bouton Stop) : le worker conserve le texte
        // partiel, le rechargement affiche l'état réel du message.
        liveStream = null;
        await selectConversation(activeId);
        setStatus('Génération arrêtée.');
      } else if (frame.event === 'done') {
        liveStream = null;
        await selectConversation(activeId);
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
    stopPolling();
    liveStream = { messageId, text: '', stageMessage: 'Reconnexion au flux…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
    renderActive();
    try {
      const response = await fetch(`/api/chat/conversations/${conversationId}/messages/${messageId}/stream`, {
        headers: { Accept: 'text/event-stream' },
        credentials: 'same-origin',
        cache: 'no-store',
      });
      if (!response.ok) throw new Error('attach-failed');
      // Cible du rendu en direct : le message réel de la conversation
      // sélectionnée (déjà affiché, contenu vide tant que la génération court).
      const target = (activeConversation && activeConversation.messages || []).find((m) => m.id === messageId) || null;
      await consumeSse(response, makeStreamHandler(target, messageId));
    } catch (error) {
      const wasLiveStream = liveStream !== null && liveStream.messageId === messageId;
      if (wasLiveStream) {
        liveStream = null;
        renderActive();
      }
      if (error && error.name === 'AbortError') return;
      // Frame « error » : la génération a échoué côté serveur, on rafraîchit
      // pour afficher l'état réel du message.
      if (error && error.message && error.message !== 'attach-failed' && activeId !== null) {
        setStatus(error.message);
        await selectConversation(activeId).catch(() => {});
        return;
      }
      if (activeId === conversationId) schedulePolling();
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

    // Messages locaux temporaires pour un rendu immédiat (remplacés au done).
    const now = new Date().toISOString();
    const tempUser = { id: null, role: 'user', content: payload.content, mode: payload.mode, level: payload.level, status: 'done', error: '', sources: [], createdAt: now };
    const tempAssistant = { id: null, role: 'assistant', content: '', mode: payload.mode, level: payload.level, status: 'running', error: '', sources: [], createdAt: now };
    activeConversation.messages.push(tempUser, tempAssistant);
    liveStream = { messageId: null, text: '', stageMessage: 'Envoi…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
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
      response = await fetch(`/api/chat/conversations/${activeId}/messages/stream`, {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        cache: 'no-store',
        body: JSON.stringify(payload),
        signal: controller.signal,
      });
    } catch (error) {
      liveStream = null;
      await selectConversation(activeId);
      throw error;
    }
    if (!response.ok) {
      const data = await response.json().catch(() => ({}));
      liveStream = null;
      await selectConversation(activeId);
      if (response.status === 409) {
        setStatus(logic.interpret409(data));
        return;
      }
      setStatus(data.error || 'Envoi impossible.');
      return;
    }

    try {
      await consumeSse(response, makeStreamHandler(tempAssistant));
    } catch (error) {
      liveStream = null;
      // Recharge l'état réel (message en erreur ou encore en cours côté serveur :
      // schedulePolling relance alors le polling de secours). Stop = détachement
      // volontaire : le ré-attachement automatique ne doit pas reprendre le flux.
      if (error && error.name === 'AbortError') detachRequested = true;
      if (activeId !== null) await selectConversation(activeId).catch(() => {});
      throw error;
    }
  }

  /**
   * Relance la génération du dernier message assistant en erreur (bouton
   * « Réessayer ») : même flux SSE qu'un envoi, sans recréer de messages —
   * le message existant est réinitialisé puis régénéré côté serveur.
   */
  async function retryMessage(messageId) {
    if (sending || activeId === null) return;
    sending = true;
    stopRequested = false;
    setSendMode(true);
    const controller = new AbortController();
    activeAbort = controller;
    setStatus('Relance…');
    const target = (activeConversation && activeConversation.messages || []).find((m) => m.id === messageId);
    if (target) {
      target.status = 'running';
      target.content = '';
      target.error = '';
    }
    liveStream = { messageId, text: '', stageMessage: 'Relance…', steps: [], progress: 2, etaSeconds: null, startedAt: Date.now() };
    renderActive();
    try {
      const sessionResponse = await fetch('/api/session', { credentials: 'same-origin', cache: 'no-store' });
      if (!sessionResponse.ok) throw new Error('Session indisponible.');
      const session = await sessionResponse.json();
      if (!session.authenticated) throw new Error('Reconnectez-vous pour utiliser le chat.');
      const retryHeaders = { 'X-CSRF-Token': session.csrfToken, 'Accept': 'text/event-stream' };
      const installation = pushInstallation();
      if (installation) retryHeaders['X-Push-Installation'] = installation;
      const response = await fetch(`/api/chat/conversations/${activeId}/messages/${messageId}/retry`, {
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
      await consumeSse(response, makeStreamHandler(target, messageId));
    } catch (error) {
      liveStream = null;
      // Recharge l'état réel du message : après un Stop le message reste en
      // cours côté serveur (génération asynchrone), le polling prend le relais.
      if (error && error.name === 'AbortError') detachRequested = true;
      if (activeId !== null) await selectConversation(activeId).catch(() => {});
      if (error && error.name === 'AbortError') {
        setStatus('Génération détachée : elle continue en arrière-plan.');
      } else {
        setStatus(error.message);
      }
    } finally {
      sending = false;
      activeAbort = null;
      setSendMode(false);
      input.focus();
    }
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    // Génération en cours : le bouton Envoyer est devenu Stop → annulation
    // réelle côté serveur (statut stopped). Le flux SSE reste ouvert : le
    // worker détecte l'annulation à son prochain point d'émission, persiste
    // le texte partiel et publie « stopped » — le rechargement affiche
    // l'état final cohérent (statut + texte partiel), verrou libéré.
    if (sending) {
      if (stopRequested) return;
      const messageId = liveStream && liveStream.messageId;
      if (messageId != null && activeId !== null) {
        stopRequested = true;
        setStatus('Arrêt de la génération…');
        api(`/api/chat/conversations/${activeId}/messages/${messageId}/stop`, 'POST')
          .then((result) => {
            if (!result.ok && result.status !== 409) setStatus(result.data.error || 'Arrêt impossible.');
          })
          .catch(() => {});
      } else if (activeAbort !== null) {
        // Arrêt demandé avant même l'événement « created » : repli sur le
        // détachement, la génération se terminera d'elle-même.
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
      input.value = '';
      updateCounter();
      hideSimilar();
      if (globalThis.localStorage) localStorage.setItem(MODE_STORAGE_KEY, selection);
    } catch (error) {
      if (error && error.name === 'AbortError') {
        setStatus('Génération détachée : elle continue en arrière-plan.');
      } else {
        setStatus(error.message);
      }
    } finally {
      sending = false;
      activeAbort = null;
      setSendMode(false);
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

  // Arrêt propre du polling et des suggestions si l'utilisateur quitte la page.
  window.addEventListener('pagehide', () => {
    stopPolling();
    hideSimilar();
  });

  restoreModeSelection();
  updateModeTrigger();
  updateCounter();
  loadConversations().then(ensureInitialSelection).catch(() => {});
  loadQuota();
  loadPriorityEngines();
}
