/**
 * Jeux de l'attente du chat (logique pure, sans DOM) : testable en Node via
 * require, utilisable dans le navigateur via `globalThis.ChatGame` (chargé
 * comme module ES). L'aléa et l'horloge sont toujours injectés (`rng`, `now`)
 * pour que les tests soient déterministes : ce module ne pose aucun timer.
 */
(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  root.ChatGame = api;
})(typeof self !== 'undefined' ? self : globalThis, function () {
  'use strict';

  const GAMES = [
    { id: '2048', label: '2048' },
    { id: 'puissance4', label: 'Puissance 4' },
    { id: 'pendu', label: 'Pendu' },
    { id: 'simon', label: 'Simon' },
    { id: 'tap', label: 'Tap' },
  ];

  /** Index tiré dans [0, length[ ; `rng` peut valoir 1 (aléa injecté en test). */
  function pickIndex(rng, length) {
    const value = Math.floor(Number(rng()) * length);
    return Math.min(length - 1, Math.max(0, Number.isFinite(value) ? value : 0));
  }

  /* ---------- 2048 ---------- */

  const SIZE_2048 = 4;

  function create2048(rng) {
    const cells = new Array(SIZE_2048 * SIZE_2048).fill(0);
    spawn2048(cells, rng);
    spawn2048(cells, rng);
    return { cells, score: 0, over: false };
  }

  /** Pose une tuile (2 ou 4) sur une case libre. Retourne false si la grille est pleine. */
  function spawn2048(cells, rng) {
    const free = [];
    for (let i = 0; i < cells.length; i++) {
      if (cells[i] === 0) free.push(i);
    }
    if (free.length === 0) return false;
    cells[free[pickIndex(rng, free.length)]] = Number(rng()) < 0.9 ? 2 : 4;
    return true;
  }

  /**
   * Index des cases de chaque ligne, orientés dans le sens du déplacement :
   * la compression se fait toujours vers l'indice 0 de la ligne.
   */
  function lines2048(direction) {
    const vertical = direction === 'up' || direction === 'down';
    const reversed = direction === 'right' || direction === 'down';
    const lines = [];
    for (let i = 0; i < SIZE_2048; i++) {
      const line = [];
      for (let j = 0; j < SIZE_2048; j++) {
        const row = vertical ? j : i;
        const col = vertical ? i : j;
        line.push(row * SIZE_2048 + col);
      }
      lines.push(reversed ? line.reverse() : line);
    }
    return lines;
  }

  /** Compacte une ligne : les zéros glissent, deux tuiles égales fusionnent une fois. */
  function compress2048(values) {
    const kept = values.filter((value) => value !== 0);
    const out = [];
    let gained = 0;
    for (let i = 0; i < kept.length; i++) {
      if (i + 1 < kept.length && kept[i] === kept[i + 1]) {
        const merged = kept[i] * 2;
        out.push(merged);
        gained += merged;
        i++;
      } else {
        out.push(kept[i]);
      }
    }
    while (out.length < SIZE_2048) out.push(0);
    return { out, gained };
  }

  /**
   * Déplacement dans une direction. Retourne `{ state, moved }` : un coup sans
   * déplacement ne fait apparaître aucune tuile et rend l'état inchangé.
   */
  function move2048(state, direction, rng) {
    if (state.over) return { state, moved: false };
    const cells = state.cells.slice();
    let gained = 0;
    let moved = false;
    for (const line of lines2048(direction)) {
      const before = line.map((index) => cells[index]);
      const compressed = compress2048(before);
      gained += compressed.gained;
      line.forEach((index, position) => {
        if (cells[index] !== compressed.out[position]) moved = true;
        cells[index] = compressed.out[position];
      });
    }
    if (!moved) return { state, moved: false };
    spawn2048(cells, rng);
    return {
      state: { cells, score: state.score + gained, over: is2048Over(cells) },
      moved: true,
    };
  }

  /** Plus aucun coup possible : grille pleine et aucune paire adjacente. */
  function is2048Over(cells) {
    for (let i = 0; i < cells.length; i++) {
      if (cells[i] === 0) return false;
      const row = Math.floor(i / SIZE_2048);
      const col = i % SIZE_2048;
      if (col + 1 < SIZE_2048 && cells[i] === cells[i + 1]) return false;
      if (row + 1 < SIZE_2048 && cells[i] === cells[i + SIZE_2048]) return false;
    }
    return true;
  }

  /* ---------- Puissance 4 ---------- */

  const P4_COLS = 7;
  const P4_ROWS = 6;
  const P4_HUMAN = 'X';
  const P4_AI = 'O';
  const P4_DIRS = [[0, 1], [1, 0], [1, 1], [1, -1]];
  // Recherche de l'IA bornée à 4 demi-coups : ~2 400 feuilles, quelques
  // millisecondes, exécutable sans worker pendant le flux SSE.
  const P4_DEPTH = 4;

  function createP4() {
    return {
      cells: new Array(P4_COLS * P4_ROWS).fill(''),
      turn: P4_HUMAN,
      outcome: null,
    };
  }

  /** Ligne d'atterrissage d'un jeton dans une colonne, -1 si la colonne est pleine. */
  function p4LandingRow(cells, col) {
    for (let row = P4_ROWS - 1; row >= 0; row--) {
      if (cells[row * P4_COLS + col] === '') return row;
    }
    return -1;
  }

  /** Cases du premier alignement de quatre, vide si la grille n'a pas de gagnant. */
  function p4WinningCells(cells) {
    for (let row = 0; row < P4_ROWS; row++) {
      for (let col = 0; col < P4_COLS; col++) {
        const player = cells[row * P4_COLS + col];
        if (player === '') continue;
        for (const [dr, dc] of P4_DIRS) {
          const aligned = [row * P4_COLS + col];
          for (let step = 1; step < 4; step++) {
            const nextRow = row + dr * step;
            const nextCol = col + dc * step;
            if (nextRow < 0 || nextRow >= P4_ROWS || nextCol < 0 || nextCol >= P4_COLS) break;
            if (cells[nextRow * P4_COLS + nextCol] !== player) break;
            aligned.push(nextRow * P4_COLS + nextCol);
          }
          if (aligned.length >= 4) return aligned.slice(0, 4);
        }
      }
    }
    return [];
  }

  function p4Winner(cells) {
    const aligned = p4WinningCells(cells);
    return aligned.length === 0 ? null : cells[aligned[0]];
  }

  /** Joue un jeton ; null si la colonne est illégale, pleine ou la partie finie. */
  function dropP4(state, col, player) {
    if (state.outcome !== null) return null;
    if (!Number.isInteger(col) || col < 0 || col >= P4_COLS) return null;
    if (player !== state.turn) return null;
    const row = p4LandingRow(state.cells, col);
    if (row < 0) return null;
    const cells = state.cells.slice();
    cells[row * P4_COLS + col] = player;
    const winner = p4Winner(cells);
    return {
      cells,
      turn: player === P4_HUMAN ? P4_AI : P4_HUMAN,
      outcome: winner !== null ? winner : (cells.every((cell) => cell !== '') ? 'draw' : null),
    };
  }

  /** Fenêtres de quatre cases alignées, pour l'évaluation heuristique. */
  const P4_WINDOWS = (function () {
    const windows = [];
    for (let row = 0; row < P4_ROWS; row++) {
      for (let col = 0; col < P4_COLS; col++) {
        for (const [dr, dc] of P4_DIRS) {
          const endRow = row + dr * 3;
          const endCol = col + dc * 3;
          if (endRow < 0 || endRow >= P4_ROWS || endCol < 0 || endCol >= P4_COLS) continue;
          windows.push([0, 1, 2, 3].map((k) => (row + dr * k) * P4_COLS + (col + dc * k)));
        }
      }
    }
    return windows;
  })();

  function evaluateP4(cells) {
    let score = 0;
    for (const window of P4_WINDOWS) {
      let ai = 0;
      let human = 0;
      for (const index of window) {
        if (cells[index] === P4_AI) ai++;
        else if (cells[index] === P4_HUMAN) human++;
      }
      if (ai > 0 && human > 0) continue;
      if (ai > 0) score += 10 ** ai;
      else if (human > 0) score -= 10 ** human;
    }
    return score;
  }

  function searchP4(cells, player, depth, alpha, beta) {
    const winner = p4Winner(cells);
    if (winner === P4_AI) return { score: 1000000 + depth, column: -1 };
    if (winner === P4_HUMAN) return { score: -1000000 - depth, column: -1 };
    if (cells.every((cell) => cell !== '')) return { score: 0, column: -1 };
    if (depth === 0) return { score: evaluateP4(cells), column: -1 };

    // Colonnes centrales d'abord : mêmes scores, élagage plus efficace.
    let best = { score: player === P4_AI ? -Infinity : Infinity, column: -1 };
    for (const col of [3, 2, 4, 1, 5, 0, 6]) {
      const row = p4LandingRow(cells, col);
      if (row < 0) continue;
      cells[row * P4_COLS + col] = player;
      const next = searchP4(cells, player === P4_AI ? P4_HUMAN : P4_AI, depth - 1, alpha, beta);
      cells[row * P4_COLS + col] = '';
      if (player === P4_AI) {
        if (next.score > best.score) best = { score: next.score, column: col };
        alpha = Math.max(alpha, next.score);
      } else {
        if (next.score < best.score) best = { score: next.score, column: col };
        beta = Math.min(beta, next.score);
      }
      if (alpha >= beta) break;
    }
    return best;
  }

  /** Coup de l'IA (colonne), -1 si aucun coup n'est possible. */
  function p4AiMove(state, depth = P4_DEPTH) {
    if (state.outcome !== null) return -1;
    return searchP4(state.cells.slice(), P4_AI, depth, -Infinity, Infinity).column;
  }

  /* ---------- Pendu ---------- */

  const HANGMAN_MAX_WRONG = 6;
  const HANGMAN_WORDS = [
    'ABEILLE', 'ABRICOT', 'ACAJOU', 'ADRESSE', 'AGENDA', 'AIGUILLE', 'ALBUM', 'ALLUMETTE',
    'ALTITUDE', 'ANANAS', 'ANCRE', 'ANNONCE', 'ARDOISE', 'ARMOIRE', 'ASPIRATEUR', 'ATELIER',
    'AUTOMNE', 'AVALANCHE', 'AVION', 'BAGAGE', 'BALANCE', 'BANQUISE', 'BARQUE', 'BATEAU',
    'BERGER', 'BIBLIOTHEQUE', 'BICYCLETTE', 'BISCUIT', 'BLESSURE', 'BOISSON', 'BOUGIE', 'BOUSSOLE',
    'BRACELET', 'BROUSSAILLE', 'CABANE', 'CACTUS', 'CAILLOU', 'CALENDRIER', 'CAMPAGNE', 'CANARI',
    'CAROTTE', 'CARTABLE', 'CERISE', 'CERF', 'CHAISE', 'CHAMBRE', 'CHAMPIGNON', 'CHAPEAU',
    'CHARPENTE', 'CHATAIGNE', 'CHEMINEE', 'CHEVAL', 'CHIEN', 'CHOCOLAT', 'CITRON', 'CLOCHER',
    'COQUILLAGE', 'CORBEILLE', 'COTON', 'COUTEAU', 'CRAPAUD', 'CRAYON', 'CUISINE', 'CYCLONE',
    'DAUPHIN', 'DENTISTE', 'DESERT', 'DIAMANT', 'DINOSAURE', 'DRAKKAR', 'ECHELLE', 'ECOLIER',
    'ELEPHANT', 'ENCRE', 'ESCALIER', 'ETOILE', 'FALAISE', 'FENETRE', 'FERMIER', 'FLAMME',
    'FLEUVE', 'FONTAINE', 'FORET', 'FOURMIS', 'FRAMBOISE', 'FROMAGE', 'GALAXIE', 'GARAGE',
    'GIRAFE', 'GLACIER', 'GOMME', 'GORILLE', 'GRENOUILLE', 'GUITARE', 'HARICOT', 'HERISSON',
    'HORLOGE', 'HOTEL', 'IGLOO', 'IMPRIMANTE', 'JARDIN', 'JONQUILLE', 'JOURNAL', 'KAYAK',
    'LAMPE', 'LANTERNE', 'LAVABO', 'LECTURE', 'LUMIERE', 'MACHINE', 'MAISON', 'MARGUERITE',
    'MARTEAU', 'MEDUSE', 'MELODIE', 'MENUISIER', 'MIRAGE', 'MONTAGNE', 'MUSIQUE', 'NUAGE',
    'OCEAN', 'ORANGE', 'OREILLER', 'OURS', 'PAILLE', 'PAPILLON', 'PARAPLUIE', 'PAYSAGE',
    'PEINTURE', 'PELICAN', 'PENDULE', 'PERE', 'PHARE', 'PIANO', 'PINCEAU', 'PLANETE',
    'PLUME', 'POISSON', 'POMME', 'PORTABLE', 'PRAIRIE', 'PRINTEMPS', 'PYRAMIDE', 'QUARTIER',
    'RADIS', 'RAQUETTE', 'REGISSEUR', 'RIVIERE', 'ROBOT', 'ROSEAU', 'ROUET', 'SABLE',
    'SALADE', 'SAVON', 'SCULPTURE', 'SEMELLE', 'SERPENT', 'SIROP', 'SOLEIL', 'SOURIS',
    'STYLO', 'TABLEAU', 'TAMBOUR', 'TAPIS', 'TARTE', 'TAUPE', 'TELEPHONE', 'TEMPETE',
    'TERRASSE', 'TIGRE', 'TOMATE', 'TORNADE', 'TOURNEVIS', 'TRAINEAU', 'TRICOT', 'TROMPETTE',
    'TUNNEL', 'USINE', 'VACHE', 'VAGUE', 'VALISE', 'VEAU', 'VELO', 'VERGER',
    'VERRE', 'VILLAGE', 'VIOLON', 'VOILIER', 'VOITURE', 'VOYAGE', 'ZEBRE', 'ZERO',
  ];
  const HANGMAN_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('');

  function createHangman(rng) {
    return {
      word: HANGMAN_WORDS[pickIndex(rng, HANGMAN_WORDS.length)],
      found: [],
      wrong: [],
      outcome: null,
    };
  }

  /** Lettre proposée ; null si déjà jouée, invalide ou partie terminée. */
  function guessHangman(state, letter) {
    const value = typeof letter === 'string' && letter.length === 1 ? letter.toUpperCase() : '';
    if (value === '' || state.outcome !== null) return null;
    if (state.found.includes(value) || state.wrong.includes(value)) return null;
    const hit = state.word.includes(value);
    const found = hit ? [...state.found, value] : state.found;
    const wrong = hit ? state.wrong : [...state.wrong, value];
    const solved = state.word.split('').every((char) => found.includes(char));
    return {
      found,
      wrong,
      word: state.word,
      outcome: solved ? 'won' : (wrong.length >= HANGMAN_MAX_WRONG ? 'lost' : null),
    };
  }

  /** Mot masqué : lettres trouvées dévoilées, le reste en tirets bas. */
  function hangmanMask(state) {
    return state.word
      .split('')
      .map((char) => (state.found.includes(char) ? char : '_'))
      .join(' ');
  }

  /* ---------- Simon ---------- */

  const SIMON_PADS = 4;

  function createSimon(rng) {
    return { sequence: [pickIndex(rng, SIMON_PADS)], step: 0, round: 1, outcome: null };
  }

  /**
   * Saisie d'une pastille. `status` : 'ok' (séquence en cours), 'round'
   * (séquence reproduite, une pastille s'ajoute) ou 'lost'.
   */
  function simonInput(state, pad, rng) {
    if (state.outcome !== null) return null;
    if (pad !== state.sequence[state.step]) {
      return { state: { ...state, step: 0, outcome: 'lost' }, status: 'lost' };
    }
    const step = state.step + 1;
    if (step < state.sequence.length) return { state: { ...state, step }, status: 'ok' };
    return {
      state: {
        sequence: [...state.sequence, pickIndex(rng, SIMON_PADS)],
        step: 0,
        round: state.round + 1,
        outcome: null,
      },
      status: 'round',
    };
  }

  /* ---------- Tap the dot ---------- */

  const TAP_TIMEOUT_MS = 1500;
  const TAP_MAX_MISSES = 3;

  /** Prochaine cible : position normalisée (0..1) et échéance. */
  function nextTapTarget(rng, now, previous) {
    let x = Number(rng());
    let y = Number(rng());
    // Évite de reproposer la même zone que la cible précédente (le geste doit
    // se déplacer, pas se répéter au même endroit).
    if (previous && Math.abs(previous.x - x) < 0.2 && Math.abs(previous.y - y) < 0.2) {
      x = (x + 0.37) % 1;
      y = (y + 0.41) % 1;
    }
    return { x, y, expiresAt: now + TAP_TIMEOUT_MS };
  }

  function createTap(rng, now) {
    return { hits: 0, misses: 0, target: nextTapTarget(rng, now, null), outcome: null };
  }

  /** Cible atteinte dans les temps : point marqué, cible suivante. */
  function tapHit(state, now, rng) {
    if (state.outcome !== null) return null;
    if (now > state.target.expiresAt) return tapMiss(state, now, rng);
    return { ...state, hits: state.hits + 1, target: nextTapTarget(rng, now, state.target) };
  }

  /** Cible manquée : trois ratés terminent la série. */
  function tapMiss(state, now, rng) {
    if (state.outcome !== null) return null;
    const misses = state.misses + 1;
    const ended = misses >= TAP_MAX_MISSES;
    return {
      ...state,
      misses,
      outcome: ended ? 'ended' : null,
      target: ended ? state.target : nextTapTarget(rng, now, state.target),
    };
  }

  return {
    GAMES,
    game2048: {
      SIZE: SIZE_2048,
      create: create2048,
      move: move2048,
      isOver: is2048Over,
    },
    p4: {
      COLS: P4_COLS,
      ROWS: P4_ROWS,
      HUMAN: P4_HUMAN,
      AI: P4_AI,
      create: createP4,
      drop: dropP4,
      winner: p4Winner,
      winningCells: p4WinningCells,
      aiMove: p4AiMove,
    },
    hangman: {
      MAX_WRONG: HANGMAN_MAX_WRONG,
      ALPHABET: HANGMAN_ALPHABET,
      WORDS: HANGMAN_WORDS,
      create: createHangman,
      guess: guessHangman,
      mask: hangmanMask,
    },
    simon: {
      PADS: SIMON_PADS,
      create: createSimon,
      input: simonInput,
    },
    tap: {
      TIMEOUT_MS: TAP_TIMEOUT_MS,
      MAX_MISSES: TAP_MAX_MISSES,
      create: createTap,
      hit: tapHit,
      miss: tapMiss,
    },
  };
});
