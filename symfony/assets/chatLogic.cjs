/**
 * Logique pure du chat (sans DOM) : testable en Node via require, utilisable
 * dans le navigateur via `globalThis.ChatLogic` (chargé comme module ES).
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  root.ChatLogic = api;
})(typeof self !== 'undefined' ? self : globalThis, function () {
  'use strict';

  const POLL_DELAY_MS = 3000;
  const MAX_CONTENT_LENGTH = 4000;
  const MODES = ['local', 'pro'];
  const STATUTS_EN_COURS = ['pending', 'running'];

  /** Délai avant le prochain polling selon le statut du dernier message assistant. */
  function nextPollDelay(status) {
    return STATUTS_EN_COURS.includes(status) ? POLL_DELAY_MS : 0;
  }

  /** true quand le polling doit s'arrêter (réponse terminée ou en erreur). */
  function shouldStopPolling(status) {
    return !STATUTS_EN_COURS.includes(status);
  }

  /** true si la conversation a un message assistant en attente de génération. */
  function hasPendingAssistant(conversation) {
    if (!conversation || !Array.isArray(conversation.messages)) return false;
    return conversation.messages.some(
      (m) => m.role === 'assistant' && STATUTS_EN_COURS.includes(m.status),
    );
  }

  /** Normalise un message API pour le rendu (jamais de HTML, texte brut uniquement). */
  function formatMessage(msg) {
    const labels = {
      pending: 'en attente…',
      running: 'génération en cours…',
      done: '',
      error: 'erreur',
    };
    return {
      id: msg.id,
      role: msg.role,
      text: typeof msg.content === 'string' ? msg.content : '',
      mode: msg.mode || 'local',
      status: msg.status || 'done',
      error: typeof msg.error === 'string' ? msg.error : '',
      statusLabel: labels[msg.status] || '',
      createdAt: msg.createdAt || '',
    };
  }

  /** Trie les conversations par updatedAt décroissant. */
  function sortConversations(list) {
    return [...(Array.isArray(list) ? list : [])].sort(
      (a, b) => String(b.updatedAt || '').localeCompare(String(a.updatedAt || '')),
    );
  }

  /**
   * Construit le payload POST /messages après validation.
   * Lève une Error avec message en français si invalide.
   */
  function buildMessagesPayload(content, mode) {
    const trimmed = typeof content === 'string' ? content : '';
    const length = [...trimmed].length;
    if (length < 1) {
      throw new Error('Le message ne peut pas être vide.');
    }
    if (length > MAX_CONTENT_LENGTH) {
      throw new Error(`Le message dépasse ${MAX_CONTENT_LENGTH} caractères.`);
    }
    const normalizedMode = MODES.includes(mode) ? mode : 'local';
    return { content: trimmed, mode: normalizedMode };
  }

  /** Interprète un body d'erreur 409 en message affichable. */
  function interpret409(body) {
    if (body && typeof body.error === 'string' && body.error !== '') {
      return body.error;
    }
    return 'Une génération est déjà en cours, veuillez patienter.';
  }

  /** Filtre les conversations selon l'onglet (actives ou archivées). */
  function filterConversations(list, archived) {
    return (Array.isArray(list) ? list : []).filter((c) => Boolean(c.archived) === Boolean(archived));
  }

  /** Libellé du bouton d'archivage pour une conversation. */
  function archiveToggleLabel(archived) {
    return archived ? 'Désarchiver' : 'Archiver';
  }

  /** Payload du PATCH /conversations/{id}/archive. */
  function buildArchivePayload(archived) {
    return { archived: Boolean(archived) };
  }

  /**
   * Libellé d'usage cumulé du mode pro (suivi par nos soins, pas un crédit
   * côté Mistral) : « Pro : 12 requêtes, 34 500 tokens utilisés ».
   */
  function formatQuota(quota) {
    if (!quota || typeof quota !== 'object') return '';
    const requests = Number(quota.requests) || 0;
    const tokens = (Number(quota.inputTokens) || 0) + (Number(quota.outputTokens) || 0);
    const requetes = requests <= 1 ? 'requête' : 'requêtes';
    // Groupement des milliers déterministe (indépendant de l'ICU de Node).
    const grouped = String(tokens).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return `Pro : ${requests} ${requetes}, ${grouped} tokens utilisés`;
  }

  return {
    POLL_DELAY_MS,
    MAX_CONTENT_LENGTH,
    nextPollDelay,
    shouldStopPolling,
    hasPendingAssistant,
    formatMessage,
    sortConversations,
    buildMessagesPayload,
    interpret409,
    formatQuota,
    filterConversations,
    archiveToggleLabel,
    buildArchivePayload,
  };
});
