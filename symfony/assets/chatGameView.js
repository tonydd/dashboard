/**
 * Carte de jeu de l'attente du chat : rendu DOM des jeux de `ChatGame`.
 *
 * Le nœud est construit une fois et conservé : chat.js le réinsère dans le fil
 * des messages après chaque rendu structurel (une étape du flux SSE reconstruit
 * la liste), ce qui garde la partie en cours, les timers et le focus. La carte
 * n'est jamais fermée par la fin de la génération : seule la croix la ferme.
 */
(function (root) {
  'use strict';

  const game = root.ChatGame;
  // Jeu choisi (durable) et fermeture volontaire (valable pour la session).
  const STORAGE_GAME = 'minichat-game';
  const STORAGE_CLOSED = 'minichat-game-closed';
  const SIMON_LIGHT_MS = 360;
  const SIMON_STEP_MS = 520;
  const INVITE = 'Un petit jeu en attendant votre réponse ?';

  const ICON_RESTART = '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="currentColor" d="M12 5V2L7 6l5 4V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z"/></svg>';
  const ICON_CLOSE = '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="currentColor" d="M18.3 5.7 12 12l6.3 6.3-1.4 1.4L10.6 13.4 4.3 19.7 2.9 18.3 9.2 12 2.9 5.7 4.3 4.3l6.3 6.3 6.3-6.3z"/></svg>';

  let card = null;
  let inviteEl = null;
  let bodyEl = null;
  let scoreEl = null;
  let actionsEl = null;
  let hintEl = null;
  let tabsEl = null;
  let onCloseCb = null;
  // Timers propres aux jeux animés (cible du tap, lecture de Simon) : ils
  // appartiennent à la vue, jamais au moteur de logique.
  let timers = [];
  const states = {};
  const refs = {};
  const rng = Math.random;

  let current = readStoredGame();

  function readStoredGame() {
    let stored = null;
    try {
      stored = root.localStorage ? root.localStorage.getItem(STORAGE_GAME) : null;
    } catch {
      stored = null;
    }
    return game.GAMES.some((entry) => entry.id === stored) ? stored : game.GAMES[0].id;
  }

  function setTimer(callback, delay) {
    const id = root.setTimeout(() => {
      timers = timers.filter((timer) => timer !== id);
      callback();
    }, delay);
    timers.push(id);
    return id;
  }

  /**
   * Relance une animation CSS sur un nœud réutilisé : retirer la classe ne
   * suffit pas si l'animation a déjà joué, il faut forcer un recalcul de style.
   */
  function replayAnimation(element, className) {
    if (!element) return;
    element.classList.remove(className);
    void element.offsetWidth;
    element.classList.add(className);
  }

  function clearTimers() {
    for (const id of timers) root.clearTimeout(id);
    timers = [];
  }

  /* ---------- Construction de la carte ---------- */

  function iconButton(className, label, icon, handler, dataAttribute) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = className;
    button.setAttribute('aria-label', label);
    button.title = label;
    button.innerHTML = icon;
    button.setAttribute(dataAttribute, '');
    button.addEventListener('click', handler);
    return button;
  }

  function mount(options) {
    if (card !== null) return card;
    onCloseCb = options && typeof options.onClose === 'function' ? options.onClose : null;

    card = document.createElement('section');
    card.className = 'chat-game';
    card.setAttribute('data-chat-game', '');
    // Le fil des messages est une région `aria-live="polite"` : sans coupure,
    // chaque clic sur le jeu serait annoncé par les lecteurs d'écran.
    card.setAttribute('aria-live', 'off');
    card.setAttribute('aria-label', 'Jeu pendant la génération');
    card.hidden = true;

    const head = document.createElement('header');
    head.className = 'chat-game-head';

    tabsEl = document.createElement('div');
    tabsEl.className = 'chat-game-tabs';
    tabsEl.setAttribute('role', 'group');
    tabsEl.setAttribute('aria-label', 'Choisir un jeu');
    for (const entry of game.GAMES) {
      const tab = document.createElement('button');
      tab.type = 'button';
      tab.className = 'chat-game-tab';
      tab.dataset.chatGameTab = entry.id;
      tab.textContent = entry.label;
      tab.addEventListener('click', () => selectGame(entry.id));
      tabsEl.append(tab);
    }

    scoreEl = document.createElement('span');
    scoreEl.className = 'chat-game-score';
    scoreEl.setAttribute('data-chat-game-score', '');
    scoreEl.setAttribute('role', 'status');

    const actions = document.createElement('div');
    actions.className = 'chat-game-actions';
    actions.append(
      scoreEl,
      iconButton('chat-game-icon-btn', 'Rejouer', ICON_RESTART, restart, 'data-chat-game-restart'),
      iconButton('chat-game-icon-btn', 'Fermer le jeu', ICON_CLOSE, close, 'data-chat-game-close'),
    );
    actionsEl = actions;
    head.append(tabsEl, actions);

    bodyEl = document.createElement('div');
    bodyEl.className = 'chat-game-body';
    bodyEl.setAttribute('data-chat-game-body', '');

    hintEl = document.createElement('p');
    hintEl.className = 'chat-game-hint';
    hintEl.setAttribute('data-chat-game-hint', '');

    inviteEl = document.createElement('p');
    inviteEl.className = 'chat-game-invite';
    inviteEl.setAttribute('data-chat-game-invite', '');
    inviteEl.textContent = INVITE;

    card.append(inviteEl, head, bodyEl, hintEl);
    card.addEventListener('keydown', onCardKeydown);
    document.addEventListener('visibilitychange', onVisibilityChange);
    return card;
  }

  /* ---------- Ouverture et fermeture ---------- */

  function open(host) {
    if (card === null) mount(null);
    if (root.sessionStorage) {
      try {
        root.sessionStorage.removeItem(STORAGE_CLOSED);
      } catch {
        // Stockage indisponible (navigation privée stricte) : on continue.
      }
    }
    card.hidden = false;
    if (host) host.append(card);
    renderActive();
    replayAnimation(card, 'is-entering');
    replayAnimation(inviteEl, 'is-shown');
  }

  function close() {
    if (card === null || card.hidden) return;
    clearTimers();
    card.hidden = true;
    if (card.parentNode) card.parentNode.removeChild(card);
    if (root.sessionStorage) {
      try {
        root.sessionStorage.setItem(STORAGE_CLOSED, '1');
      } catch {
        // Stockage indisponible : la carte se réouvrira à la génération suivante.
      }
    }
    if (onCloseCb !== null) onCloseCb();
  }

  function toggle(host) {
    if (isOpen()) close();
    else open(host);
  }

  function isOpen() {
    return card !== null && !card.hidden;
  }

  /** L'utilisateur a fermé la carte pour cette session : on ne la repropose pas. */
  function isDismissed() {
    try {
      return root.sessionStorage ? root.sessionStorage.getItem(STORAGE_CLOSED) === '1' : false;
    } catch {
      return false;
    }
  }

  function selectGame(id) {
    if (current === id || !game.GAMES.some((entry) => entry.id === id)) return;
    current = id;
    if (root.localStorage) {
      try {
        root.localStorage.setItem(STORAGE_GAME, id);
      } catch {
        // Stockage indisponible : le choix vaut pour la page.
      }
    }
    renderActive();
  }

  /** Nouvelle partie du jeu affiché (les autres jeux gardent leur partie). */
  function restart() {
    delete states[current];
    renderActive();
  }

  /* ---------- Rendu ---------- */

  function ensureState(id) {
    if (!states[id]) {
      if (id === '2048') states[id] = game.game2048.create(rng);
      else if (id === 'puissance4') states[id] = game.p4.create();
      else if (id === 'pendu') states[id] = game.hangman.create(rng);
      else if (id === 'simon') states[id] = game.simon.create(rng);
      else states[id] = game.tap.create(rng, Date.now());
    }
    return states[id];
  }

  function updateScore() {
    if (scoreEl === null) return;
    const text = views[current].score(ensureState(current));
    if (scoreEl.textContent === text) return;
    scoreEl.textContent = text;
    replayAnimation(scoreEl, 'is-updated');
  }

  /**
   * Gain flottant au-dessus du score (2048) : le nœud se retire tout seul, rien
   * n'est conservé dans le DOM.
   */
  function showGain(text) {
    if (actionsEl === null) return;
    const badge = document.createElement('span');
    badge.className = 'chat-game-gain';
    badge.setAttribute('aria-hidden', 'true');
    badge.textContent = text;
    actionsEl.append(badge);
    badge.addEventListener('animationend', () => badge.remove());
  }

  function renderActive() {
    if (card === null || card.hidden) return;
    clearTimers();
    for (const tab of tabsEl.children) {
      const active = tab.dataset.chatGameTab === current;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-pressed', String(active));
    }
    bodyEl.replaceChildren();
    bodyEl.className = `chat-game-body chat-game-body-${current}`;
    delete refs[current];
    views[current].mount(ensureState(current));
    hintEl.textContent = views[current].hint;
    // Les pièces du jeu arrivent en cascade (délai porté par `--i`).
    replayAnimation(bodyEl, 'is-entering');
    updateScore();
  }

  /* ---------- 2048 ---------- */

  function mount2048(state) {
    const grid = document.createElement('div');
    grid.className = 'chat-game-grid-2048';
    grid.setAttribute('role', 'group');
    grid.setAttribute('aria-label', 'Grille 2048');
    const cells = state.cells.map((value, index) => {
      const cell = document.createElement('div');
      cell.className = 'chat-game-cell';
      cell.dataset.chatGameCell = String(index);
      cell.style.setProperty('--i', String(index));
      grid.append(cell);
      return cell;
    });

    const pad = document.createElement('div');
    pad.className = 'chat-game-pad';
    pad.setAttribute('data-chat-game-pad', '');
    pad.setAttribute('role', 'group');
    pad.setAttribute('aria-label', 'Déplacer les tuiles');
    for (const [direction, glyph, label] of [
      ['up', '▲', 'haut'], ['left', '◀', 'gauche'], ['down', '▼', 'bas'], ['right', '▶', 'droite'],
    ]) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = `chat-game-pad-btn chat-game-pad-btn-${direction}`;
      button.dataset.chatGameDir = direction;
      button.setAttribute('aria-label', `Déplacer vers le ${label}`);
      button.textContent = glyph;
      button.style.setProperty('--i', String(16 + pad.children.length));
      button.addEventListener('click', () => move2048View(direction));
      pad.append(button);
    }

    bodyEl.append(grid, pad);
    // `values` part de l'état courant : le premier rendu n'anime pas les
    // tuiles déjà présentes, seules les suivantes rebondissent.
    refs['2048'] = { grid, cells, values: state.cells.slice() };
    patch2048(state);
  }

  function patch2048(state) {
    const target = refs['2048'];
    if (!target) return;
    state.cells.forEach((value, index) => {
      const cell = target.cells[index];
      if (!cell) return;
      const previous = target.values[index];
      // Tuile apparue ou fusionnée : rebond sur les cases qui changent, jamais
      // rejoué sur les cases inchangées (le rendu est incrémental).
      cell.className = 'chat-game-cell' + (value === 0 ? '' : ` is-tile is-tile-${value}`);
      cell.textContent = value === 0 ? '' : String(value);
      cell.setAttribute('aria-label', value === 0 ? 'Case vide' : `Tuile ${value}`);
      if (value !== 0 && value !== previous) {
        replayAnimation(cell, previous === 0 ? 'is-pop' : 'is-merged');
      }
    });
    target.values = state.cells.slice();
    bodyEl.classList.toggle('is-over', state.over);
  }

  function move2048View(direction) {
    const state = ensureState('2048');
    const target = refs['2048'];
    const result = game.game2048.move(state, direction, rng);
    // La grille encaisse le coup dans la direction jouée, y compris quand rien
    // ne bouge (coup refusé) : le geste ne reste jamais sans réponse.
    if (target) replayAnimation(target.grid, `is-nudged-${direction}`);
    if (!result.moved) return;
    states['2048'] = result.state;
    views['2048'].patch(result.state);
    const gained = result.state.score - state.score;
    if (gained > 0) showGain(`+${gained}`);
    updateScore();
  }

  function onCardKeydown(event) {
    if (current !== '2048' || event.altKey || event.ctrlKey || event.metaKey) return;
    const direction = { ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right' }[event.key];
    if (!direction) return;
    event.preventDefault();
    move2048View(direction);
  }

  /* ---------- Puissance 4 ---------- */

  function mountP4(state) {
    const grid = document.createElement('div');
    grid.className = 'chat-game-grid-p4';
    grid.setAttribute('role', 'group');
    grid.setAttribute('aria-label', 'Grille Puissance 4');
    const columns = [];
    for (let col = 0; col < game.p4.COLS; col++) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'chat-game-p4-col';
      button.dataset.chatGameCol = String(col);
      button.setAttribute('aria-label', `Jouer la colonne ${col + 1}`);
      button.style.setProperty('--i', String(col));
      button.addEventListener('click', () => playP4(col));
      const cells = [];
      for (let row = 0; row < game.p4.ROWS; row++) {
        const cell = document.createElement('span');
        cell.className = 'chat-game-p4-cell';
        button.append(cell);
        cells.push(cell);
      }
      grid.append(button);
      columns.push({ button, cells });
    }
    bodyEl.append(grid);
    refs.puissance4 = { columns, values: state.cells.slice(), won: [] };
    patchP4(state);
  }

  function patchP4(state) {
    const target = refs.puissance4;
    if (!target) return;
    const won = game.p4.winningCells(state.cells);
    const freshWin = won.length > 0 && won.join(',') !== target.won.join(',');
    for (let col = 0; col < game.p4.COLS; col++) {
      const column = target.columns[col];
      // Rangée 0 = haut de la grille : une colonne pleine a son sommet occupé.
      const full = state.cells[col] !== '';
      column.button.disabled = full || state.outcome !== null;
      for (let row = 0; row < game.p4.ROWS; row++) {
        const index = row * game.p4.COLS + col;
        const value = state.cells[index];
        const cell = column.cells[row];
        const aligned = won.includes(index);
        cell.className = 'chat-game-p4-cell'
          + (value === game.p4.HUMAN ? ' is-human' : value === game.p4.AI ? ' is-ai' : '')
          + (aligned ? ' is-won' : '');
        // Jeton posé à ce coup : il tombe depuis le haut de sa case.
        if (value !== '' && target.values[index] !== value) replayAnimation(cell, 'is-dropped');
        // Alignement gagnant : les quatre jetons pulsent ensemble.
        if (aligned && freshWin) replayAnimation(cell, 'is-won');
      }
    }
    target.values = state.cells.slice();
    target.won = won;
    bodyEl.classList.toggle('is-over', state.outcome !== null);
  }

  function playP4(col) {
    let state = ensureState('puissance4');
    if (state.turn !== game.p4.HUMAN || state.outcome !== null) return;
    const afterHuman = game.p4.drop(state, col, game.p4.HUMAN);
    if (afterHuman === null) return;
    state = afterHuman;
    if (state.outcome === null) {
      const aiCol = game.p4.aiMove(state);
      const afterAi = aiCol >= 0 ? game.p4.drop(state, aiCol, game.p4.AI) : null;
      if (afterAi !== null) state = afterAi;
    }
    states.puissance4 = state;
    views.puissance4.patch(state);
    updateScore();
  }

  /* ---------- Pendu ---------- */

  const SVG_NS = 'http://www.w3.org/2000/svg';
  // Décor fixe (sol, potence, corde) puis les six parties du corps, révélées une
  // par une à chaque erreur (voir `.chat-game-gallows-part` dans chat.css).
  const HANGMAN_FIGURE = [
    '<path class="chat-game-gallows-stand" d="M8 70h30M17 70V9h25M42 9v8"/>',
    '<circle class="chat-game-gallows-part" cx="42" cy="22" r="5"/>',
    '<path class="chat-game-gallows-part" d="M42 27v14"/>',
    '<path class="chat-game-gallows-part" d="M42 30l-8 9"/>',
    '<path class="chat-game-gallows-part" d="M42 30l8 9"/>',
    '<path class="chat-game-gallows-part" d="M42 41l-6 11"/>',
    '<path class="chat-game-gallows-part" d="M42 41l6 11"/>',
  ].join('');

  function mountHangman(state) {
    const row = document.createElement('div');
    row.className = 'chat-game-hangman';

    const figure = document.createElementNS(SVG_NS, 'svg');
    figure.setAttribute('class', 'chat-game-gallows');
    figure.setAttribute('viewBox', '0 0 64 76');
    figure.setAttribute('role', 'img');
    figure.innerHTML = HANGMAN_FIGURE;
    const parts = Array.from(figure.querySelectorAll('.chat-game-gallows-part'));

    const mask = document.createElement('p');
    mask.className = 'chat-game-mask';
    mask.setAttribute('data-chat-game-mask', '');
    const tokens = [];
    for (const letter of state.word) {
      const token = document.createElement('span');
      token.className = 'chat-game-mask-letter';
      token.style.setProperty('--i', String(tokens.length));
      token.textContent = '_';
      token.dataset.letter = letter;
      mask.append(token);
      tokens.push(token);
    }
    row.append(figure, mask);

    const keyboard = document.createElement('div');
    keyboard.className = 'chat-game-letters';
    keyboard.setAttribute('role', 'group');
    keyboard.setAttribute('aria-label', 'Proposer une lettre');
    const letters = new Map();
    for (const letter of game.hangman.ALPHABET) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'chat-game-letter';
      button.textContent = letter;
      button.style.setProperty('--i', String(letters.size));
      button.setAttribute('aria-label', `Lettre ${letter}`);
      button.addEventListener('click', () => guessHangmanView(letter));
      keyboard.append(button);
      letters.set(letter, button);
    }
    bodyEl.append(row, keyboard);
    refs.pendu = { figure, parts, mask, tokens, letters, found: state.found.slice(), wrong: state.wrong.slice() };
    patchHangman(state);
  }

  function patchHangman(state) {
    const target = refs.pendu;
    if (!target) return;
    // Perdu : le mot est dévoilé, sinon les lettres trouvées seulement.
    const revealed = state.outcome === 'lost';
    target.tokens.forEach((token, index) => {
      const letter = state.word[index];
      const shown = revealed || state.found.includes(letter);
      const text = shown ? letter : '_';
      const appeared = token.textContent !== text;
      token.textContent = text;
      token.className = 'chat-game-mask-letter' + (shown ? ' is-found' : '');
      // Lettre nouvellement trouvée : elle éclot à sa place dans le mot.
      if (appeared && shown) replayAnimation(token, 'is-revealed');
    });
    target.mask.setAttribute('aria-label', game.hangman.mask(state));
    // Une erreur dessine une partie du bonhomme et fait trembler le mot.
    target.parts.forEach((part, index) => {
      const shown = index < state.wrong.length;
      part.classList.toggle('is-shown', shown);
    });
    if (state.wrong.length > target.wrong.length) {
      replayAnimation(target.figure, 'is-hurt');
      replayAnimation(target.mask, 'is-shaken');
    }
    for (const [letter, button] of target.letters) {
      const found = state.found.includes(letter);
      const wrong = state.wrong.includes(letter);
      button.disabled = found || wrong || state.outcome !== null;
      button.classList.toggle('is-found', found);
      button.classList.toggle('is-wrong', wrong);
      if (wrong && !target.wrong.includes(letter)) replayAnimation(button, 'is-shaken');
      if (found && !target.found.includes(letter)) replayAnimation(button, 'is-selected');
    }
    target.found = state.found.slice();
    target.wrong = state.wrong.slice();
    bodyEl.classList.toggle('is-over', state.outcome !== null);
  }

  function guessHangmanView(letter) {
    const next = game.hangman.guess(ensureState('pendu'), letter);
    if (next === null) return;
    states.pendu = next;
    views.pendu.patch(next);
    updateScore();
  }

  /* ---------- Simon ---------- */

  function mountSimon() {
    const grid = document.createElement('div');
    grid.className = 'chat-game-simon';
    grid.setAttribute('role', 'group');
    grid.setAttribute('aria-label', 'Pastilles Simon');
    const pads = [];
    for (let index = 0; index < game.simon.PADS; index++) {
      const pad = document.createElement('button');
      pad.type = 'button';
      pad.className = `chat-game-simon-pad chat-game-simon-pad-${index}`;
      pad.style.setProperty('--i', String(index));
      pad.setAttribute('aria-label', `Pastille ${index + 1}`);
      pad.addEventListener('click', () => simonClick(index));
      grid.append(pad);
      pads.push(pad);
    }
    bodyEl.append(grid);
    refs.simon = { grid, pads, locked: true };
    patchSimon(ensureState('simon'));
    // La séquence est montrée dès l'ouverture, l'utilisateur reproduit ensuite.
    setTimer(playSimon, SIMON_STEP_MS);
  }

  function patchSimon(state) {
    const target = refs.simon;
    if (!target) return;
    target.pads.forEach((pad, index) => {
      pad.disabled = state.outcome !== null;
      pad.setAttribute('aria-label', `Pastille ${index + 1}`);
    });
    bodyEl.classList.toggle('is-over', state.outcome !== null);
  }

  function playSimon() {
    const state = ensureState('simon');
    const target = refs.simon;
    if (!target || state.outcome !== null) return;
    target.locked = true;
    for (const pad of target.pads) pad.classList.add('is-locked');
    state.sequence.forEach((padIndex, position) => {
      setTimer(() => flashSimon(padIndex), position * SIMON_STEP_MS);
    });
    setTimer(() => {
      if (!refs.simon) return;
      refs.simon.locked = false;
      for (const pad of refs.simon.pads) pad.classList.remove('is-locked');
    }, state.sequence.length * SIMON_STEP_MS + 100);
  }

  function flashSimon(padIndex) {
    const target = refs.simon;
    if (!target || !target.pads[padIndex]) return;
    const pad = target.pads[padIndex];
    pad.classList.add('is-lit');
    setTimer(() => pad.classList.remove('is-lit'), SIMON_LIGHT_MS);
  }

  function simonClick(padIndex) {
    const target = refs.simon;
    // Pendant la lecture, les clics sont ignorés : c'est l'IA qui joue.
    if (!target || target.locked) return;
    const result = game.simon.input(ensureState('simon'), padIndex, rng);
    if (result === null) return;
    flashSimon(padIndex);
    states.simon = result.state;
    views.simon.patch(result.state);
    updateScore();
    if (result.status === 'lost') {
      // Mauvaise pastille : la grille tremble et se désature.
      replayAnimation(target.grid, 'is-failed');
    } else if (result.status === 'round' && result.state.outcome === null) {
      // Séquence reproduite : la grille salue le tour suivant.
      replayAnimation(target.grid, 'is-round');
      setTimer(playSimon, SIMON_STEP_MS);
    }
  }

  /* ---------- Tap the dot ---------- */

  function mountTap(state) {
    const arena = document.createElement('div');
    arena.className = 'chat-game-tap';
    const dot = document.createElement('button');
    dot.type = 'button';
    dot.className = 'chat-game-tap-dot';
    dot.setAttribute('aria-label', 'Cible');
    dot.addEventListener('click', tapClick);
    arena.append(dot);
    bodyEl.append(arena);
    refs.tap = { arena, dot };
    patchTap(state);
    scheduleTapExpiry();
  }

  function patchTap(state) {
    const target = refs.tap;
    if (!target) return;
    const moved = target.target !== state.target;
    target.target = state.target;
    target.dot.style.left = `${state.target.x * 100}%`;
    target.dot.style.top = `${state.target.y * 100}%`;
    target.dot.disabled = state.outcome !== null;
    target.arena.classList.toggle('is-over', state.outcome !== null);
    // L'anneau se vide sur la durée restante : la cible change de place et de
    // durée, l'animation doit donc redémarrer sur le même nœud.
    target.dot.style.setProperty('--chat-game-tap-left', `${Math.max(0, state.target.expiresAt - Date.now())}ms`);
    target.dot.style.animation = 'none';
    void target.dot.offsetWidth;
    target.dot.style.animation = '';
    if (moved) replayAnimation(target.dot, 'is-appearing');
  }

  /** Éclat éphémère à l'endroit touché : il se retire de lui-même. */
  function burstTap(target) {
    const arena = refs.tap && refs.tap.arena;
    if (!arena || !target) return;
    const burst = document.createElement('span');
    burst.className = 'chat-game-tap-burst';
    burst.setAttribute('aria-hidden', 'true');
    burst.style.left = `${target.x * 100}%`;
    burst.style.top = `${target.y * 100}%`;
    burst.addEventListener('animationend', () => burst.remove());
    arena.append(burst);
  }

  /** La cible expirée compte comme un raté (trois ratés terminent la série). */
  function scheduleTapExpiry() {
    const state = ensureState('tap');
    if (state.outcome !== null) return;
    setTimer(() => {
      const latest = ensureState('tap');
      if (latest.outcome !== null) return;
      const next = game.tap.miss(latest, Date.now(), rng);
      if (next === null) return;
      states.tap = next;
      views.tap.patch(next);
      const arena = refs.tap && refs.tap.arena;
      if (arena) replayAnimation(arena, 'is-missed');
      updateScore();
      scheduleTapExpiry();
    }, Math.max(0, state.target.expiresAt - Date.now()) + 20);
  }

  function tapClick() {
    clearTimers();
    const state = ensureState('tap');
    const from = state.target;
    const next = game.tap.hit(state, Date.now(), rng);
    if (next === null) return;
    states.tap = next;
    views.tap.patch(next);
    if (next.hits > state.hits) burstTap(from);
    else if (refs.tap) replayAnimation(refs.tap.arena, 'is-missed');
    updateScore();
    scheduleTapExpiry();
  }

  /* ---------- Vues par jeu ---------- */

  const views = {
    '2048': {
      hint: 'Flèches du clavier ou pad : assemble les tuiles.',
      mount: mount2048,
      patch: patch2048,
      score: (state) => (state.over ? `Bloqué · score ${state.score}` : `Score ${state.score}`),
    },
    puissance4: {
      hint: 'Clique une colonne, l’IA répond. Aligne quatre jetons.',
      mount: mountP4,
      patch: patchP4,
      score: (state) => {
        if (state.outcome === game.p4.HUMAN) return 'Tu gagnes';
        if (state.outcome === game.p4.AI) return 'L’IA gagne';
        if (state.outcome === 'draw') return 'Match nul';
        return 'À toi de jouer';
      },
    },
    pendu: {
      hint: 'Six erreurs maximum avant que le mot ne soit perdu.',
      mount: mountHangman,
      patch: patchHangman,
      score: (state) => {
        if (state.outcome === 'won') return 'Trouvé';
        if (state.outcome === 'lost') return 'Perdu';
        return `Erreurs ${state.wrong.length}/${game.hangman.MAX_WRONG}`;
      },
    },
    simon: {
      hint: 'Reproduis la séquence lumineuse, elle s’allonge à chaque tour.',
      mount: mountSimon,
      patch: patchSimon,
      score: (state) => (state.outcome === 'lost' ? `Perdu · série ${state.round}` : `Série ${state.round}`),
    },
    tap: {
      hint: 'Tape la cible avant qu’elle ne disparaisse : trois ratés et la série s’arrête.',
      mount: mountTap,
      patch: patchTap,
      score: (state) => `${state.hits} réussies · ${state.misses} ratées`,
    },
  };

  /* ---------- Onglet masqué ---------- */

  function onVisibilityChange() {
    if (card === null || card.hidden) return;
    if (document.visibilityState === 'hidden') {
      // Une attente en arrière-plan ne doit pas coûter une cible au tap ni
      // casser une séquence de Simon : on suspend les timers de jeu.
      clearTimers();
      return;
    }
    if (current === 'tap') {
      const state = ensureState('tap');
      if (state.outcome === null) state.target.expiresAt = Date.now() + game.tap.TIMEOUT_MS;
    }
    renderActive();
  }

  root.ChatGameView = {
    mount,
    open,
    close,
    toggle,
    isOpen,
    isDismissed,
    selectGame,
    restart,
    render: renderActive,
  };
})(typeof self !== 'undefined' ? self : globalThis);
