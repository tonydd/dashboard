const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const logic = require(path.join(__dirname, '..', '..', 'assets', 'chatLogic.js'));

test('nextPollDelay et shouldStopPolling selon le statut', () => {
  assert.equal(logic.nextPollDelay('pending'), 3000);
  assert.equal(logic.nextPollDelay('running'), 3000);
  assert.equal(logic.nextPollDelay('waiting'), 3000, 'une requête en attente du modèle reste suivie par polling');
  assert.equal(logic.nextPollDelay('done'), 0);
  assert.equal(logic.nextPollDelay('error'), 0);
  assert.equal(logic.shouldStopPolling('pending'), false);
  assert.equal(logic.shouldStopPolling('running'), false);
  assert.equal(logic.shouldStopPolling('waiting'), false);
  assert.equal(logic.shouldStopPolling('done'), true);
  assert.equal(logic.shouldStopPolling('error'), true);
});

test('hasPendingAssistant détecte un message assistant en cours', () => {
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'user', status: 'done' }] }), false);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'pending' }] }), true);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'running' }] }), true);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'waiting' }] }), true);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'done' }] }), false);
  assert.equal(logic.hasPendingAssistant(null), false);
  assert.equal(logic.hasPendingAssistant({}), false);
});

test('formatMessage normalise sans jamais produire de HTML', () => {
  const msg = logic.formatMessage({
    id: 7, role: 'assistant', content: '<b>gras</b>', mode: 'local',
    status: 'running', error: null, createdAt: '2026-12-04T10:00:00+00:00',
  });
  assert.equal(msg.id, 7);
  assert.equal(msg.text, '<b>gras</b>');
  assert.equal(msg.statusLabel, 'génération en cours…');
  const done = logic.formatMessage({ id: 8, role: 'assistant', content: 'ok', status: 'done' });
  assert.equal(done.statusLabel, '');
  const err = logic.formatMessage({ id: 9, role: 'assistant', content: '', status: 'error', error: 'panne' });
  assert.equal(err.error, 'panne');
  const waiting = logic.formatMessage({ id: 10, role: 'assistant', content: '', status: 'waiting', error: 'Modèle indisponible, requête en attente, traitement automatique' });
  assert.equal(waiting.statusLabel, 'modèle indisponible, en attente…');
  assert.equal(waiting.error, 'Modèle indisponible, requête en attente, traitement automatique');
});

test('sortConversations trie par updatedAt décroissant sans muter l’entrée', () => {
  const input = [
    { id: 1, updatedAt: '2026-12-01T10:00:00+00:00' },
    { id: 2, updatedAt: '2026-12-04T10:00:00+00:00' },
    { id: 3, updatedAt: '2026-12-03T10:00:00+00:00' },
  ];
  const sorted = logic.sortConversations(input);
  assert.deepEqual(sorted.map((c) => c.id), [2, 3, 1]);
  assert.deepEqual(input.map((c) => c.id), [1, 2, 3]);
  assert.deepEqual(logic.sortConversations(null), []);
});

test('parseModeSelection interprète le sélecteur (local / local:assistant / pro)', () => {
  // Valeurs historiques (niveaux fusionnés) : normalisées vers le niveau unique local.
  assert.deepEqual(logic.parseModeSelection('local:fast'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection('local:standard'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection('local:deep'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection('local:research'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection('local:assistant'), { mode: 'local', level: 'assistant' });
  assert.deepEqual(logic.parseModeSelection('pro'), { mode: 'pro', level: 'standard' });
  // Valeurs inconnues ou anciennes (« local » seul) : repli sur le niveau unique local.
  assert.deepEqual(logic.parseModeSelection('local'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection('hack'), { mode: 'local', level: 'local' });
  assert.deepEqual(logic.parseModeSelection(null), { mode: 'local', level: 'local' });
});

test('buildMessagesPayload valide le contenu et envoie mode + level', () => {
  // Les sélections historiques sont normalisées vers le niveau unique local.
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'local:fast'), { content: 'bonjour', mode: 'local', level: 'local' });
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'local:deep'), { content: 'bonjour', mode: 'local', level: 'local' });
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'local:research'), { content: 'bonjour', mode: 'local', level: 'local' });
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'pro'), { content: 'bonjour', mode: 'pro', level: 'standard' });
  // Sélection inconnue : ramenée à local/local.
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'hack'), { content: 'bonjour', mode: 'local', level: 'local' });
  assert.throws(() => logic.buildMessagesPayload('', 'local:deep'), /vide/);
  // Le contenu est détouré : un message fait d'espaces n'est pas envoyé au LLM.
  assert.throws(() => logic.buildMessagesPayload('   ', 'local'), /vide/);
  assert.deepEqual(logic.buildMessagesPayload('  bonjour  ', 'local'), { content: 'bonjour', mode: 'local', level: 'local' });
  assert.throws(() => logic.buildMessagesPayload('x'.repeat(4001), 'local'), /4000/);
  assert.deepEqual(logic.buildMessagesPayload('x'.repeat(4000), 'local').content.length, 4000);
});

test('formatMessage expose le niveau, son libellé et les sources', () => {
  // Un ancien message « deep » garde son libellé d'origine (historique non réécrit).
  const msg = logic.formatMessage({
    id: 7, role: 'assistant', content: 'réponse', mode: 'local', level: 'deep',
    status: 'done', sources: [{ id: 1, title: 'Wikipedia', url: 'https://fr.wikipedia.org' }],
  });
  assert.equal(msg.modeLabel, 'Réflexion');
  assert.equal(msg.level, 'deep');
  assert.equal(msg.sources.length, 1);
  const pro = logic.formatMessage({ role: 'assistant', mode: 'pro', status: 'done' });
  assert.equal(pro.modeLabel, 'Pro');
  assert.equal(pro.level, 'local');
  assert.deepEqual(pro.sources, []);
  const investigation = logic.formatMessage({ role: 'assistant', mode: 'local', level: 'research', status: 'done' });
  assert.equal(investigation.modeLabel, 'Investigation');
  const local = logic.formatMessage({ role: 'assistant', mode: 'local', level: 'local', status: 'done' });
  assert.equal(local.modeLabel, 'Local');
});

test('formatRelativeDate et formatTime', () => {
  const now = new Date('2026-12-04T12:00:00+01:00');
  assert.equal(logic.formatRelativeDate('2026-12-04T11:59:30+01:00', now), 'à l’instant');
  assert.equal(logic.formatRelativeDate('2026-12-04T11:55:00+01:00', now), 'il y a 5 min');
  assert.equal(logic.formatRelativeDate('2026-12-04T09:00:00+01:00', now), 'il y a 3 h');
  assert.equal(logic.formatRelativeDate('2026-12-03T09:00:00+01:00', now), 'hier');
  assert.equal(logic.formatRelativeDate('2026-12-01T09:00:00+01:00', now), '01/12');
  assert.equal(logic.formatRelativeDate('invalide', now), '');
  assert.match(logic.formatTime('2026-12-04T09:05:00+01:00'), /^\d{2}:\d{2}$/);
  assert.equal(logic.formatTime('invalide'), '');
});

test('interpret409 retourne le message du serveur ou un repli lisible', () => {
  assert.equal(logic.interpret409({ error: 'Une réponse est déjà en cours de génération.' }),
    'Une réponse est déjà en cours de génération.');
  assert.match(logic.interpret409({}), /déjà en cours/);
  assert.match(logic.interpret409(null), /déjà en cours/);
});

test('filterConversations sépare actives et archivées', () => {
  const list = [
    { id: 1, archived: false },
    { id: 2, archived: true },
    { id: 3, archived: false },
  ];
  assert.deepEqual(logic.filterConversations(list, false).map((c) => c.id), [1, 3]);
  assert.deepEqual(logic.filterConversations(list, true).map((c) => c.id), [2]);
  assert.deepEqual(logic.filterConversations(null, false), []);
  assert.deepEqual(logic.filterConversations([], true), []);
});

test('pickInitialConversation choisit la plus récente des actives, sinon null', () => {
  const list = [
    { id: 1, archived: false, updatedAt: '2026-01-01T10:00:00Z' },
    { id: 2, archived: true, updatedAt: '2026-03-01T10:00:00Z' }, // archivée récente : ignorée
    { id: 3, archived: false, updatedAt: '2026-02-01T10:00:00Z' },
  ];
  assert.equal(logic.pickInitialConversation(list).id, 3);
  assert.equal(logic.pickInitialConversation([{ id: 9, archived: true, updatedAt: '2026-03-01T10:00:00Z' }]), null);
  assert.equal(logic.pickInitialConversation([]), null);
  assert.equal(logic.pickInitialConversation(null), null);
});

test('archiveToggleLabel et buildArchivePayload', () => {
  assert.equal(logic.archiveToggleLabel(false), 'Archiver');
  assert.equal(logic.archiveToggleLabel(true), 'Désarchiver');
  assert.deepEqual(logic.buildArchivePayload(true), { archived: true });
  assert.deepEqual(logic.buildArchivePayload(0), { archived: false });
  assert.deepEqual(logic.buildArchivePayload('oui'), { archived: true });
});

test('hasSignificantWord détecte un mot utile dans un brouillon', () => {
  assert.equal(logic.hasSignificantWord('Comment fonctionne la chaudière ?'), true);
  assert.equal(logic.hasSignificantWord('météo'), true, 'Mot accentué de 5 lettres.');
  assert.equal(logic.hasSignificantWord('Et ? Ou si !'), false, 'Aucun mot de 4+ lettres.');
  assert.equal(logic.hasSignificantWord('   '), false);
  assert.equal(logic.hasSignificantWord('abc'), false, 'Trop court.');
  assert.equal(logic.hasSignificantWord(null), false, 'Entrée invalide tolérée.');
});

test('formatQuota libelle l’usage cumulé du mode pro', () => {
  assert.equal(logic.formatQuota({ mode: 'pro', requests: 12, inputTokens: 30000, outputTokens: 4500, updatedAt: null }),
    'Pro : 12 requêtes, 34 500 tokens utilisés');
  // Singulier à 1 requête.
  assert.equal(logic.formatQuota({ requests: 1, inputTokens: 10, outputTokens: 5 }),
    'Pro : 1 requête, 15 tokens utilisés');
  // Valeurs manquantes ou objet invalide.
  assert.equal(logic.formatQuota({ requests: 0, inputTokens: 0, outputTokens: 0 }), 'Pro : 0 requête, 0 tokens utilisés');
  assert.equal(logic.formatQuota(null), '');
  assert.equal(logic.formatQuota({}), 'Pro : 0 requête, 0 tokens utilisés');
});

test('renderMarkdown produit du HTML sûr à partir de markdown', () => {
  const html = logic.renderMarkdown('# Titre\n\nDu **gras**, de l’*italique*, du `code` et un [lien](https://example.com).\n\n- un\n- deux\n\n1. premier\n2. second\n\n```\nBloc <code>\n```');
  assert.match(html, /<h1>Titre<\/h1>/);
  assert.match(html, /<strong>gras<\/strong>/);
  assert.match(html, /<em>italique<\/em>/);
  assert.match(html, /<code>code<\/code>/);
  assert.match(html, /<a href="https:\/\/example\.com" target="_blank" rel="noopener noreferrer">lien<\/a>/);
  assert.match(html, /<ul>\s*<li>un<\/li>\s*<li>deux<\/li>\s*<\/ul>/);
  assert.match(html, /<ol>\s*<li>premier<\/li>\s*<li>second<\/li>\s*<\/ol>/);
  assert.match(html, /<pre><code>Bloc &lt;code&gt;<\/code><\/pre>/);
});

test('renderMarkdown échappe tout le HTML d’entrée (pas d’injection)', () => {
  const html = logic.renderMarkdown('<script>alert(1)</script> **<b>x</b>** [c](https://a.b) <img src=x onerror=alert(1)>');
  assert.ok(!html.includes('<script>'));
  assert.ok(!html.includes('<img'));
  assert.ok(!html.includes('<b>'));
  assert.ok(html.includes('&lt;script&gt;'));
  assert.ok(html.includes('&lt;b&gt;x&lt;/b&gt;'));
  // L'URL du lien n'est pas un javascript: (le renderer ne matche que http(s)).
  assert.ok(!html.includes('javascript:'));
});

test('renderMarkdown gère les cas limites (vide, code non fermé, hr, paragraphes)', () => {
  assert.equal(logic.renderMarkdown(''), '');
  assert.equal(logic.renderMarkdown(null), '');
  assert.match(logic.renderMarkdown('```\nabc'), /<pre><code>abc<\/code><\/pre>/);
  assert.match(logic.renderMarkdown('a\n\nb'), /<p>a<\/p>\s*<p>b<\/p>/);
  assert.match(logic.renderMarkdown('---'), /<hr>/);
  assert.match(logic.renderMarkdown('ligne1\nligne2'), /<p>ligne1<br>ligne2<\/p>/);
});

test('parseSseBuffer découpe les frames complètes et garde le reste', () => {
  const buf = 'event: stage\ndata: {"progress":5}\n\nevent: token\ndata: {"text":"bo'; // frame 2 incomplète
  const { frames, rest } = logic.parseSseBuffer(buf);
  assert.equal(frames.length, 1);
  assert.deepEqual(frames[0], { event: 'stage', data: { progress: 5 } });
  assert.equal(rest, 'event: token\ndata: {"text":"bo');
  // Le reste complété au chunk suivant est parsé.
  const next = logic.parseSseBuffer(rest + 'njour"}\n\n');
  assert.equal(next.frames.length, 1);
  assert.deepEqual(next.frames[0], { event: 'token', data: { text: 'bonjour' } });
  assert.equal(next.rest, '');
});

test('parseSseBuffer ignore les frames sans data ou data non-JSON, gère \\r\\n', () => {
  const { frames, rest } = logic.parseSseBuffer('event: error\r\ndata: {"message":"ko"}\r\n\r\n: commentaire\n\nnot json\n\ndata: oops\n\n');
  assert.equal(frames.length, 1);
  assert.deepEqual(frames[0], { event: 'error', data: { message: 'ko' } });
  assert.equal(rest, '');
  // Sans ligne event : nom par défaut « message ».
  const def = logic.parseSseBuffer('data: {"a":1}\n\n');
  assert.equal(def.frames[0].event, 'message');
});

test('parseSseBuffer transmet la frame notice (accusé de génération lente)', () => {
  // Émise juste après « created », rejouée à l'identique par le ré-attachement.
  const { frames, rest } = logic.parseSseBuffer('event: notice\ndata: {"message":"La génération peut prendre plusieurs minutes."}\n\n');
  assert.deepEqual(frames, [{ event: 'notice', data: { message: 'La génération peut prendre plusieurs minutes.' } }]);
  assert.equal(rest, '');
});

test('formatEta et formatProgressLabel', () => {
  assert.equal(logic.formatEta(null), '');
  assert.equal(logic.formatEta(undefined), '');
  assert.equal(logic.formatEta(42), '~42 s');
  assert.equal(logic.formatEta(65), '~1 min 05 s');
  assert.equal(logic.formatEta(600), '~10 min 00 s');
  // Sans ETA : temps écoulé à partir d'une seconde, sinon rien.
  assert.equal(logic.formatProgressLabel('Recherche web…', 18, null), 'Recherche web… (18 %)');
  assert.equal(logic.formatProgressLabel('Recherche web…', 18, null, 0.4), 'Recherche web… (18 %)');
  assert.equal(logic.formatProgressLabel('Recherche web…', 18, null, 12), 'Recherche web… (18 %) · 12 s écoulées');
  // Avec ETA lissée : l'ETA remplace le temps écoulé.
  assert.equal(logic.formatProgressLabel('Génération…', 60, 42, 100), 'Génération… (60 %) · reste ~42 s');
});

test('appendStageStep journalise une ligne par étape et clôt la précédente', () => {
  let steps = logic.appendStageStep([], 'Planification des requêtes de recherche…');
  assert.deepEqual(steps, [{ message: 'Planification des requêtes de recherche…', done: false, links: [] }]);

  // Message identique (même étape émise deux fois) : pas de doublon.
  assert.deepEqual(logic.appendStageStep(steps, 'Planification des requêtes de recherche…'), steps);

  // Étape suivante : la précédente reste affichée, marquée terminée.
  steps = logic.appendStageStep(steps, 'Recherche web (2 requête(s))…');
  assert.equal(steps.length, 2);
  assert.equal(steps[0].done, true);
  assert.equal(steps[1].done, false);
  assert.equal(steps[1].message, 'Recherche web (2 requête(s))…');

  // Libellé vide : repli neutre plutôt qu'une ligne vide.
  assert.equal(logic.appendStageStep([], '  ')[0].message, 'Traitement…');
});

test('appendStepLinks rattache les liens consultés à l’étape en cours', () => {
  let steps = logic.appendStageStep([], 'Recherche web…');
  steps = logic.appendStepLinks(steps, [
    { id: 1, title: 'Doc A', url: 'https://a.example' },
    { id: 2, title: 'Doc B', url: 'https://b.example' },
    { id: 2, title: 'Doc B', url: 'https://b.example' },
    { id: 3, title: 'Sans URL' },
    null,
  ]);
  assert.deepEqual(steps[0].links, [
    { id: 1, title: 'Doc A', url: 'https://a.example' },
    { id: 2, title: 'Doc B', url: 'https://b.example' },
  ]);

  // Tour suivant : les liens s'ajoutent au dernier tour, sans doublon d'URL.
  steps = logic.appendStageStep(steps, 'Tour 2/4 : recherche web…');
  steps = logic.appendStepLinks(steps, [{ id: 3, title: 'Doc C', url: 'https://c.example' }]);
  assert.equal(steps[0].links.length, 2);
  assert.deepEqual(steps[1].links, [{ id: 3, title: 'Doc C', url: 'https://c.example' }]);

  // Sans étape ouverte, une ligne « Recherche web… » est créée.
  const lone = logic.appendStepLinks([], [{ id: 1, title: 'Doc A', url: 'https://a.example' }]);
  assert.equal(lone.length, 1);
  assert.equal(lone[0].message, 'Recherche web…');
  // Aucun lien exploitable : journal inchangé.
  assert.deepEqual(logic.appendStepLinks(steps, []), steps);
});

test('formatStepLabel marque les étapes terminées et garde la progression', () => {
  assert.equal(logic.formatStepLabel({ message: 'Recherche web…', done: true }), 'Recherche web — terminé');
  assert.equal(logic.formatStepLabel({ message: 'Lecture des pages.', done: true }), 'Lecture des pages — terminé');
  assert.equal(
    logic.formatStepLabel({ message: 'Génération de la réponse…', done: false }, 60, 42, 100),
    'Génération de la réponse… (60 %) · reste ~42 s',
  );
  assert.equal(logic.formatStepLabel({ message: 'Recherche web…', done: false }, 18, null, 12), 'Recherche web… (18 %) · 12 s écoulées');
});

test('smoothEta lisse exponentiellement les valeurs du serveur', () => {
  assert.equal(logic.smoothEta(null, 100), 100);
  assert.equal(logic.smoothEta(undefined, 55), 55);
  assert.equal(logic.smoothEta(100, 40), 82); // 100 + 0.3 × (40 - 100)
  assert.equal(logic.smoothEta(82, 60), 75); // 82 + 0.3 × (60 - 82)
  // ETA inconnue ou perdue → null (affichage replié sur le temps écoulé).
  assert.equal(logic.smoothEta(75, null), null);
  assert.equal(logic.smoothEta(75, 'x'), null);
});

test('pendingAssistantId donne le message assistant en cours', () => {
  assert.equal(logic.pendingAssistantId(null), null);
  assert.equal(logic.pendingAssistantId({}), null);
  assert.equal(logic.pendingAssistantId({ messages: [] }), null);
  assert.equal(
    logic.pendingAssistantId({ messages: [{ id: 3, role: 'user', status: 'done' }, { id: 4, role: 'assistant', status: 'done' }] }),
    null,
  );
  assert.equal(
    logic.pendingAssistantId({ messages: [{ id: 3, role: 'user', status: 'done' }, { id: 4, role: 'assistant', status: 'running' }] }),
    4,
  );
  assert.equal(
    logic.pendingAssistantId({ messages: [{ id: 4, role: 'assistant', status: 'waiting' }, { id: 5, role: 'user', status: 'done' }] }),
    4,
  );
  // Message temporaire sans id (envoi en cours côté client) : pas de ré-attachement.
  assert.equal(logic.pendingAssistantId({ messages: [{ id: null, role: 'assistant', status: 'pending' }] }), null);
});

test('isLiveStreamFrame garde un flux dans sa conversation', () => {
  const stream = { conversationId: 7, messageId: 42 };
  assert.equal(logic.isLiveStreamFrame(null, 7), false);
  assert.equal(logic.isLiveStreamFrame(stream, 8), false);
  assert.equal(logic.isLiveStreamFrame(stream, 7), true);
  assert.equal(logic.isLiveStreamFrame(stream, 7, 42), true);
  assert.equal(logic.isLiveStreamFrame(stream, 7, 43), false);
  // Avant l'événement « created », l'id du message n'est pas encore connu.
  const pending = { conversationId: 7, messageId: null };
  assert.equal(logic.isLiveStreamFrame(pending, 7), true);
  assert.equal(logic.isLiveStreamFrame(pending, 7, 42), false);
});

test('shouldAttachStream ne ré-attache que la conversation affichée', () => {
  const base = { activeId: 1, runningId: 9, streamingConversationId: null, detachRequested: false, sending: false };
  assert.equal(logic.shouldAttachStream(base), true);
  assert.equal(logic.shouldAttachStream({ ...base, activeId: null }), false);
  assert.equal(logic.shouldAttachStream({ ...base, runningId: null }), false);
  assert.equal(logic.shouldAttachStream({ ...base, detachRequested: true }), false);
  // Requête de flux encore en cours (fin d'un flux, événement terminal) :
  // pas de second attachement.
  assert.equal(logic.shouldAttachStream({ ...base, sending: true }), false);
  // Déjà attaché à cette conversation : pas de second flux.
  assert.equal(logic.shouldAttachStream({ ...base, streamingConversationId: 1 }), false);
  // Flux attaché ailleurs : on se ré-attache à la conversation affichée.
  assert.equal(logic.shouldAttachStream({ ...base, streamingConversationId: 2 }), true);
});

test('stopTarget vise la génération, pas la conversation affichée', () => {
  assert.equal(logic.stopTarget(null), null);
  assert.equal(logic.stopTarget({ conversationId: 3, messageId: null }), null);
  assert.equal(logic.stopTarget({ conversationId: null, messageId: 4 }), null);
  assert.deepEqual(logic.stopTarget({ conversationId: 3, messageId: 4 }), { conversationId: 3, messageId: 4 });
});

test('sidebarSignature ignore un rendu inchangé', () => {
  const list = [
    { id: 1, archived: false, title: 'A', updatedAt: '2026-01-02T10:00:00+00:00', lastMessagePreview: 'x' },
    { id: 2, archived: false, title: 'B', updatedAt: '2026-01-01T10:00:00+00:00', lastMessagePreview: null },
  ];
  const now = new Date('2026-01-02T10:05:00+00:00');
  const reference = logic.sidebarSignature(list, 1, null, false, now);
  assert.equal(logic.sidebarSignature(list, 1, null, false, now), reference);
  // Conversation active, pastille « en cours », onglet, titre, date : rendu différent.
  assert.notEqual(logic.sidebarSignature(list, 2, null, false, now), reference);
  assert.notEqual(logic.sidebarSignature(list, 1, 2, false, now), reference);
  assert.notEqual(logic.sidebarSignature(list, 1, null, true, now), reference);
  assert.notEqual(logic.sidebarSignature([{ ...list[0], title: 'A2' }, list[1]], 1, null, false, now), reference);
  assert.notEqual(logic.sidebarSignature(list, 1, null, false, new Date('2026-01-04T10:05:00+00:00')), reference);
});

test('clampPageHeight ignore les hauteurs transitoires', () => {
  assert.equal(logic.clampPageHeight(null, 800), null);
  // Clavier fermé : le CSS (100dvh) pilote.
  assert.equal(logic.clampPageHeight({ height: 800, offsetTop: 0 }, 800), null);
  // Clavier ouvert : on cale la page sur le viewport visuel.
  assert.equal(logic.clampPageHeight({ height: 520.4, offsetTop: 0 }, 800), 520);
  // Rubber-band / pull-to-refresh : valeur transitoire ignorée.
  assert.equal(logic.clampPageHeight({ height: 900, offsetTop: 40 }, 800), null);
  assert.equal(logic.clampPageHeight({ height: 0, offsetTop: 0 }, 800), null);
  assert.equal(logic.clampPageHeight({ height: 'x', offsetTop: 0 }, 800), null);
});

test('buildMessagesPayload détoure le contenu et refuse les espaces', () => {
  assert.deepEqual(logic.buildMessagesPayload('  bonjour  ', 'local:standard'), {
    content: 'bonjour',
    mode: 'local',
    level: 'local',
  });
  assert.throws(() => logic.buildMessagesPayload('   ', 'local:standard'), /vide/);
  assert.throws(() => logic.buildMessagesPayload('\n\t ', 'pro'), /vide/);
});

test('isNearBottom détecte la position au bas du conteneur défilant', () => {
  // 1000 px de contenu pour 400 px visibles : défilement maximal de 600 px.
  // Exactement au bas (1000 - 600 - 400 = 0).
  assert.equal(logic.isNearBottom({ scrollTop: 600, scrollHeight: 1000, clientHeight: 400 }), true);
  // À 24 px du bas : dans la tolérance par défaut.
  assert.equal(logic.isNearBottom({ scrollTop: 576, scrollHeight: 1000, clientHeight: 400 }), true);
  // À 25 px : au-delà de la tolérance par défaut.
  assert.equal(logic.isNearBottom({ scrollTop: 575, scrollHeight: 1000, clientHeight: 400 }), false);
  // Contenu non défilant : considéré au bas.
  assert.equal(logic.isNearBottom({ scrollTop: 0, scrollHeight: 300, clientHeight: 400 }), true);
  // Entrées absentes ou non finies : false.
  assert.equal(logic.isNearBottom({}), false);
  assert.equal(logic.isNearBottom({ scrollTop: NaN, scrollHeight: 1000, clientHeight: 400 }), false);
  assert.equal(logic.isNearBottom({ scrollTop: 0, scrollHeight: null, clientHeight: 400 }), false);
  // Tolérance explicite respectée (ici 120 px).
  assert.equal(logic.isNearBottom({ scrollTop: 480, scrollHeight: 1000, clientHeight: 400 }, 120), true);
  assert.equal(logic.isNearBottom({ scrollTop: 479, scrollHeight: 1000, clientHeight: 400 }, 120), false);
});

test('followTarget borne la cible de défilement entre 0 et maxScroll', () => {
  // Message déjà visible : aucune descente nécessaire (cible <= scrollTop).
  assert.ok(logic.followTarget({ scrollTop: 500, rowBottom: 300, clientHeight: 400, maxScroll: 2000 }) <= 500);
  // Message qui dépasse de 100 px : 500 + 100 + 16 = 616, plafonné à maxScroll.
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 500, clientHeight: 400, maxScroll: 616 }), 616);
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 500, clientHeight: 400, maxScroll: 550 }), 550);
  // maxScroll atteint : la cible ne dépasse pas le bas possible.
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 2000, clientHeight: 400, maxScroll: 800 }), 800);
  // rowBottom très petit et scrollTop 0 : jamais négatif.
  assert.equal(logic.followTarget({ scrollTop: 0, rowBottom: 0, clientHeight: 400, maxScroll: 100 }), 0);
  // Margin personnalisée : 500 + 100 + 50 = 650.
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 500, clientHeight: 400, maxScroll: 2000, margin: 50 }), 650);
  // Arrondi entier de valeurs fractionnaires.
  assert.equal(logic.followTarget({ scrollTop: 10.4, rowBottom: 390.4, clientHeight: 400, maxScroll: 2000, margin: 16 }), 17);
  // maxScroll absent ou négatif : ramené à 0.
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 500, clientHeight: 400 }), 0);
  assert.equal(logic.followTarget({ scrollTop: 500, rowBottom: 500, clientHeight: 400, maxScroll: -50 }), 0);
});

test('initialModeSelection : défaut par utilisateur, puis mémoire du navigateur, puis Local', () => {
  assert.deepEqual(logic.SELECTIONS, ['local', 'local:assistant', 'pro']);
  // Le mode par défaut réglé côté serveur prime sur le dernier mode du navigateur.
  assert.equal(logic.initialModeSelection('local:assistant', 'pro'), 'local:assistant');
  // Sans défaut configuré, le dernier choix mémorisé par ce navigateur s'applique.
  assert.equal(logic.initialModeSelection('', 'pro'), 'pro');
  // Ni défaut ni mémoire : Local.
  assert.equal(logic.initialModeSelection('', null), 'local');
  assert.equal(logic.initialModeSelection(undefined, undefined), 'local');
  // Valeurs historiques (localStorage d'une version antérieure) ramenées à Local.
  assert.equal(logic.initialModeSelection('local:deep', null), 'local');
  assert.equal(logic.initialModeSelection('local:research', 'local'), 'local');
  // Valeurs inconnues (radio absente) ignorées.
  assert.equal(logic.initialModeSelection('local:bogus', 'local:unknown'), 'local');
  assert.equal(logic.initialModeSelection('local:bogus', 'local:assistant'), 'local:assistant');
});

test('buildCopyText : message simple, markdown conservé tel quel, cas limites', () => {
  assert.equal(logic.buildCopyText({ text: 'Bonjour, comment allez-vous ?' }), 'Bonjour, comment allez-vous ?');
  // Le markdown d'une réponse assistant est copié brut (pas de rendu).
  assert.equal(logic.buildCopyText({ text: '**gras** et `code`' }), '**gras** et `code`');
  // Espaces de bord supprimés.
  assert.equal(logic.buildCopyText({ text: '  du texte  \n' }), 'du texte');
  // Cas limites : message vide, absence de texte, argument nul.
  assert.equal(logic.buildCopyText({ text: '' }), '');
  assert.equal(logic.buildCopyText({}), '');
  assert.equal(logic.buildCopyText(null), '');
});

test('formatPayloadLabel et formatPayloadText : libellé et JSON indenté du payload', () => {
  // Pas de payload : pas de libellé.
  assert.equal(logic.formatPayloadLabel(null), null);
  assert.equal(logic.formatPayloadLabel([]), null);
  assert.equal(logic.formatPayloadLabel({}), null);
  // Un appel : libellé simple.
  const one = [{ model: 'local', messages: [{ role: 'system', content: '…' }], max_tokens: 2000 }];
  assert.equal(logic.formatPayloadLabel(one), 'payload');
  assert.equal(logic.formatPayloadText(one), JSON.stringify(one, null, 2));
  // Plusieurs appels : nombre indiqué.
  assert.equal(logic.formatPayloadLabel(one.concat(one)), 'payload (2 appels)');
  // Indentation stable (JSON.stringify 2 espaces) et chaîne toujours définie.
  assert.ok(logic.formatPayloadText(one).includes('"max_tokens"'));
  assert.ok(logic.formatPayloadText(one).split('\n').length > 1);
});

test('sourcesLabel : libellé du dépliant des sources', () => {
  // Aucune source : pas de bloc affiché.
  assert.equal(logic.sourcesLabel(0), null);
  assert.equal(logic.sourcesLabel(-2), null);
  assert.equal(logic.sourcesLabel('trois'), null);
  assert.equal(logic.sourcesLabel(undefined), null);
  // Une ou plusieurs sources : libellé avec le compteur.
  assert.equal(logic.sourcesLabel(1), 'Sources (1)');
  assert.equal(logic.sourcesLabel(5), 'Sources (5)');
});
