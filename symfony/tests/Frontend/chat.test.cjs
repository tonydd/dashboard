const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const logic = require(path.join(__dirname, '..', '..', 'assets', 'chatLogic.js'));

test('nextPollDelay et shouldStopPolling selon le statut', () => {
  assert.equal(logic.nextPollDelay('pending'), 3000);
  assert.equal(logic.nextPollDelay('running'), 3000);
  assert.equal(logic.nextPollDelay('done'), 0);
  assert.equal(logic.nextPollDelay('error'), 0);
  assert.equal(logic.shouldStopPolling('pending'), false);
  assert.equal(logic.shouldStopPolling('running'), false);
  assert.equal(logic.shouldStopPolling('done'), true);
  assert.equal(logic.shouldStopPolling('error'), true);
});

test('hasPendingAssistant détecte un message assistant en cours', () => {
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'user', status: 'done' }] }), false);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'pending' }] }), true);
  assert.equal(logic.hasPendingAssistant({ messages: [{ role: 'assistant', status: 'running' }] }), true);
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

test('parseModeSelection interprète le sélecteur (local:niveau / pro)', () => {
  assert.deepEqual(logic.parseModeSelection('local:fast'), { mode: 'local', level: 'fast' });
  assert.deepEqual(logic.parseModeSelection('local:standard'), { mode: 'local', level: 'standard' });
  assert.deepEqual(logic.parseModeSelection('local:deep'), { mode: 'local', level: 'deep' });
  assert.deepEqual(logic.parseModeSelection('pro'), { mode: 'pro', level: 'standard' });
  // Valeurs inconnues ou anciennes (« local » seul) : repli standard.
  assert.deepEqual(logic.parseModeSelection('local'), { mode: 'local', level: 'standard' });
  assert.deepEqual(logic.parseModeSelection('hack'), { mode: 'local', level: 'standard' });
  assert.deepEqual(logic.parseModeSelection(null), { mode: 'local', level: 'standard' });
});

test('buildMessagesPayload valide le contenu et envoie mode + level', () => {
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'local:fast'), { content: 'bonjour', mode: 'local', level: 'fast' });
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'local:deep'), { content: 'bonjour', mode: 'local', level: 'deep' });
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'pro'), { content: 'bonjour', mode: 'pro', level: 'standard' });
  // Sélection inconnue : ramenée à local/standard.
  assert.deepEqual(logic.buildMessagesPayload('bonjour', 'hack'), { content: 'bonjour', mode: 'local', level: 'standard' });
  assert.throws(() => logic.buildMessagesPayload('', 'local:fast'), /vide/);
  // Cohérent avec l'API S1 : pas de trim, seuls les espaces comptent comme du contenu.
  assert.deepEqual(logic.buildMessagesPayload('   ', 'local'), { content: '   ', mode: 'local', level: 'standard' });
  assert.throws(() => logic.buildMessagesPayload('x'.repeat(4001), 'local'), /4000/);
  assert.deepEqual(logic.buildMessagesPayload('x'.repeat(4000), 'local').content.length, 4000);
});

test('formatMessage expose le niveau, son libellé et les sources', () => {
  const msg = logic.formatMessage({
    id: 7, role: 'assistant', content: 'réponse', mode: 'local', level: 'deep',
    status: 'done', sources: [{ id: 1, title: 'Wikipedia', url: 'https://fr.wikipedia.org' }],
  });
  assert.equal(msg.modeLabel, 'Avancé');
  assert.equal(msg.sources.length, 1);
  const pro = logic.formatMessage({ role: 'assistant', mode: 'pro', status: 'done' });
  assert.equal(pro.modeLabel, 'Pro');
  assert.equal(pro.level, 'standard');
  assert.deepEqual(pro.sources, []);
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

test('archiveToggleLabel et buildArchivePayload', () => {
  assert.equal(logic.archiveToggleLabel(false), 'Archiver');
  assert.equal(logic.archiveToggleLabel(true), 'Désarchiver');
  assert.deepEqual(logic.buildArchivePayload(true), { archived: true });
  assert.deepEqual(logic.buildArchivePayload(0), { archived: false });
  assert.deepEqual(logic.buildArchivePayload('oui'), { archived: true });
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
