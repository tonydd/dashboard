# AGENTS.md — dashboard

Notes for coding agents working in this repository.

## Infrastructure — accès serveurs autonomes

SSH depuis le poste de dev fonctionne sans interaction (clé `~/.ssh/id_ed25519`)
vers les deux serveurs du projet ; rôles détaillés dans
`docs/ARCHITECTURE.md` et le dossier transverse `architecture/`.

**État et évolution** : `217.154.14.130` est le serveur public définitif
(IP fixe, héberge le web Symfony) — il ne bougera pas. `192.168.1.59` est le
serveur local unique : la machine `192.168.1.58` a été retirée et tous ses
services (Nextcloud, document server) ont basculé sur `.59`.

- **Serveur public (production)** : `ssh anthony@217.154.14.130`
  (hostname `ubuntu`). Fait tourner le dashboard Symfony en prod
  (`dashboard-prod`, derrière Apache TLS, backend `127.0.0.1:9100`).
  Diagnostic sans privilège : `curl http://127.0.0.1:9100/...` une fois
  connecté. Docker et `/home/deploy` exigent un mot de passe sudo — les
  demander à l'utilisateur plutôt qu'essayer de les contourner.
  Déploiement : `scripts/deploy-prod.sh` lancé **sur ce serveur** (compte
  `deploy`, secrets GPG). Serveur public définitif : il héberge durablement
  le dashboard Symfony.
- **Serveur home (domotique/collecte)** : `ssh anthony@192.168.1.59`
  (hostname `DELL-SERVER-HOME`, Debian, docker accessible sans sudo).
  Serveur local ; héberge sous `~/docker/` : `homeassistant` (:8123,
  intégration Wiser), `mosquitto`, `ha-collector`, `solar-collector`,
  `nextcloud25` (Nextcloud 35, :8080, + redis + mariadb), `eurooffice-ds`
  (document server Euro-Office :8082, fork d'ONLYOFFICE, connecteur NC
  `eurooffice`, plugin IA en sidebar monté depuis `~/docker/eurooffice/
  sdkjs-plugins/`, panneau d'admin `/admin` sur :8082), l'immager et la
  stack LLM du Minichat (middleware :8090 + SearXNG). Ajout :
  `doc-classifier` (`~/docker/doc-classifier`, classifieur documentaire
  nocturne — source dans `~/Nextcloud/Logiciels/doc-classifier`).
- Passerelle Wiser : `192.168.1.24`.
- **Mots de passe sudo** : disponibles dans `~/.vibe/.env` (variables
  `SERVER_HOME_PWD` pour `.59`, `SERVER_PUBLIC_PWD_QUOTED` pour le serveur
  public). Ils peuvent être utilisés via `sudo -S` en sous-shell
  (ex. `source ~/.vibe/.env && echo "$SERVER_HOME_PWD" | sudo -S …`), mais ne
  doivent jamais être affichés ni commités.

## Architecture conventions

- **Key-value storage**: application state that is not a business entity
  lives in the `KeyValue` entity/table (`symfony/src/Entity/KeyValue.php`).
  Add a case to the `App\Enum\KeyValueKey` enum and read/write through
  `KeyValueRepository` (`getValue`, `getUpdatedAt`, `setValue`). The
  `updated_at` column is maintained automatically by `setValue`. Do not
  create one-off tables for such state.

## Documentation

- `docs/` = documentation propre à ce dépôt : procédures (installation
  locale, déploiement production, tests, mise en service caméra) et contrats
  d'API (`API_BACKEND.md`, `CAMERA_WEBSERVICE.md`), qui évoluent avec le code.
- Conception transverse (environnements et flux, topologie des serveurs,
  conception du chat IA, collecteurs domotiques) : dossier `architecture/`
  **hors dépôt**, à charger dans la session avec
  `vibe --add-dir ~/Workspace/architecture` (répertoire de travail
  supplémentaire ajouté au contexte, approuvé d'office, option répétable).
  Sommaire : `index.md`. Le mettre à jour là-bas, pas dans `docs/`.
- Contenu du dossier transverse : `index.md` (sommaire) ;
  `environnements.md` (les trois environnements et les flux entre eux) ;
  `serveur-home-59.md` (services Docker du serveur domotique) ;
  `serveur-public.md` (serveur public, déploiement Symfony) ;
  `minichat-conception.md` (pipeline du chat IA : modes, SSE, mémoire,
  moteurs) ; `collecteur-solaire.md` et `collecteur-home-assistant.md`
  (collecteurs domotiques). Les `AGENTS.md` de `watchdog` et `minichat-cli`
  y renvoient aussi.

## Environment

- Production deploys run from the host via `scripts/deploy-prod.sh [branch]`
  (default `main`); secrets live in a GPG-encrypted tar archive, managed by
  `scripts/{read,add,copy,update}-prod-env.sh` (see
  `docs/PRODUCTION_DEPLOYMENT.md`).
- Local dev runs through Docker Compose (`compose.yml`): `php` on
  `localhost:8000`, camera signaling WebSocket on `localhost:8081`.

## Testing

- Full test suites (PHPUnit, Playwright E2E) are run by GitHub Actions
  (`.github/workflows/tests.yml`): do not run entire suites at the end of a
  task. When a quick check is useful, run only the test files covering the
  change.
- Chat IA pipeline (generation, memory/summarize, conversation rename) can be
  tested locally end-to-end without the `.59` middleware: `scripts/fetch-llm-model.sh`
  once, then `docker compose -f compose.yml -f compose.llm.yml up -d` (adds a
  llama.cpp LFM3-1.7B container, a middleware emulation and the
  messenger/scheduler workers — see docs/LOCAL_SETUP.md "Chat IA : stack LLM de
  test locale"). Verify: a chat reply streams with sources (generation is
  async: POST /messages/stream dispatches to the Messenger worker and relays
  its events over Valkey — `chat:stream:{id}` lists; the Stop button cancels
  the generation server-side: POST .../messages/{id}/stop sets status
  `stopped`, the worker detects it at its next emit point, keeps the partial
  text and frees the lock — the SSE stream ends with a `stopped` event), then
  the
  conversation gets renamed within ~2 min (or force with
  `php bin/console app:chat:summarize`). The Investigation mode
  (`local:research`) is a multi-turn research loop (planning → SearXNG →
  evaluation → final synthesis, 2 to 4 turns: the first turn can never
  conclude, the loop enforces the recoupment turn; it may answer by asking the
  user for clarification) — it needs the `research` profile in the
  middleware, present in the local stub; on the home server it must exist in
  `llm-config.json`. To test the "model unavailable"
  path, stop the middleware container mid-session: the message shows
  « Modèle indisponible, requête en attente, traitement automatique »
  (status `waiting`) and completes by itself once the stub is back. Reloading
  the page (or switching back to the conversation) mid-generation re-attaches
  the SSE relay: the partial text is replayed and streaming continues live
  (regression tests in `e2e/tests/chat.spec.js`, backed by a real Messenger
  worker + Valkey bus inside the e2e stack). Two gotchas after code edits:
  `docker compose restart messenger scheduler` (long-running workers keep old
  PHP in memory) and `php bin/console asset-map:compile` (the page serves
  compiled assets from `symfony/public/assets/`).
  Tear the stack down afterwards.
