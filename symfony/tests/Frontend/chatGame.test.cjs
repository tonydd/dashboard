const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const game = require(path.join(__dirname, '..', '..', 'assets', 'chatGame.js'));

/** Aléa scripté : rejoue les valeurs fournies, puis 0. */
function scripted(values) {
  let index = 0;
  return () => {
    const value = values[index % values.length];
    index++;
    return value;
  };
}

/* ---------- 2048 ---------- */

test('2048 : création avec deux tuiles, valeurs 2 ou 4', () => {
  const state = game.game2048.create(scripted([0.1, 0.95, 0.5, 0.1]));
  assert.equal(state.cells.length, 16);
  assert.equal(state.cells.filter((value) => value !== 0).length, 2);
  for (const value of state.cells) assert.ok([0, 2, 4].includes(value));
  assert.equal(state.score, 0);
  assert.equal(state.over, false);
});

test('2048 : une ligne fusionne chaque paire une seule fois', () => {
  const state = { cells: [2, 2, 2, 2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], score: 0, over: false };
  // rng constant : la tuile apparue retombe sur la dernière case libre connue.
  const result = game.game2048.move(state, 'left', scripted([0.99, 0.5]));
  const row = result.state.cells.slice(0, 4);
  assert.deepEqual(row, [4, 4, 0, 0], 'quatre 2 donnent deux 4, jamais un 8');
  assert.equal(result.state.score, 8);
  assert.equal(result.moved, true);
});

test('2048 : un déplacement impossible ne fait pas apparaître de tuile', () => {
  const state = { cells: [2, 4, 8, 16, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], score: 0, over: false };
  const result = game.game2048.move(state, 'left', scripted([0.5]));
  assert.equal(result.moved, false);
  assert.equal(result.state, state, 'l’état est rendu inchangé');
  assert.deepEqual(result.state.cells.slice(0, 4), [2, 4, 8, 16]);
});

test('2048 : les directions opposées déplacent bien dans le bon sens', () => {
  const base = [2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
  const right = game.game2048.move(
    { cells: base.slice(), score: 0, over: false },
    'right',
    scripted([0.99, 0.5]),
  );
  assert.equal(right.state.cells[3], 2);
  const down = game.game2048.move(
    { cells: base.slice(), score: 0, over: false },
    'down',
    scripted([0.99, 0.5]),
  );
  assert.equal(down.state.cells[12], 2, 'la tuile tombe en bas de colonne');
});

test('2048 : la grille pleine sans paire adjacente est terminée', () => {
  const cells = [
    2, 4, 2, 4,
    4, 2, 4, 2,
    2, 4, 2, 4,
    4, 2, 4, 2,
  ];
  assert.equal(game.game2048.isOver(cells), true);
  const withPair = cells.slice();
  withPair[0] = 4; // 4,4 sur la première ligne
  assert.equal(game.game2048.isOver(withPair), false);
  const withHole = cells.slice();
  withHole[5] = 0;
  assert.equal(game.game2048.isOver(withHole), false);
});

/* ---------- Puissance 4 ---------- */

/**
 * Grille Puissance 4 depuis six lignes de sept caractères ('.' vide, 'X'
 * humain, 'O' IA), ligne 0 en haut : plus lisible que des index de cases.
 */
function p4Board(lines) {
  return {
    cells: lines.flatMap((line) => line.split('').map((char) => (char === '.' ? '' : char))),
    turn: game.p4.HUMAN,
    outcome: null,
  };
}

test('Puissance 4 : un jeton tombe au fond de la colonne', () => {
  const state = game.p4.create();
  const after = game.p4.drop(state, 0, game.p4.HUMAN);
  assert.equal(after.cells[5 * 7], game.p4.HUMAN);
  assert.equal(after.turn, game.p4.AI);
  const second = game.p4.drop(after, 0, game.p4.AI);
  assert.equal(second.cells[4 * 7], game.p4.AI);
});

test('Puissance 4 : colonne pleine ou joueur hors tour refusés', () => {
  let state = game.p4.create();
  for (let i = 0; i < 6; i++) {
    state = game.p4.drop(state, 0, state.turn);
  }
  assert.equal(state.cells.every((cell) => cell !== ''), false);
  assert.equal(game.p4.drop(state, 0, state.turn), null, 'colonne pleine');
  const fresh = game.p4.create();
  assert.equal(game.p4.drop(fresh, 7, game.p4.HUMAN), null, 'colonne hors grille');
  assert.equal(game.p4.drop(fresh, 1, game.p4.AI), null, 'pas le tour de l’IA');
  assert.equal(game.p4.drop(fresh, 1.5, game.p4.HUMAN), null, 'colonne non entière');
});

test('Puissance 4 : victoire horizontale, verticale et diagonale détectées', () => {
  const horizontal = p4Board([
    '.......',
    '.......',
    '.......',
    '.......',
    '.......',
    'XXXX...',
  ]);
  assert.equal(game.p4.winner(horizontal.cells), game.p4.HUMAN);

  const vertical = p4Board([
    '.......',
    '...O...',
    '...O...',
    '...O...',
    '...O...',
    '...X...',
  ]);
  assert.equal(game.p4.winner(vertical.cells), game.p4.AI);

  const diagonal = p4Board([
    '.......',
    '.......',
    '.....X.',
    '....X..',
    '...X...',
    '..X....',
  ]);
  assert.equal(game.p4.winner(diagonal.cells), game.p4.HUMAN);

  const none = p4Board([
    '.......',
    '.......',
    '.......',
    '.......',
    '.......',
    'XOXOX..',
  ]);
  assert.equal(game.p4.winner(none.cells), null);
});

test('Puissance 4 : les quatre jetons gagnants sont localisés pour l’animation', () => {
  const horizontal = p4Board([
    '.......',
    '.......',
    '.......',
    '.......',
    '.......',
    'XXXX...',
  ]);
  assert.deepEqual(game.p4.winningCells(horizontal.cells), [35, 36, 37, 38], 'rangée du bas, colonnes 1 à 4');
  const none = p4Board([
    '.......',
    '.......',
    '.......',
    '.......',
    '.......',
    'XOXOX..',
  ]);
  assert.deepEqual(game.p4.winningCells(none.cells), [], 'aucun alignement');
});

test('Puissance 4 : l’IA conclut quand elle peut gagner', () => {  const state = p4Board([
    '.......',
    '.......',
    '..O....',
    '..O....',
    '..O....',
    'XX.X...',
  ]);
  assert.equal(game.p4.aiMove(state), 2, 'l’IA complète son alignement vertical');
});

test('Puissance 4 : l’IA bloque une victoire immédiate de l’humain', () => {
  // Une seule case de blocage : la quatrième de la ligne touchée.
  const state = p4Board([
    '.......',
    '.......',
    '.......',
    '.......',
    '.......',
    'XXX....',
  ]);
  assert.equal(game.p4.aiMove(state), 3, 'l’IA ferme la ligne menacée');
});

test('Puissance 4 : l’IA ne propose pas de colonne pleine', () => {
  const state = p4Board([
    '.O.....',
    '.O.....',
    '.O.....',
    '.O.....',
    '.O.....',
    '.O.....',
  ]);
  assert.notEqual(game.p4.aiMove(state), 1);
});

/* ---------- Pendu ---------- */

test('Pendu : masque, lettre trouvée et lettre refusée', () => {
  const state = game.hangman.create(() => 0.99); // dernier mot de la liste
  const word = state.word;
  assert.equal(game.hangman.mask(state), word.split('').map(() => '_').join(' '));
  const first = word[0];
  const afterHit = game.hangman.guess(state, first.toLowerCase());
  assert.ok(afterHit.found.includes(first));
  assert.equal(game.hangman.mask(afterHit)[0], first);
  assert.equal(game.hangman.guess(afterHit, first), null, 'lettre déjà jouée');
  assert.equal(game.hangman.guess(afterHit, '!!'), null, 'entrée invalide');

  const missing = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('').find((letter) => !word.includes(letter));
  const afterWrong = game.hangman.guess(state, missing);
  assert.deepEqual(afterWrong.wrong, [missing]);
});

test('Pendu : six erreurs perdent la partie, mot complet la gagne', () => {
  const state = game.hangman.create(() => 0.5);
  const word = state.word;
  const missing = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('').filter((letter) => !word.includes(letter));
  let play = state;
  for (let i = 0; i < game.hangman.MAX_WRONG; i++) play = game.hangman.guess(play, missing[i]);
  assert.equal(play.outcome, 'lost');
  assert.equal(game.hangman.guess(play, missing[6]), null, 'plus de coup après la fin');

  let solved = state;
  for (const letter of new Set(word.split(''))) solved = game.hangman.guess(solved, letter);
  assert.equal(solved.outcome, 'won');
});

/* ---------- Simon ---------- */

test('Simon : la séquence valide s’allonge, une erreur termine', () => {
  const state = game.simon.create(scripted([0.1]));
  assert.equal(state.sequence.length, 1);
  const first = state.sequence[0];
  const round = game.simon.input(state, first, scripted([0.9]));
  assert.equal(round.status, 'round');
  assert.equal(round.state.sequence.length, 2);
  assert.equal(round.state.step, 0);

  const partial = game.simon.input(round.state, round.state.sequence[0], scripted([0]));
  assert.equal(partial.status, 'ok');
  assert.equal(partial.state.step, 1);

  const wrong = game.simon.input(partial.state, (partial.state.sequence[1] + 1) % 4, scripted([0]));
  assert.equal(wrong.status, 'lost');
  assert.equal(wrong.state.outcome, 'lost');
  assert.equal(game.simon.input(wrong.state, 0, scripted([0])), null, 'plus de saisie après la fin');
});

/* ---------- Tap the dot ---------- */

test('Tap : une cible atteinte dans les temps marque un point', () => {
  const state = game.tap.create(scripted([0.1, 0.8]), 1000);
  assert.equal(state.target.expiresAt, 1000 + game.tap.TIMEOUT_MS);
  const next = game.tap.hit(state, 1200, scripted([0.6, 0.4]));
  assert.equal(next.hits, 1);
  assert.equal(next.misses, 0);
  assert.equal(next.target.expiresAt, 1200 + game.tap.TIMEOUT_MS);
});

test('Tap : une cible expirée compte comme un raté, trois ratés terminent', () => {
  let state = game.tap.create(scripted([0.1, 0.1]), 0);
  const late = game.tap.hit(state, game.tap.TIMEOUT_MS + 1, scripted([0.5, 0.5]));
  assert.equal(late.hits, 0);
  assert.equal(late.misses, 1);

  let misses = state;
  for (let i = 0; i < game.tap.MAX_MISSES; i++) misses = game.tap.miss(misses, i * 1000, scripted([0.2, 0.7]));
  assert.equal(misses.outcome, 'ended');
  assert.equal(game.tap.hit(misses, 0, scripted([0.5])), null, 'plus de cible après la fin');
});

test('Tap : la cible suivante évite la zone de la précédente', () => {
  const state = game.tap.create(scripted([0.5, 0.5]), 0);
  const next = game.tap.hit(state, 10, scripted([0.52, 0.51]));
  const moved = Math.abs(next.target.x - state.target.x) + Math.abs(next.target.y - state.target.y);
  assert.ok(moved > 0.2, `cible repositionnée (${next.target.x}, ${next.target.y})`);
});

/* ---------- Registre ---------- */

test('le registre expose les cinq jeux attendus', () => {
  assert.deepEqual(
    game.GAMES.map((entry) => entry.id),
    ['2048', 'puissance4', 'pendu', 'simon', 'tap'],
  );
  for (const entry of game.GAMES) assert.ok(entry.label.length > 0);
});
