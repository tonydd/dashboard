const { test, expect } = require('@playwright/test');

// La pile E2E fait tourner un vrai worker Messenger + bus Valkey : la
// génération chat est asynchrone et streamée, comme en production. Le stub du
// middleware émet des tokens espacés : ces tests vérifient que la page
// affiche la réponse PROGRESSIVEMENT (régression du flux « rien puis tout
// d'un coup ») et qu'un rechargement de page se ré-attache au flux.

// Une conversation fraîchement créée est la plus récente : la page /chat la
// sélectionne automatiquement au chargement (pickInitialConversation).
async function createConversation(context) {
  const response = await context.request.post('/api/chat/conversations');
  expect(response.ok()).toBeTruthy();
  return (await response.json()).id;
}

async function deleteConversation(context, id) {
  await context.request.delete(`/api/chat/conversations/${id}`);
}

test.describe('chat streaming', () => {
  test('changer de conversation pendant une génération ne casse pas le flux', async ({ page, context }) => {
    const generatingId = await createConversation(context);
    const otherId = await createConversation(context);
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    try {
      await page.goto('/chat');
      // Conversation explicite (deux conversations neuves ont des titres
      // identiques et des updatedAt proches).
      await page.locator(`li[data-conversation-id="${generatingId}"] button`).click();
      // Le bloc de suggestions masqué ne doit pas laisser de bande vide.
      await expect(page.locator('[data-chat-similar]')).toBeHidden();

      await page.locator('[data-chat-input]').fill('Question e2e bascule');
      await page.locator('[data-chat-send]').click();
      // Le brouillon est consommé dès l'envoi, pas à la fin de la génération.
      await expect(page.locator('[data-chat-input]')).toHaveValue('');
      await expect(page.locator('.chat-typing')).toHaveCount(1, { timeout: 15_000 });

      // Bascule vers l'autre conversation : elle ne doit rien hériter du flux.
      await page.locator(`li[data-conversation-id="${otherId}"] button`).click();
      await expect(page.locator('.chat-empty')).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('.chat-typing')).toHaveCount(0);
      await expect(page.locator('.chat-progress')).toHaveCount(0);

      // Retour : le flux se ré-attache et la réponse se termine normalement.
      await page.locator(`li[data-conversation-id="${generatingId}"] button`).click();
      await expect(page.locator('.chat-typing')).toHaveCount(1, { timeout: 15_000 });
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse e2e complète', { timeout: 40_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 40_000 });
      await expect(page.locator('.chat-typing')).toHaveCount(0);
      expect(pageErrors, `erreurs JS : ${pageErrors.join(' | ')}`).toEqual([]);
    } finally {
      await deleteConversation(context, generatingId);
      await deleteConversation(context, otherId);
    }
  });


  test('la réponse apparaît progressivement puis se termine', async ({ page, context }) => {
    const conversationId = await createConversation(context);
    try {
      await page.goto('/chat');
      await page.locator('[data-chat-input]').fill('Question e2e progressive');
      await page.locator('[data-chat-send]').click();

      // Barre de progression visible pendant la génération.
      await expect(page.locator('.chat-progress-label').first()).toBeVisible({ timeout: 15_000 });

      // Journal d'étapes : les étapes franchies restent affichées, marquées
      // « terminé », et les liens consultés apparaissent dès la sortie de
      // SearXNG, avant la synthèse.
      await expect(page.locator('.chat-progress-step.is-done').first()).toContainText('terminé', { timeout: 20_000 });
      await expect(page.locator('.chat-progress-links a').first()).toHaveAttribute(
        'href',
        /e2e\.example/,
        { timeout: 20_000 },
      );

      // Le texte doit croître AVANT la fin de la génération : au moins une
      // mesure intermédiaire plus petite que la suivante (affichage progressif).
      const lengths = [];
      for (let i = 0; i < 25; i++) {
        await page.waitForTimeout(400);
        const bubble = page.locator('.chat-bubble-assistant').last();
        if ((await bubble.count()) === 0) {
          lengths.push(-1);
          continue;
        }
        // L'accusé de réception « mode local » (p.chat-notice) est affiché en
        // tête de la bulle : le compter reviendrait à mesurer une réponse déjà
        // longue alors que seule la synthèse doit croître.
        lengths.push(await bubble.evaluate((element) => {
          const notice = element.querySelector('.chat-notice');
          return (element.textContent || '').replace(notice ? notice.textContent : '', '').trim().length;
        }));
        if (lengths[lengths.length - 1] > 60) break;
      }
      const positives = lengths.filter((l) => l > 0);
      expect(positives.length, `la bulle doit afficher du texte pendant le flux (${lengths})`).toBeGreaterThan(1);
      expect(
        positives.some((l, i) => positives[i + 1] > l),
        `le texte doit croître progressivement (${lengths})`,
      ).toBeTruthy();

      // Fin : réponse complète rendue en markdown avec sa source. La réponse
      // streamée continue après l'apparition du préfixe : les assertions de
      // fin attendent la fin réelle du flux (timeout large).
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse e2e complète', { timeout: 30_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 30_000 });
      await expect(page.locator('.chat-sources a').first()).toContainText('Source E2E', { timeout: 30_000 });

      // Le tableau markdown de la réponse est rendu en tableau HTML (th/td).
      const table = page.locator('.chat-bubble-assistant table').last();
      await expect(table).toBeVisible();
      await expect(table.locator('th').first()).toContainText('Élément');
      await expect(table.locator('td').first()).toContainText('flux');
      await expect(table.locator('td').last()).toContainText('streamé');
    } finally {
      await deleteConversation(context, conversationId);
    }
  });

  test('un rechargement de page se ré-attache à la génération en cours', async ({ page, context }) => {
    const conversationId = await createConversation(context);
    try {
      await page.goto('/chat');
      await page.locator('[data-chat-input]').fill('Question e2e reprise');
      await page.locator('[data-chat-send]').click();
      // La génération démarre (tokens espacés de ~400 ms par le stub).
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse', { timeout: 15_000 });

      // Rechargement brutal : la page doit retrouver le flux (ré-attachement
      // via le relais SSE) et afficher la fin de la réponse sans action.
      await page.reload();
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('démonstration du flux', { timeout: 30_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 30_000 });
    } finally {
      await deleteConversation(context, conversationId);
    }
  });

  test('le bouton Stop annule réellement la génération', async ({ page, context }) => {
    const conversationId = await createConversation(context);
    try {
      await page.goto('/chat');
      await page.locator('[data-chat-input]').fill('Question e2e stop');
      await page.locator('[data-chat-send]').click();

      // La génération stream : du texte partiel apparaît (tokens espacés
      // de ~400 ms par le stub, la réponse complète met ~9 s).
      await expect(page.locator('.chat-progress-label').first()).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse', { timeout: 15_000 });

      // Stop : le bouton Envoyer est devenu Stop (même bouton).
      await page.locator('[data-chat-send]').click();

      // Le worker détecte l'annulation à son prochain point d'émission,
      // persiste le texte partiel puis publie « stopped » : la page affiche
      // l'état final (statut arrêtée, progression disparue).
      await expect(page.locator('[data-chat-status]')).toContainText('Génération arrêtée', { timeout: 20_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 20_000 });

      // Côté serveur : annulation réelle — statut stopped avec le texte
      // partiel conservé, flux interrompu avant sa fin.
      let last = null;
      for (let i = 0; i < 20; i++) {
        const response = await context.request.get(`/api/chat/conversations/${conversationId}`);
        const data = await response.json();
        last = data.messages[data.messages.length - 1];
        if (last.status === 'stopped' && (last.content || '').length > 0) break;
        await page.waitForTimeout(500);
      }
      expect(last.role).toBe('assistant');
      expect(last.status).toBe('stopped');
      expect((last.content || '').length).toBeGreaterThan(0);
      expect(last.content).not.toContain('streamé', 'la génération ne doit pas être menée à son terme');

      // Le verrou de génération est libéré : un nouvel envoi part immédiatement
      // et se termine normalement.
      await page.locator('[data-chat-input]').fill('Question e2e après stop');
      await page.locator('[data-chat-send]').click();
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse e2e complète', { timeout: 30_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 30_000 });
    } finally {
      await deleteConversation(context, conversationId);
    }
  });
  test('le jeu de l’attente s’ouvre pendant la génération et reste ouvert', async ({ page, context }) => {
    const conversationId = await createConversation(context);
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.message));
    try {
      await page.goto('/chat');
      // Carte construite mais pas affichée tant qu'aucune génération ne court.
      await expect(page.locator('[data-chat-game]')).toHaveCount(0);

      await page.locator('[data-chat-input]').fill('Question e2e jeu');
      await page.locator('[data-chat-send]').click();

      // La carte apparaît dès l'envoi du message ; elle est présente tant que
      // la réponse s'écrit, sans attendre le premier événement du flux.
      await expect(page.locator('[data-chat-game]')).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('[data-chat-game-invite]')).toHaveText('Un petit jeu en attendant votre réponse ?');
      // 2048 par défaut : seize cases et un pad de quatre flèches.
      await expect(page.locator('.chat-game-cell')).toHaveCount(16);
      await expect(page.locator('.chat-game-pad-btn')).toHaveCount(4);

      // Une flèche déplace réellement des tuiles (le jeu est jouable pendant
      // que la réponse s'écrit).
      const before = await page.locator('.chat-game-grid-2048').innerText();
      await page.locator('.chat-game-pad-btn-left').click();
      await expect(page.locator('.chat-game-grid-2048')).not.toHaveText(before, { timeout: 5_000 });

      // Le sélecteur change de jeu sans refermer la carte.
      await page.locator('[data-chat-game-tab="puissance4"]').click();
      await expect(page.locator('.chat-game-p4-col')).toHaveCount(7);
      await page.locator('.chat-game-p4-col').nth(3).click();
      // Le jeton humain et la réponse de l'IA sont posés.
      await expect(page.locator('.chat-game-p4-cell.is-human')).toHaveCount(1);
      await expect(page.locator('.chat-game-p4-cell.is-ai')).toHaveCount(1);

      // Les autres jeux se montent sans erreur : sélecteur, puis partie conservée.
      await page.locator('[data-chat-game-tab="pendu"]').click();
      await expect(page.locator('.chat-game-letter')).toHaveCount(26);
      await expect(page.locator('.chat-game-mask')).toContainText('_');
      // Le bonhomme a six parties, toutes masquées tant qu'aucune erreur n'est faite.
      await expect(page.locator('.chat-game-gallows-part')).toHaveCount(6);
      await expect(page.locator('.chat-game-gallows-part.is-shown')).toHaveCount(0);
      await page.locator('[data-chat-game-tab="simon"]').click();
      await expect(page.locator('.chat-game-simon-pad')).toHaveCount(4);
      await page.locator('[data-chat-game-tab="tap"]').click();
      await expect(page.locator('.chat-game-tap-dot')).toBeVisible();
      await page.locator('[data-chat-game-tab="puissance4"]').click();
      await expect(page.locator('.chat-game-p4-cell.is-human')).toHaveCount(1);

      // Fin de génération : la carte reste ouverte, c'est l'utilisateur qui ferme.
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse e2e complète', { timeout: 40_000 });
      await expect(page.locator('[data-chat-game]')).toBeVisible();

      await page.locator('[data-chat-game-close]').click();
      await expect(page.locator('[data-chat-game]')).toHaveCount(0);

      // Le bouton d'en-tête rouvre la carte avec la partie en cours.
      await page.locator('[data-chat-game-toggle]').click();
      await expect(page.locator('.chat-game-p4-cell.is-human')).toHaveCount(1);
      expect(pageErrors, `erreurs JS : ${pageErrors.join(' | ')}`).toEqual([]);
    } finally {
      await deleteConversation(context, conversationId);
    }
  });

  test('le texte streamé reste visible pendant la génération et le suivi reprend après remontée', async ({ page, context }) => {
    const conversationId = await createConversation(context);
    try {
      // Petit viewport : la réponse complète déborde vraiment du fil.
      await page.setViewportSize({ width: 1000, height: 420 });
      await page.goto('/chat');
      // Une seule génération par utilisateur côté serveur : le verrou de la
      // génération du test précédent peut n'être relâché qu'après son « done ».
      // Un envoi refusé retire sa bulle temporaire ; on réessaie dans ce cas.
      const bubble = page.locator('.chat-bubble-assistant').last();
      for (let i = 0; i < 10; i++) {
        await page.locator('[data-chat-input]').fill('Question e2e suivi');
        await page.locator('[data-chat-send]').click();
        const started = await bubble
          .waitFor({ state: 'visible', timeout: 3_000 })
          .then(() => page.waitForTimeout(1_500).then(() => bubble.isVisible()))
          .catch(() => false);
        if (started) break;
        await page.waitForTimeout(1_000);
      }

      // Du texte streamé apparaît dans la bulle (tokens espacés de ~400 ms).
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse', { timeout: 15_000 });

      // Vérifie que le bas de la dernière bulle assistant est DANS la zone
      // visible de la liste des messages (non-régression : le texte ne doit
      // pas rester caché sous le bas de l'écran pendant la génération).
      const messages = page.locator('.chat-messages');
      // Le bas de la bulle porte le texte le plus récent : c'est lui qui était
      // caché sous l'écran. Le haut de la bulle peut légitimement dépasser le
      // haut de la liste quand la réponse est plus haute que la zone visible.
      const assertBubbleBottomVisible = async (libellé) => {
        const bubbleBox = await bubble.boundingBox();
        const listBox = await messages.boundingBox();
        expect(bubbleBox, `${libellé} : bulle mesurable`).not.toBeNull();
        expect(listBox, `${libellé} : liste mesurable`).not.toBeNull();
        expect(
          bubbleBox.y + bubbleBox.height,
          `${libellé} : le bas de la bulle doit rester au-dessus du bas visible de la liste`,
        ).toBeLessThanOrEqual(listBox.y + listBox.height + 4);
        expect(
          bubbleBox.y + bubbleBox.height,
          `${libellé} : le bas de la bulle doit rester sous le haut visible de la liste`,
        ).toBeGreaterThan(listBox.y);
      };

      // Boucle courte : on attend que la bulle soit assez haute pour que le
      // suivi du bas soit réellement sollicité, sans timing serré.
      for (let i = 0; i < 15; i++) {
        await page.waitForTimeout(400);
        const box = await bubble.boundingBox();
        if (box && box.height > 100) break;
      }
      await assertBubbleBottomVisible('pendant le flux');

      // L'utilisateur remonte dans le fil : le suivi du bas se coupe et la
      // pastille « Nouveau texte » apparaît.
      await page.mouse.move(500, 200);
      await page.mouse.wheel(0, -600);
      await expect(page.locator('[data-chat-jump]')).toBeVisible({ timeout: 10_000 });

      // Cliquer la pastille ramène sur le message en cours : le suivi reprend,
      // la pastille disparaît et le bas de la bulle est de nouveau visible.
      await page.locator('[data-chat-jump]').click();
      await expect(page.locator('[data-chat-jump]')).toBeHidden({ timeout: 10_000 });
      await assertBubbleBottomVisible('après reprise du suivi');

      // Fin du flux, comme les autres tests.
      await expect(page.locator('.chat-bubble-assistant').last()).toContainText('Réponse e2e complète', { timeout: 40_000 });
      await expect(page.locator('.chat-progress')).toHaveCount(0, { timeout: 40_000 });
    } finally {
      await deleteConversation(context, conversationId);
    }
  });
});
