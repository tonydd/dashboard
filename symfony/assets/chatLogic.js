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
  const LEVELS = ['fast', 'standard', 'deep'];
  const LEVEL_LABELS = { fast: 'Rapide', standard: 'Standard', deep: 'Avancé', pro: 'Pro' };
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
    const mode = msg.mode || 'local';
    const level = LEVELS.includes(msg.level) ? msg.level : 'standard';
    return {
      id: msg.id,
      role: msg.role,
      text: typeof msg.content === 'string' ? msg.content : '',
      mode,
      level,
      modeLabel: mode === 'pro' ? LEVEL_LABELS.pro : LEVEL_LABELS[level],
      status: msg.status || 'done',
      error: typeof msg.error === 'string' ? msg.error : '',
      statusLabel: labels[msg.status] || '',
      sources: Array.isArray(msg.sources) ? msg.sources : [],
      createdAt: msg.createdAt || '',
    };
  }

  /**
   * Interprète la valeur du sélecteur de mode (« local:fast », « local:standard",
   * « local:deep », « pro » ou « local » historique) en { mode, level } pour l'API.
   */
  function parseModeSelection(value) {
    if (value === 'pro') {
      return { mode: 'pro', level: 'standard' };
    }
    const [mode, level] = String(value || 'local').split(':');
    return {
      mode: MODES.includes(mode) ? mode : 'local',
      level: LEVELS.includes(level) ? level : 'standard',
    };
  }

  /** Date relative en français (« il y a 5 min », « hier », « 03/12 »). */
  function formatRelativeDate(iso, now) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    const reference = now instanceof Date ? now : new Date();
    const diffSec = Math.max(0, Math.floor((reference.getTime() - date.getTime()) / 1000));
    if (diffSec < 60) return 'à l’instant';
    const diffMin = Math.floor(diffSec / 60);
    if (diffMin < 60) return `il y a ${diffMin} min`;
    const diffH = Math.floor(diffMin / 60);
    if (diffH < 24 && date.getDate() === reference.getDate()) return `il y a ${diffH} h`;
    const yesterday = new Date(reference);
    yesterday.setDate(reference.getDate() - 1);
    if (date.getDate() === yesterday.getDate() && date.getMonth() === yesterday.getMonth()) return 'hier';
    return date.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit' });
  }

  /** Heure courte (HH:MM) pour le meta des messages. */
  function formatTime(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return '';
    return date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
  }

  /** Trie les conversations par updatedAt décroissant. */
  function sortConversations(list) {
    return [...(Array.isArray(list) ? list : [])].sort(
      (a, b) => String(b.updatedAt || '').localeCompare(String(a.updatedAt || '')),
    );
  }

  /**
   * Construit le payload POST /messages après validation.
   * `selection` est la valeur du sélecteur (« local:deep », « pro », …).
   * Lève une Error avec message en français si invalide.
   */
  function buildMessagesPayload(content, selection) {
    const trimmed = typeof content === 'string' ? content : '';
    const length = [...trimmed].length;
    if (length < 1) {
      throw new Error('Le message ne peut pas être vide.');
    }
    if (length > MAX_CONTENT_LENGTH) {
      throw new Error(`Le message dépasse ${MAX_CONTENT_LENGTH} caractères.`);
    }
    const { mode, level } = parseModeSelection(selection);
    return { content: trimmed, mode, level };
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
    MODES,
    LEVELS,
    LEVEL_LABELS,
    nextPollDelay,
    shouldStopPolling,
    hasPendingAssistant,
    formatMessage,
    parseModeSelection,
    formatRelativeDate,
    formatTime,
    sortConversations,
    buildMessagesPayload,
    interpret409,
    formatQuota,
    filterConversations,
    archiveToggleLabel,
    buildArchivePayload,
  };
});
