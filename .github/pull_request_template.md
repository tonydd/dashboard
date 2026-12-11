## Ce que change cette PR

<!-- Une ou deux phrases : comportement modifié, pas la liste des fichiers. -->

## Prompts du LLM local et cache KV

Concerne toute modification de `symfony/src/Service/Chat/` ou d'un prompt envoyé au middleware local.

- [ ] Aucun prompt système modifié
- [ ] Prompt système modifié : il reste **constant par mode** (aucune valeur qui dépend du tour, de la conversation, de l'horloge ou de l'utilisateur)
- [ ] Tout contenu variable ajouté va en **fin du message user** courant, avec un libellé explicite
- [ ] `PromptCacheStabilityTest` à jour (liste blanche des placeholders par fichier) et vert
- [ ] Ligne correspondante de `~/Workspace/architecture/docs/audits/kv-cache-appels-inventaire.md` mise à jour si un mode change de nature

Règle complète : `docs/PROMPT_CACHE.md`.

## Vérifications

- [ ] Test ciblé : `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter …'` — résultat : …
- [ ] `php bin/console lint:container` si des services changent
- [ ] Suites complètes laissées à la CI (`.github/workflows/tests.yml`)
- [ ] Documentation à jour (`AGENTS.md`, `docs/…`) — un fait, un endroit

## Déploiement

Production déployée manuellement par le propriétaire (`scripts/deploy-prod.sh` sur public-server) : cette PR ne déclenche aucun déploiement.
