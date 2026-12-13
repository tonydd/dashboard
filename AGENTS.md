# AGENTS.md — dashboard

Application Symfony 7 (PHP 8.4) du tableau de bord personnel : pages web
(`/tablet`, `/slideshow`, `/camera`), API REST, chat IA « Minichat » (SSE), backend de
signalisation WebRTC caméra, ingestion solaire/domotique, Web Push.
**Registry id: `dashboard`** — fiche complète : `~/Workspace/architecture/registry/components.yaml`.

## Stack
- Backend : Symfony 7 / PHP 8.4 dans `symfony/`, MySQL 8.0 + Valkey 8 en compose, Messenger.
- Front : build Vite serv vertraut — assets compilés servis depuis `symfony/public/assets/`.
- Docker Compose : `compose.yml` (dev), `compose.prod.yml` (prod), `compose.llm.yml`, `compose.e2e.yml`.
- CI : GitHub Actions `.github/workflows/tests.yml` (PHPUnit + Playwright E2E) — ne pas lancer les suites complètes en local.

## Directory map
- `symfony/` — code backend (src/Controller, src/Entity, …), `symfony/bin/console`, tests PHPUnit.
- `docs/` — procédures et contrats (`API_BACKEND.md`, `META_ENGINES.md`, `CAMERA_WEBSERVICE.md`, `PRODUCTION_DEPLOYMENT.md`, `LOCAL_SETUP.md`, `DISTILLATION.md`, `TESTING.md`, `HA_LOCAL_COLLECTOR.md`, `SOLAR_LOCAL_COLLECTOR.md`, `CAMERA_APP_ROLLOUT.md`, `BACKLOG.md`, `ARCHITECTURE.md`).
- `ha-collector/` — collecteur Home Assistant (déployé sur home-server, `~/docker/ha-collector`).
- `scripts/` — `deploy-prod.sh` (à lancer SUR le serveur public), `fetch-llm-model.sh`, utilitaires prod-env.
- `e2e/` — tests Playwright. `.vibe/plans/` — plans de session. `.ignored/` — code parké (ex. vieille copie monolithique de solar-collector). `.github/skills/plan-for-qwen/` — skill interne qwen.

## Build / run / test (exact)
- Dev : `docker compose -f compose.yml up -d` → php sur `http://localhost:8000`, webcam-ws sur `localhost:8081`, MySQL `127.0.0.1:33061`, Valkey `127.0.0.1:6379`.
- Test ciblé : `docker compose -f compose.yml exec php php bin/phpunit path/to/Test.php` (suite complète = CI uniquement).
- E2E : `docker compose -f compose.e2e.yml up -d` puis Playwright (voir `docs/TESTING.md`).
- Après une modif de code : `docker compose restart messenger scheduler` (workers longue durée) et `php bin/console asset-map:compile`.
- Lint : pas de php-cs-fixer embarqué ; suivre le style existant.

## Déploiement
- **Déployé manuellement par le propriétaire** via `scripts/deploy-prod.sh` lancé sur public-server (compte `deploy`) : clone frais dans `/tmp/dashboard-deploy-XXXXXX`, déchiffrement GPG de `/home/deploy/secrets/secrets.tar.gz.gpg` vers `/dev/shm`, `docker compose --project-name dashboard-prod up`. Ne JAMAIS déployer depuis un agent. Détails + vérifications : `~/Workspace/architecture/runbooks/dashboard-prod.md`. Au 2026-12-13, la **prod tourne le code du commit `2b5cf2d`** (déployé ce jour-là : `app:chat:mode` répond dans `dashboard-prod-php-1`, clé KeyValue `chat_default_modes` appliquée), et `origin/main` la devance de plusieurs commits non déployés — `git log --oneline 2b5cf2d..origin/main` pour la liste (fusion des niveaux standard/deep/investigation, accusés de réception en mode local, arrêt immédiat, méta-moteurs, page admin « Chat IA »). Le SHA de `main` n'est volontairement pas figé ici. Le déploiement reste manuel et volontaire : ne jamais le déclencher depuis un agent, et ne jamais supposer que `main` est en ligne — lire le code déployé pour vérifier un fait de prod.

## Interfaces
- Contrats consommés/prodits : `~/Workspace/architecture/interfaces/` (ex. `collectors--dashboard--http-push-tunnel.md`, `watchdog--dashboard--wss-camera-ws.md`, `minichat-cli--dashboard--http-sse.md`, `dashboard--middleware-bridge--research-middleware--tunnel.md`, `eurooffice-ai-plugin--dashboard--ai-proxy.md`).
- Registry : `~/Workspace/architecture/registry/components.yaml` (entrée `dashboard`).

## Routing table (tâche → lire)
- Conventions historiques de l'équipe (stack, précautions, tests) : `.github/copilot-instructions.md`.
- API REST/SSE chat → `docs/API_BACKEND.md` + `symfony/src/Controller/ChatController.php`.
- Caméra/WebRTC → `docs/CAMERA_WEBSERVICE.md` + `docs/CAMERA_APP_ROLLOUT.md`.
- Déploiement prod → `docs/PRODUCTION_DEPLOYMENT.md` + runbook `dashboard-prod.md`.
- Collecteurs (solaire/HA) → `docs/SOLAR_LOCAL_COLLECTOR.md`, `docs/HA_LOCAL_COLLECTOR.md` + `ha-collector/`.
- Distillation LFM3 → `docs/DISTILLATION.md`. Tests → `docs/TESTING.md`. Setup local → `docs/LOCAL_SETUP.md`.
- Prompts LLM locaux / cache KV → `docs/PROMPT_CACHE.md` + `symfony/tests/Service/Chat/PromptCacheStabilityTest.php`.
- Méta-moteurs de recherche du chat (domaines prioritaires, sites publics, Wikipédia, Reddit ; choix par le LLM) → `docs/META_ENGINES.md` + `symfony/src/Service/Chat/MetaEngine/`.
- Environnements/serveurs/vue d'ensemble → `~/Workspace/architecture/` (lire `registry/INDEX.md` d'abord).

## Règles critiques
- Ne jamais afficher/commiter de secret (mots de passe sudo dans `~/.vibe/.env` : `SERVER_HOME_PWD`, `SERVER_PUBLIC_PWD_QUOTED` — passer via `sudo -S` en sous-shell, jamais en argument).
- Ne jamais modifier les deux côtés d'un contrat sans mettre à jour le contrat (voir règle de maintenance ci-dessous).
- `KeyValue` entity pour l'état clé-valeur (pas de tables one-off) — `symfony/src/Entity/KeyValue.php`, enum `KeyValueKey`.
- Les secrets prod ne vivent que dans l'archive GPG ; ne pas les recopier ailleurs.
- Prompts du LLM local : le system prompt d'un mode doit rester constant (aucune valeur qui varie d'un tour ou d'une conversation à l'autre) ; ce qui varie va en fin du message user — cache KV llama.cpp, voir `docs/PROMPT_CACHE.md`.

## Maintenance documentaire
- Si vous changez A, mettez à jour B : un contrat d'interface (`interfaces/…`) → les deux côtés + le fichier de contrat + l'entrée `registry/components.yaml` ; une route/API → `docs/API_BACKEND.md` + contrat ; un déploiement → `runbooks/dashboard-prod.md` + registry. Ne jamais dupliquer un fait : pointer vers le registry/contrat.

## Conventions de code
- Voir `docs/CONVENTIONS.md` (conventions observées, « as-is, non encore validées »).
