# Dashboard — Contexte Qwen (compact)

## Stack & layout
- Symfony 7.4 / PHP 8.4 / Doctrine ORM 3 / Twig. JS natif (ImportMap + AssetMapper, zéro build). Docker Compose = MySQL 8.0 (`db`), Valkey 8 (`valkey` : cache, sessions, transport Messenger), `php`, `webcam-ws`. Hors Docker : `.env.example` (PostgreSQL) → `.env`, ou `.env.local`.
- `symfony/src/` : `Controller/` (routes par attribut, domaine/fichier, contrôleurs minces) · `Service/` (logique métier, sous-dossier `Chat/`) · `Entity/` + `Repository/` · `Command/` (CLI) · `Message/` + `MessageHandler/` (Messenger async) · `Scheduler/` (`Message/` + `Handler/` + `ScheduleProvider`) · `Security/` · `Enum/`.
- `symfony/templates/` Twig (`dashboard/` = pages, `base.html.twig` = layout) · `symfony/assets/` (`*.js` modules, `styles/*.css`) · `symfony/config/` (`services.yaml` autowire+bind, `security.yaml`, `routes.yaml`, `messenger.yaml` routing) · `symfony/migrations/` (versionnées, jamais éditées).
- Prod : `scripts/deploy-prod.sh` exécuté sur le serveur public.

## Conventions
- **Auth** : session Symfony ; `/api/login` (JSON) + `/api/session` (renvoie CSRF). `ROLE_VIEWER` toujours ajouté par `DashboardUser::getRoles()`, `ROLE_ADMIN` pour pages/mutations sensibles. CSRF via `#[IsCsrfTokenValid]` (header `X-CSRF-Token` côté API, champ `_csrf_token` en form). Login throttling 5 tentatives / 15 min. Pages HTML : login Twig si anonyme, puis `denyAccessUnlessGranted('ROLE_ADMIN')` ; POST admin = PRG (redirect + flash `message`/`error` en query). Appareils de confiance = cookie → `TrustedDeviceAuthenticator`.
- **API** : `#[Route('/api/...')]`, `$this->json()`, DTO `#[MapRequestPayload]` pour les mutations (ex. `RecipeDto`). Publics : `/api/login`, `/api/session`, `/api/solar/measurements`, `/api/home/states` (bearer vérifié dans le contrôleur). Tout autre `/api` = `ROLE_VIEWER`.
- **KeyValue** : état applicatif non-business → enum `KeyValueKey` + `KeyValueRepository::getValue()/setValue()` (upsert + flush, `updated_at` auto). Jamais de table ad hoc.
- **Scheduler** : `RecurringMessage::cron(...)` (wall-clock) dans `ScheduleProvider`, handlers dans `Scheduler/Handler/`, worker `messenger:consume scheduler_default`. Messenger async : transport `async` (Valkey via `MESSENGER_TRANSPORT_DSN`), routing dans `messenger.yaml`, bus default + `App\Messenger\HeartbeatMiddleware` (heartbeat KeyValue, visible sur `/ornithorynque`).
- Services externes encapsulés dans `Service/`, secrets via env bindés dans `services.yaml`, jamais commités. Toute modif de schéma = nouvelle migration.
- **Tests** : PHPUnit, tests ciblés uniquement (`docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter X'`) ; suites complètes en GitHub Actions.

## Chat
- Entities : `ChatConversation` (par user, title, archived) + `ChatMessage` (role user/assistant, mode local/pro, level fast/standard/deep, status pending/processing/done/error, summary/keywords, sources JSON). FK `chat_conversation.user_id` → `dashboard_user` ON DELETE CASCADE (confirmé : supprimer un user supprime ses conversations).
- `ChatController` (`/api/chat/...` : CRUD conversations, messages + stream SSE, retry, quota pro, priority engines, similar-conversations) + `ChatPageController` (page Twig). Admin `/ornithorynque/chat-ia` : santé middleware + profils mémorisés (reset).
- `Service/Chat/` : `ChatStreamService` (unique implémentation de la génération : endpoint SSE + transport Messenger avec émetteur no-op), `ChatContextBuilder` (system prompt + mémoire indexée + fenêtre glissante 20 messages), `ChatMemoryService` (résumé/mots-clés via LLM local, recherche LIKE normalisée accents/pluriel + bonus récence), `ChatMiddlewareClient` (LLM local OpenAI-compatible + `/extract` trafilatura, `RESEARCH_MIDDLEWARE_URL` défaut `http://127.0.0.1:8090`, dev = tunnel SSH `-L 8090` vers `192.168.1.59` ou stack de test locale `compose.llm.yml` — voir LOCAL_SETUP.md), `MistralApiClient` (API hébergée payante), `ChatProUsageService` (usage cumulé en KeyValue), `ChatResearchService` (planification → SearXNG (max 2/domaine) → extraction plein texte → synthèse citée, citations hors bornes nettoyées), `ChatAdminService` (config + `/health`).
- Mémoire : sweep cron `* * * * *` → `Scheduler/Handler/ChatMemorySweepHandler.php` (`SWEEP_DELAY_MINUTES = 1`) → `SummarizeChatMessage` → `ChatMemoryService.summarize()` (résumé + mots-clés + consolidation du `ChatUserProfile`) ; échecs loggés en warning, le sweep retente. `app:chat:summarize` force la génération. Retry SSE du dernier message en erreur : `POST /api/chat/conversations/{id}/messages/{messageId}/retry`.
- **Prompts LLM locaux** : system prompt constant par mode, tout ce qui varie en fin de message user (cache KV llama.cpp) → vite : `docs/PROMPT_CACHE.md`, garde-fou : `PromptCacheStabilityTest`.

## Autres domaines
- **Caméra** : WS séparé (`app:camera:ws`), jeton temporaire `/api/camera/token`, WebRTC pair-à-pair. Sur le stage partagé, `dashboard:viewwillchange` sépare partage manuel, headless du slideshow et camera-node sans écraser la préférence manuelle.
- **Notifications** : `NotificationRule` (source + condition JSON) → `NotificationRuleEvaluator` → `NotificationQueue` → `NotificationDelivery` (pending/processing/done/failed, 3 tentatives, backoff exponentiel) → `NotificationDeliveryProcessor` ; `PushDevice` + `WebPushSender` (VAPID) ; sweeps scheduler ; `ManualPushController` (rate limiter + targets).
- **Thermor** : `ThermorService` (API Atlantic/Overkiz), rate limiter, schedule. **Solar** : cloud Tuya + push local, SSE `SolarStream`, conditionnel `SOLAR_CLOUD_ENABLED`. **Chauffage** : push local ha-collector, KeyValue `Home` (raw) + `Heating` (normalisé), `HeatingStat` (15 min, rétention 30 j). **Météo/air/carburant/eau** : messages scheduler (`WeatherSnapshotMessage`, `AirQualityMessage`, `FuelMessage`, `WaterQualityMessage`). Actualités demandées côté navigateur après le rendu HTML (ne pas bloquer).
- **Slideshow / fond tablette** : `/tablet` et `/slideshow` partagent un stage unique avec transitions animées et en-tête fixe ; fond CSS dynamique heure/météo, image tablette stockée ignorée par `/tablet` ; image du slideshow proxifiée en same-origin par `/api/slideshow/image`, dont la luminance adapte le header ; notifications du stage avec style et animation dédiés.
- **Recettes** : `Recipe`, `RecipeIngredient`, `RecipeStep`, `Ingredient`, `Unit`, `Tag`. `RecipeController` `/api/recipes` : CRUD + autocomplete, DTO `#[MapRequestPayload]`, groupes serializer `recipe:list` / `recipe:detail`, CSRF header, POST et DELETE = `ROLE_ADMIN`.

## Enums
- `KeyValueKey` (Fuel, Solar, Heating, Thermor, Weather, AirQuality, ChatProUsage, ChatPriorityEngines, etc.) · `ChatMessageRole` · `ChatMessageStatus` · `ChatMessageLevel`.

## Commandes
```
docker compose up --build
docker compose exec php sh -c 'cd /var/www/html && php bin/console doctrine:migrations:migrate'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter X'
docker compose exec -T php sh -c 'cd /var/www/html && php bin/console messenger:consume scheduler_default --time-limit=3600'  # idem: async
cd symfony && php bin/console debug:router && php bin/console app:chat:summarize
```

## Serveurs
- **Prod** : `ssh anthony@217.154.14.130` (Symfony derrière le proxy Caddy-front, backend `127.0.0.1:9100`, déploiement via `scripts/deploy-prod.sh`, compte `deploy` pour les secrets).
- **Home (domotique)** : `ssh anthony@192.168.1.59` (Home Assistant :8123, mosquitto, ha-collector, solar-collector).
