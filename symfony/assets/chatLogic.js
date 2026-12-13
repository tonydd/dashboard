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
  const LEVELS = ['local', 'assistant'];
  /** Valeurs du sélecteur de mode (radios `chat-mode`), partagées avec l'admin. */
  const SELECTIONS = ['local', 'local:assistant', 'pro'];
  const LEVEL_LABELS = { local: 'Local', assistant: 'Assistant', pro: 'Pro' };
  /** Libellés des niveaux historiques (standard/deep/research fusionnés) : gardés pour l'affichage des anciens messages. */
  const LEGACY_LEVEL_LABELS = { standard: 'Recherche', deep: 'Réflexion', research: 'Investigation' };
  const STATUTS_EN_COURS = ['pending', 'running', 'waiting'];

  /** Délai avant le prochain polling selon le statut du dernier message assistant. */
  function nextPollDelay(status) {
    return STATUTS_EN_COURS.includes(status) ? POLL_DELAY_MS : 0;
  }

  /** true quand le polling doit s'arrêter (réponse terminée ou en erreur). */
  function shouldStopPolling(status) {
    return !STATUTS_EN_COURS.includes(status);
  }

  /** Id du dernier message assistant en cours de génération, ou null. */
  function pendingAssistantId(conversation) {
    if (!conversation || !Array.isArray(conversation.messages)) return null;
    const found = [...conversation.messages]
      .reverse()
      .find((m) => m.role === 'assistant' && STATUTS_EN_COURS.includes(m.status));
    return found && Number.isInteger(found.id) ? found.id : null;
  }

  /** true si la conversation a un message assistant en attente de génération. */
  function hasPendingAssistant(conversation) {
    if (!conversation || !Array.isArray(conversation.messages)) return false;
    return conversation.messages.some(
      (m) => m.role === 'assistant' && STATUTS_EN_COURS.includes(m.status),
    );
  }

  /**
   * true si une frame SSE appartient bien au flux affiché : garde unique des
   * handlers de flux. `messageId` omis tant que l'id du message n'est pas connu
   * (phase d'envoi, avant l'événement « created »).
   */
  function isLiveStreamFrame(liveStream, conversationId, messageId) {
    if (!liveStream) return false;
    if (liveStream.conversationId !== conversationId) return false;
    return messageId === undefined || messageId === null || liveStream.messageId === messageId;
  }

  /**
   * true quand la sélection doit (ré)attacher le flux SSE de la conversation :
   * une génération tourne, on n'est pas déjà attaché à cette conversation,
   * aucune requête de flux n'est en cours et aucun détachement volontaire
   * n'est en attente (Stop). `sending` évite de ré-attacher juste après un
   * événement terminal, pendant que le flux d'origine se termine encore.
   */
  function shouldAttachStream({ activeId, runningId, streamingConversationId, detachRequested, sending }) {
    if (activeId === null || activeId === undefined) return false;
    if (runningId === null || runningId === undefined) return false;
    if (detachRequested || sending) return false;
    return streamingConversationId !== activeId;
  }

  /**
   * Cible du bouton Stop : la génération connue en cours (conversation +
   * message), indépendamment de la conversation affichée. Null tant que
   * l'identifiant du message n'est pas connu.
   */
  function stopTarget(generating) {
    if (!generating || !Number.isInteger(generating.messageId)) return null;
    if (!Number.isInteger(generating.conversationId)) return null;
    return { conversationId: generating.conversationId, messageId: generating.messageId };
  }

  /**
   * Signature du volet des conversations : identique ⇒ rendu inchangé. Évite
   * de reconstruire la liste (clignotement, clics perdus, scroll remis à zéro)
   * à chaque token.
   */
  function sidebarSignature(list, activeId, badgeConversationId, showArchived, now) {
    const items = (Array.isArray(list) ? list : []).map((c) => [
      c.id,
      c.archived ? 1 : 0,
      c.title,
      c.updatedAt,
      c.lastMessagePreview || '',
      formatRelativeDate(c.updatedAt, now),
      c.id === badgeConversationId ? 1 : 0,
    ].join('\u0001'));
    return [showArchived ? 1 : 0, activeId, items.join('\u0002')].join('\u0003');
  }

  /**
   * Hauteur de page à appliquer depuis le viewport visuel (clavier virtuel),
   * ou null pour laisser le CSS (100dvh) piloter. Ignore les valeurs
   * transitoires : rubber-band (offsetTop > 0) et clavier fermé.
   */
  function clampPageHeight(visualViewport, innerHeight) {
    if (!visualViewport) return null;
    if (Number(visualViewport.offsetTop) > 0) return null;
    const height = Number(visualViewport.height);
    const layout = Number(innerHeight);
    if (!Number.isFinite(height) || height <= 0) return null;
    if (Number.isFinite(layout) && height >= layout) return null;
    return Math.round(height);
  }

  /**
   * true si le conteneur défilant est au bas, à `tolerance` px près. Source
   * unique de la décision « le fil suit le texte qui arrive » : une mesure de
   * distance recalculée après chaque rendu coupait le suivi dès qu'un bloc
   * dépassait le seuil.
   */
  function isNearBottom({ scrollTop, scrollHeight, clientHeight }, tolerance = 24) {
    // Mesures absentes (DOM non rendu, null) : on ne suit pas plutôt que de
    // comparer des zéros trompeurs (Number(null) vaut 0).
    if (!Number.isFinite(scrollTop) || !Number.isFinite(scrollHeight) || !Number.isFinite(clientHeight)) return false;
    const gap = Number.isFinite(tolerance) ? Math.max(0, tolerance) : 0;
    return scrollHeight - scrollTop - clientHeight <= gap;
  }

  /**
   * Défilement à appliquer pour garder le bas du message en cours à `margin` px
   * du bas du conteneur. `rowBottom` est mesuré depuis le haut visible du
   * conteneur (rect du message moins rect de la liste). Borné au défilement
   * possible : la carte de jeu placée après le message ne pousse plus la
   * réponse hors de l'écran.
   */
  function followTarget({ scrollTop, rowBottom, clientHeight, maxScroll, margin = 16 }) {
    const top = Number(scrollTop) || 0;
    const bottom = Number(rowBottom) || 0;
    const visible = Number(clientHeight) || 0;
    const max = Math.max(0, Number(maxScroll) || 0);
    const pad = Math.max(0, Number(margin) || 0);
    return Math.min(max, Math.max(0, Math.round(top + bottom - visible + pad)));
  }

  /** Normalise un message API pour le rendu (jamais de HTML, texte brut uniquement). */
  function formatMessage(msg) {
    const labels = {
      pending: 'en attente…',
      running: 'génération en cours…',
      waiting: 'modèle indisponible, en attente…',
      done: '',
      error: 'erreur',
      stopped: 'arrêtée',
    };
    const mode = msg.mode || 'local';
    // Les niveaux historiques (standard/deep/research) restent affichés avec
    // leur libellé d'origine sur les anciens messages.
    const level = LEVELS.includes(msg.level) || LEGACY_LEVEL_LABELS[msg.level] ? msg.level : 'local';
    return {
      id: msg.id,
      role: msg.role,
      text: typeof msg.content === 'string' ? msg.content : '',
      mode,
      level,
      modeLabel: mode === 'pro' ? LEVEL_LABELS.pro : LEVEL_LABELS[level] || LEGACY_LEVEL_LABELS[level] || LEVEL_LABELS.local,
      status: msg.status || 'done',
      error: typeof msg.error === 'string' ? msg.error : '',
      statusLabel: labels[msg.status] || '',
      sources: Array.isArray(msg.sources) ? msg.sources : [],
      // Corps JSON envoyés au middleware LLM pendant la génération (null si absent).
      payload: Array.isArray(msg.payload) ? msg.payload : null,
      createdAt: msg.createdAt || '',
    };
  }

  /** Texte brut à copier depuis une bulle : le markdown est conservé tel quel. */
  function buildCopyText(message) {
    const text = message && typeof message.text === 'string' ? message.text : '';
    return text.trim();
  }

  /**
   * Libellé du lien « payload » sous une réponse assistant : null si le
   * message ne porte pas de payload, sinon « payload » (1 appel) ou
   * « payload (n appels) ».
   */
  function formatPayloadLabel(payload) {
    if (!Array.isArray(payload) || payload.length === 0) return null;
    return payload.length > 1 ? `payload (${payload.length} appels)` : 'payload';
  }

  /**
   * Libellé du bouton dépliant des sources sous une réponse assistant :
   * « Sources (n) », ou null quand il n'y a rien à replier.
   */
  function sourcesLabel(count) {
    const n = Number(count);
    if (!Number.isFinite(n) || n <= 0) return null;
    return `Sources (${n})`;
  }

  /** JSON indenté du payload (rendu en textContent, jamais en HTML), null si vide. */
  function formatPayloadText(payload) {
    if (!Array.isArray(payload) || payload.length === 0) return null;
    return JSON.stringify(payload, null, 2);
  }

  /**
   * Sélection appliquée à l'ouverture du Minichat : le mode par défaut défini
   * par utilisateur (admin « Chat IA », rendu par le serveur dans
   * data-chat-default-mode) prime sur le dernier mode choisi dans ce navigateur
   * (localStorage) ; sans défaut configuré, ce dernier s'applique, sinon Local.
   */
  function initialModeSelection(serverDefault, storedSelection) {
    for (const candidate of [serverDefault, storedSelection]) {
      if (SELECTIONS.includes(candidate)) return candidate;
    }
    return 'local';
  }

  /**
   * Interprète la valeur du sélecteur de mode (« local », « local:assistant »,
   * « pro ») en { mode, level } pour l'API. Les valeurs historiques stockées
   * (local:standard, local:deep, local:research) sont normalisées vers le
   * niveau unique « local ».
   */
  function parseModeSelection(value) {
    const raw = String(value || 'local');
    if (raw === 'pro') {
      return { mode: 'pro', level: 'standard' };
    }
    const [mode, level] = raw.split(':');
    if (mode === 'pro') {
      return { mode: 'pro', level: 'standard' };
    }
    if (mode === 'local' && level === 'assistant') {
      return { mode: 'local', level: 'assistant' };
    }
    // Mode pro inconnu ou niveau historique : tout retombe sur le niveau unique local.
    return { mode: 'local', level: 'local' };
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
   * `selection` est la valeur du sélecteur (« local », « pro », …).
   * Le contenu est détouré : un message fait uniquement d'espaces est refusé
   * (le serveur, lui, ne valide que la longueur).
   * Lève une Error avec message en français si invalide.
   */
  function buildMessagesPayload(content, selection) {
    const trimmed = (typeof content === 'string' ? content : '').trim();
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

  /**
   * Conversation à sélectionner automatiquement au chargement : la plus récente
   * parmi les actives, ou null s'il n'y en a aucune (il faudra en créer une).
   */
  function pickInitialConversation(list) {
    const active = sortConversations(filterConversations(list, false));
    return active.length > 0 ? active[0] : null;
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
   * true si le texte contient au moins un mot significatif (suite de lettres
   * d'au moins 4 caractères), miroir minimal du seuil PHP d'extractSignificantWords :
   * évite d'appeler /similar-conversations pour un brouillon sans mot utile.
   */
  function hasSignificantWord(value) {
    return /[a-zàâäéèêëîïôöùûüç]{4,}/i.test(String(value == null ? '' : value).trim());
  }

  /* ---------- Rendu markdown (réponses LLM) ---------- */

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  }

  /** Markdown inline sur un texte déjà échappé : code, gras, italique, liens. */
  function inlineMarkdown(value) {
    let text = escapeHtml(value);
    text = text.replace(/`([^`]+)`/g, '<code>$1</code>');
    text = text.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    text = text.replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>');
    text = text.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, (_, label, url) => {
      const safeUrl = escapeHtml(url);
      return `<a href="${safeUrl}" target="_blank" rel="noopener noreferrer">${label}</a>`;
    });
    return text;
  }

  /** Ligne séparatrice d'un tableau GFM : cellules `:?-+:?` séparées par |. */
  function isTableSeparator(line) {
    const row = line.trim();
    if (!row.includes('|')) return false;
    const inner = row.replace(/^\|/, '').replace(/\|$/, '');
    return inner.split('|').every((cell) => /^:?-+:?$/.test(cell.trim()));
  }

  /**
   * Cellules d'une ligne de tableau : pipes de bord optionnels, cellules
   * séparées par | (un \| échappé est préservé puis dés-échappé).
   */
  function splitTableRow(line) {
    let row = line.trim();
    if (row.startsWith('|')) row = row.slice(1);
    if (row.endsWith('|')) row = row.slice(0, -1);
    return row.split(/(?<!\\)\|/).map((cell) => cell.trim().replace(/\\\|/g, '|'));
  }

  /** Cellule th/td de tableau : valeur rendue en inline-markdown (donc échappée). */
  function tableCell(tag, value, align) {
    const style = align ? ` style="text-align:${align}"` : '';
    return `<${tag}${style}>${inlineMarkdown(value || '')}</${tag}>`;
  }

  /**
   * Rendu markdown minimal et sûr (tout est échappé avant injection de HTML) :
   * titres # à ###, listes, blocs de code ```, gras/italique/code/liens inline,
   * paragraphes, hr et tableaux GFM (| cellule | + ligne séparatrice ; pendant
   * le streaming, un en-tête reçu sans sa séparatrice est rendu en paragraphe
   * puis se corrige au token suivant). Utilisé pour les réponses assistant,
   * y compris pendant le streaming (ré-appliqué à chaque token sur le texte
   * brut accumulé).
   */
  function renderMarkdown(markdown) {
    const lines = String(markdown || '').replace(/\r\n?/g, '\n').split('\n');
    const html = [];
    let paragraph = [];
    let listType = null;
    let inCode = false;
    let codeLines = [];
    function flushParagraph() {
      if (paragraph.length) {
        html.push('<p>' + paragraph.map(inlineMarkdown).join('<br>') + '</p>');
        paragraph = [];
      }
    }
    function closeList() {
      if (listType) {
        html.push(`</${listType}>`);
        listType = null;
      }
    }
    for (let i = 0; i < lines.length; i++) {
      const line = lines[i];
      if (line.trim().startsWith('```')) {
        flushParagraph();
        closeList();
        if (inCode) {
          html.push('<pre><code>' + escapeHtml(codeLines.join('\n')) + '</code></pre>');
          codeLines = [];
          inCode = false;
        } else {
          inCode = true;
        }
        continue;
      }
      if (inCode) {
        codeLines.push(line);
        continue;
      }
      const heading = line.match(/^(#{1,3})\s+(.+)$/);
      const bullet = line.match(/^\s*[-*+]\s+(.+)$/);
      const numbered = line.match(/^\s*\d+[.)]\s+(.+)$/);
      if (!line.trim()) {
        flushParagraph();
        closeList();
        continue;
      }
      // Tableau GFM : ligne d'en-tête à pipes suivie d'une ligne séparatrice.
      if (line.includes('|') && i + 1 < lines.length && isTableSeparator(lines[i + 1])) {
        flushParagraph();
        closeList();
        const headerCells = splitTableRow(line);
        const aligns = splitTableRow(lines[i + 1]).map((cell) => {
          const left = cell.startsWith(':');
          const right = cell.endsWith(':');
          return left && right ? 'center' : right ? 'right' : left ? 'left' : null;
        });
        html.push('<table><thead><tr>');
        headerCells.forEach((cell, c) => html.push(tableCell('th', cell, aligns[c])));
        html.push('</tr></thead><tbody>');
        for (i += 2; i < lines.length && lines[i].trim() && lines[i].includes('|'); i++) {
          const cells = splitTableRow(lines[i]);
          html.push('<tr>');
          for (let c = 0; c < headerCells.length; c++) html.push(tableCell('td', cells[c], aligns[c]));
          html.push('</tr>');
        }
        i--; // la boucle externe ré-augmente i vers la première ligne hors tableau
        html.push('</tbody></table>');
        continue;
      }
      if (heading) {
        flushParagraph();
        closeList();
        const level = heading[1].length;
        html.push(`<h${level}>${inlineMarkdown(heading[2])}</h${level}>`);
      } else if (/^---+\s*$/.test(line)) {
        flushParagraph();
        closeList();
        html.push('<hr>');
      } else if (bullet || numbered) {
        flushParagraph();
        const wanted = bullet ? 'ul' : 'ol';
        if (listType !== wanted) {
          closeList();
          listType = wanted;
          html.push(`<${listType}>`);
        }
        html.push('<li>' + inlineMarkdown((bullet || numbered)[1]) + '</li>');
      } else {
        closeList();
        paragraph.push(line);
      }
    }
    flushParagraph();
    closeList();
    if (inCode) html.push('<pre><code>' + escapeHtml(codeLines.join('\n')) + '</code></pre>');
    return html.join('\n');
  }

  /* ---------- Flux SSE (stream de la réponse) ---------- */

  /**
   * Découpe un buffer SSE en frames complètes (séparées par une ligne vide).
   * Retourne { frames: [{ event, data }], rest } : `rest` est le morceau
   * incomplet à concaténer au prochain chunk. Les data non-JSON sont ignorées.
   */
  function parseSseBuffer(buffer) {
    const frames = [];
    let rest = String(buffer == null ? '' : buffer);
    let idx;
    while ((idx = rest.indexOf('\n\n')) !== -1) {
      const raw = rest.slice(0, idx);
      rest = rest.slice(idx + 2);
      const eventMatch = raw.match(/^event:\s*(.+)$/m);
      const dataMatch = raw.match(/^data:\s*(.+)$/m);
      if (!dataMatch) continue;
      let data;
      try {
        data = JSON.parse(dataMatch[1]);
      } catch (_) {
        continue;
      }
      frames.push({ event: eventMatch ? eventMatch[1].trim() : 'message', data });
    }
    return { frames, rest };
  }

  /** ETA lisible en français : « ~42 s » ou « ~1 min 05 s ». */
  function formatEta(etaSeconds) {
    if (etaSeconds === null || etaSeconds === undefined || !Number.isFinite(Number(etaSeconds))) return '';
    const s = Math.max(0, Math.round(Number(etaSeconds)));
    if (s < 60) return `~${s} s`;
    const m = Math.floor(s / 60);
    const r = String(s % 60).padStart(2, '0');
    return `~${m} min ${r} s`;
  }

  /**
   * Lissage exponentiel de l'ETA : le serveur estime un débit instantané
   * bruité, l'affichage le moyenne pour éviter les sauts (null = inconnue).
   */
  function smoothEta(prev, next) {
    if (next === null || next === undefined || !Number.isFinite(Number(next))) return null;
    if (prev === null || prev === undefined || !Number.isFinite(Number(prev))) return Math.round(Number(next));
    return Math.round(Number(prev) + 0.3 * (Number(next) - Number(prev)));
  }

  /**
   * Libellé de la barre de progression : message + pourcentage, ETA lissée
   * quand elle est connue, sinon temps écoulé (les étapes de recherche peuvent
   * durer longtemps sans que la barre bouge).
   */
  function formatProgressLabel(message, progress, etaSeconds, elapsedSeconds) {
    const pct = Number.isFinite(Number(progress)) ? ` (${Math.round(Number(progress))} %)` : '';
    const eta = formatEta(etaSeconds);
    if (eta) return `${message}${pct} · reste ${eta}`;
    const elapsed = Math.round(Number(elapsedSeconds));
    return Number.isFinite(elapsed) && elapsed >= 1 ? `${message}${pct} · ${elapsed} s écoulées` : `${message}${pct}`;
  }

  /**
   * Journal d'étapes d'une génération : une ligne par étape, la précédente
   * reste affichée et marquée « terminé » quand la suivante commence.
   * Une étape = { message, done, links: [{ id, title, url }] }.
   */
  function appendStageStep(steps, message) {
    const label = String(message || '').trim() || 'Traitement…';
    const list = Array.isArray(steps) ? steps.slice() : [];
    const last = list[list.length - 1];
    // Message identique répété (même étape émise deux fois) : pas de doublon.
    if (last && !last.done && last.message === label) return list;
    if (last && !last.done) list[list.length - 1] = { ...last, done: true };
    list.push({ message: label, done: false, links: [] });
    return list;
  }

  /** Rattache les liens consultés à l'étape en cours (dédoublonnés par URL). */
  function appendStepLinks(steps, links) {
    const items = (Array.isArray(links) ? links : []).filter(
      (link) => link && typeof link.url === 'string' && link.url !== '',
    );
    const list = Array.isArray(steps) ? steps.slice() : [];
    if (items.length === 0) return list;
    if (list.length === 0) list.push({ message: 'Recherche web…', done: false, links: [] });
    const last = list[list.length - 1];
    const known = new Set((last.links || []).map((link) => link.url));
    const added = [];
    for (const item of items) {
      if (known.has(item.url)) continue;
      known.add(item.url);
      added.push(item);
    }
    list[list.length - 1] = { ...last, links: (last.links || []).concat(added) };
    return list;
  }

  /** Libellé d'une étape : « … — terminé » pour les étapes finies, sinon progression. */
  function formatStepLabel(step, progress, etaSeconds, elapsedSeconds) {
    const message = String((step && step.message) || 'Traitement…');
    if (step && step.done) return `${message.replace(/[\s.…]+$/u, '')} — terminé`;
    return formatProgressLabel(message, progress, etaSeconds, elapsedSeconds);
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
    SELECTIONS,
    LEVEL_LABELS,
    nextPollDelay,
    shouldStopPolling,
    hasPendingAssistant,
    pendingAssistantId,
    isLiveStreamFrame,
    shouldAttachStream,
    stopTarget,
    sidebarSignature,
    clampPageHeight,
    isNearBottom,
    followTarget,
    formatMessage,
    buildCopyText,
    formatPayloadLabel,
    formatPayloadText,
    sourcesLabel,
    initialModeSelection,
    parseModeSelection,
    formatRelativeDate,
    formatTime,
    sortConversations,
    buildMessagesPayload,
    interpret409,
    formatQuota,
    filterConversations,
    pickInitialConversation,
    archiveToggleLabel,
    buildArchivePayload,
    hasSignificantWord,
    escapeHtml,
    inlineMarkdown,
    renderMarkdown,
    parseSseBuffer,
    formatEta,
    smoothEta,
    formatProgressLabel,
    appendStageStep,
    appendStepLinks,
    formatStepLabel,
  };
});
