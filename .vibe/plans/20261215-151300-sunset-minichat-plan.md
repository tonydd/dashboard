# Sunset du minichat + de la distillation lfm3-distill — plan d'implémentation exécutable tel quel (v2)

- **Créé le** : 2026-12-15T15:13Z (UTC) — révisé v2 le 2026-12-15 (ajout du sunset de la distillation, voir §14 Revision)
- **Racine projet** : `/home/anthony/Workspace/dashboard` (repo `dashboard`, branche `main`, remote `git@github.com:tonydd/dashboard.git`)
- **Tâche** : supprimer le minichat (frontaux + backend `/api/chat` du dashboard) **et** le composant distillation `lfm3-distill`, + snapshot GitHub de `minichat-cli`
- **Statut** : Draft — awaiting user approval. **Aucune implémentation n'a été faite.**
- **Décisions de scope prises par l'opérateur (2026-12-15)** :
  1. On retire les frontaux (UI chat web du dashboard + clients `minichat-cli`), le backend `/api/chat` du dashboard, **et toute la distillation** (`src/Service/Distill/`, commandes `app:distill:*`, params `DISTILL_*`, contrat lfm3-distill) dont la raison d'être était d'améliorer le chat. Restent en place : le serveur LLM local sur home-server, le research-middleware, et le proxy IA Euro-Office (`/api/chat/office/*`, contrat `eurooffice-ai-plugin--dashboard--ai-proxy.md`).
  2. Le snapshot de `minichat-cli` va dans `.ignored/minichat-cli/` du repo dashboard et est **poussé sur GitHub** (push du commit snapshot pré-autorisé par la demande de l'opérateur ; tout autre push demandera une autorisation explicite).

## 0. Contraintes dures pour l'implémenteur

- Ne JAMAIS lire `.env` (seulement `.env.example` / `.env.test`), ne jamais afficher/commiter de secret. Le snapshot exclut `*.jks`, `keystore.properties`, `local.properties`, `.env*`, `*.apk`.
- Ne JAMAIS déployer, ne toucher à aucun serveur (home-server / public-server), pas de `sudo`, pas de SSH. Le déploiement prod et l'arrêt du timer `lfm3-distill.timer` sur public-server restent des actions manuelles du propriétaire (voir §10).
- Ne pas lancer les suites de tests complètes en local (PHPUnit complet, Playwright E2E) — CI GitHub s'en charge. Uniquement des tests ciblés (voir §8).
- Toute commande shell est préfixée par `snip --` (règle repo), ex. `snip -- git status`.
- Commit messages et chaînes user-facing en **français** (repo français).
- Ne pas supprimer les migrations ni les tables `chat_*` : on garde les données, on retire le code. Aucune migration destructive dans ce plan.
- Ne pas toucher à `Symfony\Component\Notifier\Message\ChatMessage` (classe du Notifier, pas le minichat).
- Ne pas toucher au Web Push (`WebPushSender`, VAPID, `ManualPushController`) : infrastructure partagée (caméra, collecteurs).
- Ne pas toucher aux migrations (`symfony/migrations/*` restent telles quelles, y compris celles qui parlent de chat/distill en commentaire).

## 1. Ce qui RESTE (ne pas supprimer)

Backend (déquialifié par contrat) :
- `symfony/src/Controller/ChatOfficeController.php` — endpoint `/api/chat/office/(chat/)?completions` consommé par le plugin Euro-Office.
- `symfony/src/Service/Chat/ChatOfficeCompletionsService.php`, `ChatMiddlewareClient.php` (client du middleware qui reste), `MistralApiClient.php` (backend « pro » office). Dans `ChatMiddlewareClient.php`, nettoyer seulement le commentaire de la ligne 74 qui mentionne la distillation.
- `symfony/src/Exception/ChatMiddlewareException.php`, `MistralApiException.php` (utilisées par le service office).
- `symfony/src/Enum/KeyValueKey.php` : garder le case `OfficeAiBackend` ; supprimer les 11 cases chat (voir §4.4).
- Env/params à garder : `RESEARCH_MIDDLEWARE_URL/TOKEN` (dev : tunnel SSH vers le vrai middleware home-server), `MISTRAL_API_KEY/MODEL`, `OFFICE_AI_TOKEN/BACKEND`.
- `security.yaml:45` (PUBLIC_ACCESS office) inchangé ; `security.yaml:46` (`^/api` → ROLE_VIEWER) inchangé.
- Tables `chat_conversation`, `chat_message`, `chat_user_profile` en base : conservées. Lignes KeyValue `chat_*` : conservées (nettoyage optionnel ultérieur, hors plan). Volume docker `distill_data` en prod : conservé (données), le code qui l'écrit disparaît.
- Web Push, SSE widgets solar/heating, `compose.yml`, `compose.prod.yml` (hors volume distill_data, §4.8), `compose.e2e.yml` (hors bloc chat, §4.7), `scripts/deploy-prod.sh` (hors bloc distill_data, §4.8), tout le reste de l'app (caméra, solaire, HA, notifications…).

## 2. Ce qui PART (résumé)

- Frontaux web minichat : `symfony/assets/chat.js`, `chatLogic.js`, `chatGame.js`, `chatGameView.js`, `styles/chat.css`, l'import `./chat.js` dans `app.js`, `templates/chat/`, `templates/dashboard/chat_admin.html.twig`, les liens « chat » dans 5 templates, les assets compilés `public/assets/chat-*.js`, `tests/Frontend/chat*.test.cjs`, `e2e/tests/chat.spec.js`.
- Backend `/api/chat` (sauf office) : `ChatController.php`, `ChatPageController.php`, `ChatAdminController.php`, tout `src/Service/Chat/` sauf les 3 fichiers du §1, `src/Service/Chat/MetaEngine/`, entités/repos chat, enum `ChatMessageLevel` + `ChatMessageRole`/`ChatMessageStatus`/`ChatContextScope`, messages Messenger chat + handlers, 4 messages + 4 handlers scheduler chat, 5 commandes chat, 2 exceptions chat, config associée, tests PHPUnit chat.
- Distillation : `src/Service/Distill/` (24 fichiers), `src/Command/Distill*.php` (5), `src/Exception/Distill*.php` (2), `tests/Service/Distill/` (7), params `DISTILL_*`/`OPENROUTER_*` de `services.yaml` + `.env.example`, bloc service `DistillSettings` de `services.yaml`, `docs/DISTILLATION.md`, `compose.llm.yml`, `Docker/llm/` (Dockerfile, middleware_stub.py, models/), `scripts/fetch-llm-model.sh`, le mount + volume `distill_data` de `compose.prod.yml`, le bloc `distill_data` de `scripts/deploy-prod.sh`.
- `~/Workspace/minichat-cli` : snapshot dans `.ignored/minichat-cli/` puis suppression du repo standalone en toute fin (optionnel, §10).

## 3. Étape 0 — Snapshot GitHub de minichat-cli (FAIRE EN PREMIER, avant toute suppression)

1. Éditer `/home/anthony/Workspace/dashboard/.gitignore` : après la ligne `.ignored/*` (ligne 16), ajouter :
   ```
   !.ignored/minichat-cli/
   ```
   (sinon le contenu reste ignoré et ne partirait pas sur GitHub).
2. Copier les sources (NE PAS copier `.git` — un `.git` imbriqué ne serait commité que comme gitlink) :
   ```bash
   snip -- rsync -a \
     --exclude '.git' --exclude 'target' --exclude 'build' --exclude 'dist' \
     --exclude '.gradle' --exclude 'android/app/build' --exclude 'android/.gradle' \
     --exclude '*.apk' --exclude '*.aab' --exclude '*.jks' --exclude '*.keystore' \
     --exclude 'keystore.properties' --exclude 'local.properties' \
     --exclude '.env*' --exclude '*.log' --exclude '.idea' --exclude 'node_modules' \
     /home/anthony/Workspace/minichat-cli/ /home/anthony/Workspace/dashboard/.ignored/minichat-cli/
   ```
   `android/gradle.properties` ne contient que des clés `org.gradle.*`/`android.*`/`kotlin.*` (vérifié le 2026-12-15) : on le copie. Si une variable de signature y apparaissait, l'exclure.
3. Créer `.ignored/minichat-cli/SNAPSHOT.md` :
   ```markdown
   # Snapshot minichat-cli (2026-12-15)

   Copie figée du code source de `/home/anthony/Workspace/minichat-cli` (Rust :
   crates minichat-core / minichat-cli / minichat-gui + client Android), archivée
   ici avant le sunset du minichat. Repo d'origine supprimé ensuite ; sauvegarde
   offsite : `/home/anthony/Nextcloud/Logiciels/minichat-cli`.

   - Head au snapshot : commit `ca27df6` (branche `main`, 6 commits depuis `3270e64` du 2026-12-11)
   - Historique : `snip -- git -C /home/anthony/Workspace/minichat-cli log --oneline`
   - Exclus : `.git`, `target/`, `build/`, `dist/`, `.gradle/`, `*.apk`, `*.jks`,
     `keystore.properties`, `local.properties`, `.env*` (secrets de signature Android exclus).
   ```
4. Commit + push (pré-autorisé pour ce commit snapshot, branche `main`) :
   ```bash
   snip -- git -C /home/anthony/Workspace/dashboard add .gitignore .ignored/minichat-cli
   snip -- git -C /home/anthony/Workspace/dashboard commit -m "snapshot: archive des sources minichat-cli dans .ignored/ avant sunset du minichat

   Generated by Mistral Vibe.
   Co-Authored-By: Mistral Vibe <vibe@mistral.ai>"
   snip -- git -C /home/anthony/Workspace/dashboard push origin main
   ```
5. Vérifier sur GitHub (navigateur) que `.ignored/minichat-cli/crates/` est bien présent. Taille attendue ≈ 8–10 Mo. Ne PAS continuer les suppressions tant que ce n'est pas visible sur GitHub.

## 4. Étape 1 — Backend : suppressions et éditions

### 4.1 Supprimer (chemins relatifs à la racine du repo) :
```bash
snip -- git -C /home/anthony/Workspace/dashboard rm -q \
  symfony/src/Controller/ChatController.php \
  symfony/src/Controller/ChatPageController.php \
  symfony/src/Controller/ChatAdminController.php \
  symfony/src/Entity/ChatMessage.php \
  symfony/src/Entity/ChatConversation.php \
  symfony/src/Entity/ChatUserProfile.php \
  symfony/src/Repository/ChatMessageRepository.php \
  symfony/src/Repository/ChatConversationRepository.php \
  symfony/src/Repository/ChatUserProfileRepository.php \
  symfony/src/Enum/ChatMessageLevel.php \
  symfony/src/Enum/ChatMessageRole.php \
  symfony/src/Enum/ChatMessageStatus.php \
  symfony/src/Enum/ChatContextScope.php \
  symfony/src/Exception/ChatClientDisconnectedException.php \
  symfony/src/Exception/ChatGenerationStopped.php \
  symfony/src/Exception/DistillSourceException.php \
  symfony/src/Exception/DistillTeacherException.php \
  symfony/src/Message/GenerateChatReply.php \
  symfony/src/Message/SummarizeChatMessage.php \
  symfony/src/Message/ConsolidateDailyProfilesMessage.php \
  symfony/src/MessageHandler/GenerateChatReplyHandler.php \
  symfony/src/MessageHandler/SummarizeChatMessageHandler.php \
  symfony/src/MessageHandler/ConsolidateDailyProfilesHandler.php \
  symfony/src/Scheduler/Message/ChatMemorySweepMessage.php \
  symfony/src/Scheduler/Message/ChatDailyProfileMessage.php \
  symfony/src/Scheduler/Message/ChatStaleGenerationSweepMessage.php \
  symfony/src/Scheduler/Message/ChatConfigSyncMessage.php \
  symfony/src/Scheduler/Handler/ChatMemorySweepHandler.php \
  symfony/src/Scheduler/Handler/ChatDailyProfileHandler.php \
  symfony/src/Scheduler/Handler/ChatStaleGenerationSweepHandler.php \
  symfony/src/Scheduler/Handler/ChatConfigSyncHandler.php \
  symfony/src/Command/ChatSummarizeCommand.php \
  symfony/src/Command/ChatDefaultModeCommand.php \
  symfony/src/Command/ChatProfileDailyCommand.php \
  symfony/src/Command/ChatProfileImportCommand.php \
  symfony/src/Command/ChatConfigSyncCommand.php \
  symfony/src/Command/DistillRunCommand.php \
  symfony/src/Command/DistillFillCommand.php \
  symfony/src/Command/DistillCanaryCommand.php \
  symfony/src/Command/DistillInspectCommand.php \
  symfony/src/Command/DistillContextBuildCommand.php \
  symfony/src/Service/Chat/MetaEngine \
  symfony/src/Service/Distill \
  symfony/tests/E2E/middleware-stub.php
```
Puis vider `src/Service/Chat/` en ne gardant que les 3 fichiers du §1 :
```bash
snip -- bash -c 'cd /home/anthony/Workspace/dashboard/symfony/src/Service/Chat && ls | grep -v -e "^ChatMiddlewareClient.php$" -e "^ChatOfficeCompletionsService.php$" -e "^MistralApiClient.php$" | xargs -r git rm -q --'
```
(`ChatMessageLevel` est supprimé aussi : ses seuls consommateurs étaient des fichiers chat et `DistillRunner`, tous supprimés.)

### 4.2 `symfony/src/Scheduler/ScheduleProvider.php`
Supprimer les 4 lignes `RecurringMessage` chat (`ChatMemorySweepMessage`, `ChatDailyProfileMessage` + son commentaire, `ChatStaleGenerationSweepMessage`, `ChatConfigSyncMessage` + son commentaire) et les 4 `use App\Scheduler\Message\Chat*Message;`.

### 4.3 `symfony/config/packages/messenger.yaml`
Dans `routing:`, supprimer les 3 lignes `App\Message\GenerateChatReply: async`, `App\Message\SummarizeChatMessage: async`, `App\Message\ConsolidateDailyProfilesMessage: async` (+ son commentaire de 2 lignes). Garder `Symfony\Component\Notifier\Message\ChatMessage: async`.

### 4.4 `symfony/src/Enum/KeyValueKey.php`
Supprimer les cases `ChatProUsage`, `ChatPriorityEngines`, `ChatReplyLength`, `ChatReplyLengthProfiles`, `ChatShoppingLevels`, `ChatMetaEngines`, `ChatLlmProfiles`, `ChatDefaultModes`, `ChatReplyTokensRolling`, `ChatThroughputStats`, `ChatStageTimings` (lignes 29-39). Garder `OfficeAiBackend`.

### 4.5 `symfony/config/services.yaml`
- Parameters : supprimer `chatStreamKeyPrefix`, `chatStreamKeyPrefixDefault`, `testRelayPollSeconds`, `testRelayHeartbeatSeconds`, `testRelayStateCheckSeconds` (+ commentaires), **et tout le bloc distillation** : du commentaire `# Distillation nocturne` jusqu'à `distillContextMaxTokens` inclus (cela couvre `distillEnabled`…`distillContextMaxTokens`, `openRouterApiKeyDefault`/`openRouterApiKey`, `distillOutputDir`, `distillStateDir`, `distillSourceDatabaseUrl`, etc.). Garder `researchMiddleware*`, `mistral*`, `officeAi*`.
- Services : supprimer les blocs `App\Service\Chat\ChatEventBus: '@App\Service\Chat\ValkeyChatEventBus'`, `App\Service\Chat\MetaEngine\ChatMetaEngineRegistry` (+ commentaire), `App\Service\Chat\MetaEngine\SiteScopedSearch`, `App\Service\Chat\ValkeyChatEventBus`, **et tout le bloc `App\Service\Distill\DistillSettings`** (avec sa grande liste `sensitive_keywords`). Garder `app.valkey`, la session Redis, etc.
- Vérifier : `snip -- rg -n -i "chat|distill|openrouter" /home/anthony/Workspace/dashboard/symfony/config/services.yaml` ne doit plus montrer que des références office/middleware/mistral.

### 4.6 `symfony/src/Controller/AdminUserController.php:150`
Remplacer le message flash par : `'Utilisateur « %s » supprimé (appareils de confiance révoqués).'`

### 4.7 `compose.e2e.yml`
Supprimer : le bloc commentaire+env chat (lignes ~33-49 : `CHAT_STREAM_KEY_PREFIX`, `TEST_CHAT_EVENT_BUS`, `E2E_RELAY_*`), les lignes qui démarrent le stub `php -S 127.0.0.1:8090 tests/E2E/middleware-stub.php …` (~lignes 50 et 67), et les commentaires associés (~lignes 75-76). **Garder** le worker messenger et le Valkey (autres specs E2E, ex. notifications).

### 4.8 Distillation — fichiers compose/scripts/env
- `compose.prod.yml` : supprimer le mount `distill_data:/var/www/html/var/distill` (+ son commentaire, ~lignes 88-91) et la déclaration `distill_data:` dans `volumes:` (~ligne 217). Garder `apk_media` (app caméra) et les autres volumes.
- `scripts/deploy-prod.sh` : supprimer le bloc `echo "=== Volume de distillation (distill_data) ==="` + `compose exec … var/distill …` (~lignes 124-128).
- `symfony/.env.example` : supprimer le bloc distillation, lignes ~60-104 (`DISTILL_*` et `OPENROUTER_API_KEY` + commentaires).
- Supprimer : `compose.llm.yml`, `Docker/llm/` (tout le répertoire : Dockerfile, middleware_stub.py, models/), `scripts/fetch-llm-model.sh`.
  Justification : cette stack LLM de dev servait à tester le pipeline chat local et le replay de distillation ; en dev, `RESEARCH_MIDDLEWARE_URL` pointe désormais sur le vrai middleware home-server via tunnel SSH (`-L 8090:127.0.0.1:8090`, cf. commentaire services.yaml), ce qui suffit pour les complétions office en backend « local ».

## 5. Étape 2 — Front

1. Supprimer :
   ```bash
   snip -- git -C /home/anthony/Workspace/dashboard rm -q \
     symfony/assets/chat.js symfony/assets/chatLogic.js symfony/assets/chatGame.js symfony/assets/chatGameView.js \
     symfony/assets/styles/chat.css \
     symfony/templates/chat/index.html.twig \
     symfony/templates/dashboard/chat_admin.html.twig \
     symfony/tests/Frontend/chat.test.cjs symfony/tests/Frontend/chatGame.test.cjs \
     e2e/tests/chat.spec.js
   snip -- rmdir /home/anthony/Workspace/dashboard/symfony/templates/chat
   ```
2. `symfony/assets/app.js` : supprimer la ligne `import './chat.js';`.
3. Liens à supprimer dans les templates (retirer le `<a>`/bloc `path('dashboard_chat')` / `admin_chat_ia`) :
   - `symfony/templates/dashboard/status.html.twig:9`
   - `symfony/templates/dashboard/admin.html.twig:17` et `:39-40`
   - `symfony/templates/dashboard/trusted_devices.html.twig:8`
   - `symfony/templates/dashboard/notifications.html.twig:8`
   - `symfony/templates/dashboard/admin_users.html.twig:75` (note « suppression des conversations »)
4. CSS partagé : retirer les blocs à sélecteurs `.chat-*`/chat-game de `symfony/assets/styles/dashboard.css` et `admin.css` (`snip -- rg -n "chat" symfony/assets/styles/` pour les localiser ; ne toucher à aucun sélecteur non-chat).
5. Assets compilés : supprimer les 4 fichiers `symfony/public/assets/chat-*.js`, puis :
   ```bash
   snip -- docker compose -f /home/anthony/Workspace/dashboard/compose.yml exec php php bin/console asset-map:compile
   snip -- rg -n "chat" /home/anthony/Workspace/dashboard/symfony/public/assets/manifest.json /home/anthony/Workspace/dashboard/symfony/public/assets/importmap.json
   ```
   → la dernière commande ne doit rien retourner.

## 6. Étape 3 — Tests à supprimer (garder les tests office)

```bash
snip -- git -C /home/anthony/Workspace/dashboard rm -q \
  symfony/tests/Controller/ChatControllerTest.php \
  symfony/tests/Controller/ChatAdminControllerTest.php \
  symfony/tests/Service/Chat \
  symfony/tests/Service/Distill \
  symfony/tests/MessageHandler/GenerateChatReplyHandlerTest.php \
  symfony/tests/MessageHandler/SummarizeChatMessageHandlerTest.php \
  symfony/tests/MessageHandler/ConsolidateDailyProfilesHandlerTest.php \
  symfony/tests/Scheduler/Handler/ChatMemorySweepHandlerTest.php \
  symfony/tests/Scheduler/Handler/ChatDailyProfileHandlerTest.php \
  symfony/tests/Scheduler/Handler/ChatStaleGenerationSweepHandlerTest.php \
  symfony/tests/Command/ChatSummarizeCommandTest.php \
  symfony/tests/Command/ChatDefaultModeCommandTest.php \
  symfony/tests/Command/ChatProfileImportCommandTest.php \
  symfony/tests/Repository/ChatMessageRepositoryTest.php \
  symfony/tests/Repository/ChatUserProfileRepositoryTest.php
```
**Garder** : `symfony/tests/Controller/ChatOfficeControllerTest.php` et `symfony/tests/Service/Chat/ChatOfficeCompletionsServiceTest.php` (après suppression, `tests/Service/Chat/` ne contient plus que ce fichier).

## 7. Étape 4 — Docs et fichiers de dev du repo dashboard

- `docs/API_BACKEND.md` : supprimer les sections endpoints `/api/chat/*` (~lignes 288+) et la mention chat de la matrice de rôles (~l.132) ; **garder** `POST /api/chat/office/completions` (~l.188) et la section SSE partagée solar/heating (~l.193).
- Supprimer `docs/META_ENGINES.md` et `docs/DISTILLATION.md`.
- `docs/PROMPT_CACHE.md` : garder (le cache KV du LLM local reste, utilisé via le middleware par les complétions office) mais remplacer les références à `ChatContextBuilder` / `PromptCacheStabilityTest` par « tout consommateur du middleware (complétions office) ».
- `docs/LOCAL_SETUP.md` : supprimer le smoke test `/chat` (~l.251) ; garder le curl completions office (~l.239-241) ; réécrire la section stack LLM locale (~l.204-220) : plus de `compose.llm.yml`/`fetch-llm-model.sh`, le dev pointe `RESEARCH_MIDDLEWARE_URL` sur le middleware home-server via tunnel SSH `-L 8090:127.0.0.1:8090`.
- `docs/ARCHITECTURE.md` (~l.4,35), `docs/BACKLOG.md` (~l.34-44), `docs/CONVENTIONS.md` (~l.11), `.github/pull_request_template.md` : supprimer les mentions minichat/chat/distill.
- `AGENTS.md` (racine repo) : retirer « chat IA Minichat » de l'intro, la ligne de la liste `docs/` citant `META_ENGINES.md`, la ligne du routing table « Distillation LFM3 → docs/DISTILLATION.md » (l.~41) et les lignes chat (API/SSE, PROMPT_CACHE, META_ENGINES) ; garder une version courte de la règle « system prompt constant » (elle vaut toujours pour le LLM local via le middleware, ex. complétions office).

## 8. Étape 5 — Vérifications locales (commandes exactes)

```bash
snip -- docker compose -f compose.yml up -d            # depuis /home/anthony/Workspace/dashboard
snip -- docker compose -f compose.yml exec php php bin/console cache:clear
snip -- docker compose -f compose.yml exec php php bin/console debug:router | grep -i chat
# attendu : uniquement /api/chat/office/...
snip -- docker compose -f compose.yml exec php php bin/console debug:command | grep -i -e distill -e chat
# attendu : aucune ligne (les commandes office ne s'appellent pas « chat » ; vérifier le nom exact de la route/commande office si un doute persiste)
snip -- docker compose -f compose.yml exec php php bin/console debug:scheduler | grep -i chat
# attendu : aucune ligne
snip -- docker compose -f compose.yml exec php php bin/phpunit tests/Controller/ChatOfficeControllerTest.php
snip -- docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/ChatOfficeCompletionsServiceTest.php
# attendu : OK
snip -- docker compose -f compose.yml restart messenger scheduler
snip -- docker compose -f compose.yml exec php php bin/console asset-map:compile
```
Contrôles « plus aucune référence traînante » (depuis `symfony/`) :
```bash
snip -- rg -l "Chat|Distill" src/ -g "*.php" | grep -v -e Service/Chat -e Service/Distill
# attendu : aucun fichier (Service/Chat ne contient plus que les 3 fichiers office/middleware ; Service/Distill n'existe plus)
snip -- rg -n "KeyValueKey::Chat|DISTILL_|OpenRouter" src/ config/ .env.example
# attendu : vide
snip -- rg -rn -i "minichat|distill" /home/anthony/Workspace/dashboard --glob '!var/**' --glob '!public/assets/**' --glob '!.ignored/**' --glob '!*.lock' --glob '!e2e/node_modules/**' -l
# attendu : uniquement .vibe/plans/ (ce plan) et éventuellement des commentaires historiques acceptés
```
Tests front restants (si node dispo localement) : `snip -- node --test symfony/tests/Frontend/` — sinon la CI les exécute (`node --test tests/Frontend/*.test.cjs`).
Ne PAS lancer PHPUnit complet ni Playwright en local (CI uniquement). Ne PAS lancer `compose.llm.yml` (fichier supprimé).

## 9. Étape 6 — Knowledge base (`~/Workspace/architecture`, repo séparé, branche `docs/knowledge-base-20261211`)

- `registry/components.yaml` :
  - entrée `dashboard` : retirer « Minichat chat IA » du `purpose`.
  - entrée `lfm3-distill` (l.~233-266) : `status: active` → `retired` (2026-12-15), ajouter en note : « arrêté avec le sunset du minichat ; le propriétaire doit faire `systemctl disable --now lfm3-distill.timer lfm3-distill.service` sur public-server (protocole server-change) ; volume `dashboard-prod_distill_data` conservé, suppression optionnelle ».
  - entrée `minichat-cli` (l.~790) : `status` → archived, `git_repo` → `/home/anthony/Workspace/dashboard/.ignored/minichat-cli`, note « snapshot poussé sur GitHub le 2026-12-15, repo standalone supprimé, backup Nextcloud conservée ».
- `registry/INDEX.md` : mettre à jour les lignes `lfm3-distill` et `minichat-cli` en cohérence avec components.yaml.
- `interfaces/minichat-cli--dashboard--http-sse.md` : supprimer (les deux côtés disparaissent ; le snapshot conserve l'historique).
- `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md` : marquer comme historiques les sections « page admin `/ornithorynque/chat-ia` », « détection de dérive » (~l.29-32) et la mention de la fenêtre nocturne distill (~l.17) — page admin, cron `ChatConfigSync` et distillation sont supprimés ; le middleware home-server reste inchangé.
- `interfaces/eurooffice-ai-plugin--dashboard--ai-proxy.md` : remplacer « dashboard Minichat » par « endpoint `/api/chat/office/completions` du dashboard (conservé) ».
- `interfaces/dashboard--external-apis--https.md` : supprimer la puce OpenRouter si elle y figure.
- `runbooks/public-server.md:22` : noter `lfm3-distill.timer` comme arrêté/retiré (2026-12-15). `runbooks/doc-classifier.md:11` : la fenêtre 02:00-04:00 du middleware est libérée.
- `snip -- ./validate.sh` dans `registry/` doit passer. Commit dans le repo architecture (push selon décision de l'opérateur).

## 10. Hors plan / actions propriétaire (jamais depuis un agent)

- Déploiement prod : manuel, par le propriétaire, via `scripts/deploy-prod.sh` sur public-server. Post-déploiement, vérifier : `GET /chat` → 404, `GET /api/chat/conversations` → 404/401, `POST /api/chat/office/completions` avec `OFFICE_AI_TOKEN` → 200, `/tablet` `/slideshow` OK, admin sans « Chat IA », `bin/console list distill` → aucune commande.
- Sur public-server (protocole `server-change`, propriétaire) : `systemctl disable --now lfm3-distill.timer lfm3-distill.service` ; suppression optionnelle du volume `dashboard-prod_distill_data` et du répertoire `/home/deploy/lfm3-context-push.sh` + clé tunnel dédiée (devenus inertes).
- Binaires hébergés `https://dendrijver.duckdns.org/apk/minichat/` (public-server) : suppression via `server-change`, par le propriétaire.
- Suppression du repo local `/home/anthony/Workspace/minichat-cli` : uniquement après vérification du snapshot sur GitHub (backup Nextcloud existe).
- Nettoyage optionnel des tables `chat_*` / lignes KeyValue `chat_*` : migration dédiée, destructive, uniquement sur autorisation explicite.

## 11. Critères d'acceptation

1. Snapshot `.ignored/minichat-cli/` visible sur GitHub (branche `main`), sans aucun secret (pas de `.jks`, `keystore.properties`, `.git`).
2. `debug:router` ne montre plus que `/api/chat/office/*` ; `/chat` et la page admin chat-ia supprimés ; liens retirés des 5 templates ; `debug:command` sans commande chat/distill.
3. Les 2 tests office ciblés passent ; `cache:clear`, `debug:scheduler`, `asset-map:compile` sans erreur ; contrôles `rg` du §8 vides.
4. CI GitHub (PHPUnit + Playwright + `node --test tests/Frontend`) verte sur le push/PR.
5. `registry/validate.sh` passe ; contrats interfaces et runbooks mis à jour.
6. Rien n'a été déployé ; aucun serveur touché.

## 12. Risques et hypothèses

- **Hypothèse** : aucun consommateur de `/api/chat/*` autre que minichat-cli et l'UI web (le contrat SSE ne liste que ces clients ; Euro-Office passe par `/office/`), et aucun consommateur des commandes `app:distill:*` hors le timer systemd de public-server.
- **Hypothèse** : supprimer `compose.llm.yml` + `Docker/llm/` + `fetch-llm-model.sh` est sûr — la CI n'utilise que `compose.yml` + `compose.e2e.yml` (vérifié dans `.github/workflows/tests.yml`), et le dev peut pointer sur le vrai middleware via tunnel SSH. Si l'opérateur veut garder un stub middleware de dev, garder uniquement un `compose.llm.yml` réduit au service `middleware` (sans `llm`) — décision à confirmer avant l'étape 4.8.
- Le cron `ChatConfigSync` (détection de dérive middleware) est supprimé avec la page admin ; le contrat tunnel est mis à jour en conséquence. Si l'opérateur veut garder la détection de dérive, conserver ce cron + `ChatAdminService::syncConfig` — décision à prendre avant l'étape 4.2.
- `ChatMessageLevel` est supprimé : ses seuls consommateurs (`ChatController`, entités chat, `Service/Chat/*`, `DistillRunner`) sont tous supprimés (vérifié par `rg` le 2026-12-15).
- Le build front « Vite » n'a pas de config dans le repo (AssetMapper sert les fichiers tels quels) : régénération via `asset-map:compile` + suppression manuelle des 4 `chat-*.js` hashés.
- `doctrine:schema:validate` n'est pas exécuté en CI (vérifié dans `tests.yml`) : garder les tables `chat_*` sans entité ne casse pas la CI.
- minichat-cli : 6 commits, head `ca27df6`, aucun remote — d'où le snapshot. ~12,3 kLOC Rust + 4,4 kLOC Kotlin ; snapshot ≈ 8–10 Mo.

## 13. Confiance

- Codebase understanding : 39/40 (empreinte chat + distill inventoriée par 3 explorers + vérifications directes `rg` le 2026-12-15).
- External verification : 25/30 (aucune recherche web nécessaire — tâche 100 % interne ; tout lu dans les repos).
- Design & validation : 19/20 (scope tranché par l'opérateur ; critères d'acceptation testables ; deux micro-décisions laissées à l'opérateur : garder ou non le cron ChatConfigSync, garder ou non un stub middleware de dev).
- Incertitudes restantes : 8/10.
- **Total : 91/100 — High.**

## 14. Revision

- **v2 (2026-12-15, ~15:30Z)** : ajout du sunset du composant distillation à la demande de l'opérateur (« sa raison d'être était d'améliorer le chat »). Changements par rapport à v1 : `src/Service/Distill/`, 5 commandes `Distill*`, 2 exceptions, `tests/Service/Distill/`, params `DISTILL_*`/`OPENROUTER_*`, bloc `DistillSettings`, `docs/DISTILLATION.md`, `compose.llm.yml`, `Docker/llm/`, `scripts/fetch-llm-model.sh`, mount+volume `distill_data` (`compose.prod.yml`, `deploy-prod.sh`), bloc `.env.example` ~60-104, entrée registry `lfm3-distill` → retired, runbooks/contrats (tunnel l.~17, external-apis OpenRouter) mis à jour ; `ChatMessageLevel` passe de KEEP à DELETE (seul consommateur restant était `DistillRunner`) ; §10 gains l'arrêt du timer systemd côté propriétaire. v1 ne couvrait que minichat (frontaux + `/api/chat`).
