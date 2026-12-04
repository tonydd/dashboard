import './styles/chat.css';
import './chatLogic.cjs';

const logic = globalThis.ChatLogic;
const chatPage = document.querySelector('[data-chat-page]');

if (chatPage) {
  const conversationList = chatPage.querySelector('[data-chat-conversation-list]');
  const sidebarStatus = chatPage.querySelector('[data-chat-sidebar-status]');
  const newButton = chatPage.querySelector('[data-chat-new]');
  const tabButtons = [...chatPage.querySelectorAll('[data-chat-tab]')];
  const archiveButton = chatPage.querySelector('[data-chat-archive]');
  const titleEl = chatPage.querySelector('[data-chat-title]');
  const messagesEl = chatPage.querySelector('[data-chat-messages]');
  const statusEl = chatPage.querySelector('[data-chat-status]');
  const form = chatPage.querySelector('[data-chat-form]');
  const input = form.querySelector('[data-chat-input]');
  const modeSelect = form.querySelector('[data-chat-mode]');
  const sendButton = form.querySelector('[data-chat-send]');
  const quotaEl = chatPage.querySelector('[data-chat-quota]');

  let conversations = [];
  let activeId = null;
  let activeConversation = null;
  let pollTimer = null;
  let sending = false;
  let showArchived = false;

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

  function stopPolling() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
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
      button.textContent = conversation.title;
      button.addEventListener('click', () => selectConversation(conversation.id));
      item.append(button);
      if (activeConversation && activeConversation.id === conversation.id && logic.hasPendingAssistant(activeConversation)) {
        const badge = document.createElement('span');
        badge.className = 'chat-badge-en-cours';
        badge.textContent = 'en cours';
        item.append(badge);
      }
      conversationList.append(item);
    }
  }

  function renderMessages() {
    messagesEl.replaceChildren();
    if (!activeConversation || !Array.isArray(activeConversation.messages)) return;
    for (const raw of activeConversation.messages) {
      const message = logic.formatMessage(raw);
      const bubble = document.createElement('div');
      bubble.className = `chat-bubble chat-bubble-${message.role}`;
      const body = document.createElement('div');
      // Contenu LLM : textContent uniquement, jamais d'innerHTML.
      body.textContent = message.text;
      bubble.append(body);
      if (message.role === 'assistant' && (message.statusLabel || message.error)) {
        const meta = document.createElement('div');
        meta.className = 'chat-bubble-status';
        meta.textContent = message.error ? `${message.statusLabel} : ${message.error}` : message.statusLabel;
        bubble.append(meta);
      }
      messagesEl.append(bubble);
    }
    messagesEl.scrollTop = messagesEl.scrollHeight;
  }

  function renderActive() {
    if (!activeConversation) {
      titleEl.textContent = 'Aucune conversation sélectionnée';
      archiveButton.hidden = true;
      messagesEl.replaceChildren();
      return;
    }
    titleEl.textContent = activeConversation.title;
    archiveButton.hidden = false;
    archiveButton.textContent = logic.archiveToggleLabel(activeConversation.archived);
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
      setStatus(last.status === 'error' ? 'La génération a échoué.' : '');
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

  function selectTab(archived) {
    showArchived = archived;
    for (const button of tabButtons) {
      const isActiveTab = (button.dataset.chatTab === 'archived') === archived;
      button.classList.toggle('active', isActiveTab);
      button.setAttribute('aria-selected', String(isActiveTab));
    }
    renderSidebar();
  }

  async function selectConversation(id) {
    stopPolling();
    const response = await api(`/api/chat/conversations/${id}`);
    if (!response.ok) {
      setStatus('Conversation introuvable.');
      return;
    }
    activeId = id;
    activeConversation = response.data;
    setStatus('');
    renderActive();
    schedulePolling();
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

  newButton.addEventListener('click', async () => {
    setStatus('');
    try {
      const response = await api('/api/chat/conversations', 'POST', {});
      if (!response.ok) {
        setStatus(response.data.error || 'Création impossible.');
        return;
      }
      await loadConversations();
      await selectConversation(response.data.id);
    } catch (error) {
      setStatus(error.message);
    }
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (sending || activeId === null) return;
    let payload;
    try {
      payload = logic.buildMessagesPayload(input.value, modeSelect.value);
    } catch (error) {
      setStatus(error.message);
      return;
    }
    sending = true;
    sendButton.disabled = true;
    setStatus('Envoi…');
    try {
      const response = await api(`/api/chat/conversations/${activeId}/messages`, 'POST', payload);
      if (response.status === 409) {
        setStatus(logic.interpret409(response.data));
        await selectConversation(activeId);
        return;
      }
      if (!response.ok) {
        setStatus(response.data.error || 'Envoi impossible.');
        return;
      }
      input.value = '';
      setStatus('');
      await selectConversation(activeId);
    } catch (error) {
      setStatus(error.message);
    } finally {
      sending = false;
      sendButton.disabled = false;
      input.focus();
    }
  });

  // Arrêt propre du polling si l'utilisateur quitte la page.
  window.addEventListener('pagehide', stopPolling);

  loadConversations();
  loadQuota();
}
