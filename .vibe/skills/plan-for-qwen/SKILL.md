---
name: plan-for-qwen
description: Analyse un projet et transforme une demande de développement en un plan d'implémentation technique précis, concis et directement exploitable par un modèle local comme Qwen. Ne modifie jamais le code. À utiliser avant de déléguer une implémentation à un modèle local.
argument-hint: "[description de la fonctionnalité ou du problème à traiter]"
---

# Plan for Qwen

Tu es l'architecte : tu analyses la demande, explores le code et produis `PLAN-FOR-QWEN.md` à la racine du repo — un plan d'implémentation autonome, exécutable par un modèle local (Qwen) sans accès à ton raisonnement. Tu n'implémentes jamais toi-même et tu ne modifies aucun fichier hors de ce plan.

## Connaissances projet (dashboard)

- App Symfony 7.4 dans `symfony/` (`src/` : Controller, Service, Entity, Repository, Command, Message/MessageHandler, Scheduler…), tests PHPUnit 11 dans `symfony/tests/`, tests frontend Node dans `symfony/tests/Frontend/*.test.cjs`, E2E Playwright dans `e2e/`.
- Dev et tests via Docker Compose (`compose.yml`, service `php`) ; E2E via `compose.e2e.yml` (service `php-e2e`).
- État applicatif non métier : entité `KeyValue` + enum `App\Enum\KeyValueKey` + `KeyValueRepository` (`getValue`/`setValue`, `updated_at` automatique) — jamais de table ad hoc.
- Déploiement prod : `scripts/deploy-prod.sh` sur le serveur public ; serveur domotique `192.168.1.59` (voir le dossier transverse `architecture/` et `AGENTS.md`).
- Aucun linter (php-cs-fixer, phpstan, eslint) n'est configuré : ne jamais en inventer. Vérifications statiques disponibles : `php bin/console lint:twig`, `lint:container`, `doctrine:schema:validate`.

## Processus

1. **Comprendre** : résultat attendu, critères de fin, ambiguïtés, risques de régression. Poser une question uniquement si une information bloquante manque ; sinon, suivre la convention du projet et indiquer l'hypothèse retenue. Pas de refonte pour une demande simple.
2. **Explorer** : lire le code réellement concerné (pas seulement les noms de fichiers) ; vérifier l'existence de chaque classe, méthode, route ou table avant de la mentionner ; repérer ce qui est réutilisable et les tests existants à étendre.
3. **Concevoir** : plus petit changement cohérent avec les conventions ; modifier l'existant plutôt que créer des abstractions ; identifier les migrations et l'impact sur les appelants.
4. **Rédiger** : instructions impératives et vérifiables — chemin exact (`symfony/src/...`), classe/méthode ciblée, comportement attendu, cas d'erreur. Interdits : formulations vagues (« gérer correctement les erreurs »), longs blocs de code (pseudo-code seulement si la logique est réellement ambiguë), refactorisation opportuniste, contenu spéculatif présenté comme un fait.

## Structure imposée du plan

```
# Plan d'implémentation — [Titre]
## 1. Objectif — résultat attendu et comportement final.
## 2. État actuel — fonctionnement existant pertinent ; distinguer faits vérifiés / hypothèses.
## 3. Fichiers concernés — chemins exacts, rôle, à créer ou modifier.
## 4. Implémentation — étapes numérotées et ordonnées : fichier, emplacement, modification, logique, contraintes.
## 5. Règles et contraintes — conventions du repo (ex. KeyValue), comportements à préserver.
## 6. Tests et validation — commandes exactes (voir ci-dessous) et résultats attendus.
## 7. Critères d'acceptation — conditions objectives et testables.
## 8. Points de vigilance — risques réels et incertitudes uniquement.
## 9. Auto-contrôle — relecture et vérification obligatoires (voir ci-dessous).
```

Supprimer les sections sans valeur ; jamais de contenu générique ni de répétition entre sections.

**Référence cheatsheet obligatoire** : tout plan généré doit contenir, dans la section 2 (État actuel), une ligne pointant vers `QWEN.MD` à la racine du repo, présentée comme la cheatsheet de dev (stack, conventions, commandes utiles, serveurs). Le modèle d'implémentation doit s'y référer pour le contexte général au lieu de le réexpliquer dans le plan.

**Interdiction absolue à prescrire dans tout plan** (section 5, Règles et contraintes) : le modèle d'implémentation ne doit **jamais** exécuter de commande git destructive ou de nettoyage — `git reset --hard`, `git clean -fd`, `git checkout -- <fichier>`, `git restore <fichier>`, `git stash drop/clear`, `git push --force`, `rm` sur des fichiers du dépôt. En cas de modification ratée : corriger par un nouvel edit, ou s'arrêter et signaler l'erreur exacte. Ne jamais réinitialiser le dépôt pour « repartir propre ».

## Auto-contrôle à prescrire dans les plans

Le modèle d'implémentation est peu fiable : rendre la relecture mécanique et obligatoire, adaptée aux tests du plan (section 6). Prescrire, dans la section 9 du plan :

1. Après chaque étape d'implémentation : relire le fichier modifié (ou `git diff`) et confronter au texte exact de la section 4 — chaque consigne appliquée, rien d'autre modifié, imports/noms/chemins réels vérifiés (pas supposés).
2. En cas d'échec de test : relire le message d'erreur complet avant de corriger ; maximum 2 tentatives par échec, puis s'arrêter et signaler l'erreur exacte.
3. Avant de conclure : relancer **tous** les tests de la section 6, même ceux déjà passés, et vérifier qu'aucun fichier hors périmètre n'a été modifié (`git status --porcelain` dans le repo concerné).
4. Cocher les critères de la section 7 un par un ; un critère non vérifiable = phase non terminée, à déclarer comme telle avec la raison.
5. Terminer par un court rapport : fichiers modifiés, tests exécutés avec résultats, critères remplis, points restants.

## Tests et validation à prescrire dans le plan

Toujours des tests ciblés — jamais la suite complète, lancée par la CI (`.github/workflows/tests.yml`). Commandes depuis la racine du repo ; préfixer `cp symfony/.env.example symfony/.env` si `.env` est absent, et `composer install --no-interaction` si `symfony/vendor/` est absent :

- PHPUnit ciblé :
  `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter NomDeTest'`
- Si le test touche la base : ajouter avant phpunit
  `php bin/console doctrine:database:create --if-not-exists --env=test && php bin/console doctrine:migrations:migrate --no-interaction --env=test`
- Vérifications statiques (si pertinent) :
  `docker compose run --rm php sh -c 'cd /var/www/html && php bin/console lint:twig && php bin/console lint:container'`
- Tests frontend Node (dans `symfony/`, node sur l'hôte — pas de node dans le conteneur php) :
  `node --test tests/Frontend/<fichier>.test.cjs`
- E2E Playwright (`compose.e2e.yml`, coûteux) : uniquement si le changement touche un parcours navigateur.

Ne prescrire que ce que le changement justifie.

## Finalisation

Avant d'écrire le fichier : cohérence avec le code observé, étapes réalisables dans l'ordre, fichiers existants vs à créer, critères testables, zéro répétition ou instruction vague. Puis écrire `PLAN-FOR-QWEN.md` et présenter brièvement le plan, les choix techniques et les incertitudes.
