# Architecture du projet dashboard

Vue d'ensemble des trois environnements du projet et des flux entre eux.
Pour le détail solaire, voir [SOLAR_LOCAL_COLLECTOR.md](SOLAR_LOCAL_COLLECTOR.md) ;
pour les données Home Assistant (Wiser, chauffage), voir
[HA_LOCAL_COLLECTOR.md](HA_LOCAL_COLLECTOR.md) ;
pour le déploiement production, [PRODUCTION_DEPLOYMENT.md](PRODUCTION_DEPLOYMENT.md).

## Vue d'ensemble

```text
┌─────────────────────────┐      ┌──────────────────────────────────┐
│  Poste de dev (local)   │      │  Serveur home — DELL-SERVER-HOME │
│  ~/Workspace/dashboard  │      │  192.168.1.59 (Debian, Docker)   │
│                         │      │                                  │
│  compose.yml (dev)      │      │  ~/docker/homeassistant  (HA)    │
│   php       :8000       │      │  ~/docker/mosquitto      (MQTT)  │
│   db  MySQL :33061      │      │  ~/docker/solar-collector        │
│   valkey    :6379       │      │       │        ▲                 │
│   webcam-ws :8081       │      │       │ MQTT    │ TCP 6668      │
└─────────────────────────┘      │       ▼        │                 │
                                 │  Home Assistant └─ Micro-onduleur│
                                 │  (MQTT discovery)  192.168.1.24  │
                                 └───────────────┬──────────────────┘
                                                 │ POST HTTPS + Bearer token
                                                 ▼
                                 ┌──────────────────────────────────┐
                                 │  Serveur public — 217.154.14.130 │
                                 │  (Ubuntu, deploy@, Docker)       │
                                 │                                  │
                                 │  Caddy Docker (TLS, proxy)       │
                                 │  compose.prod.yml:               │
                                 │   php (API)   scheduler/messenger│
                                 │   web         webcam-ws          │
                                 │   database (MySQL)  valkey       │
                                 └──────────────────────────────────┘
```

## 1. Poste de dev (local)

- Le code vit dans `~/Workspace/dashboard` (ce dépôt) ; aucun PHP/Composer
  n'est installé sur la machine, tout passe par Docker (`compose.yml`).
- `php` : Symfony 7.4 servi par `php -S` sur `http://localhost:8000`,
  `composer install` au démarrage du conteneur.
- `db` : MySQL 8.0 (`localhost:33061`), volume `database_data`.
- `valkey` : cache, sessions, transports Messenger (`127.0.0.1:6379`).
- `webcam-ws` : serveur de signalisation caméra (`app:camera:ws`, port 8081).
- Test de l'endpoint solaire local : `SOLAR_PUSH_TOKEN` lu à la racine du
  `.env` racine, route `POST http://localhost:8000/api/solar/measurements`.
- Voir [LOCAL_SETUP.md](LOCAL_SETUP.md) et [TESTING.md](TESTING.md).

## 2. Serveur home (192.168.1.59) — collecte et domotique

Machine Debian sur le LAN (Ethernet vers la box SFR), héberge des services
Docker indépendants, chacun dans son dossier (majoritairement `~/docker/`) :

| Service | Dossier | Rôle |
|---|---|---|
| Home Assistant | `~/docker/homeassistant` | Conteneur HA en `network_mode: host`, interface sur `:8123` (intégration Schneider Wiser : passerelle, thermostats, actionneurs de chauffage) |
| Mosquitto | `~/docker/mosquitto` | Broker MQTT LAN-only (`192.168.1.59:1883`), `allow_anonymous false`, comptes + ACL séparés (`collector` écrit, `homeassistant` lit la découverte, `symfony` lecture seule de `home/solar/#`) |
| solar-collector | `~/docker/solar-collector` | Poll du micro-onduleur Tuya (TCP 6668, protocole 3.5, TinyTuya), publication MQTT + push HTTPS vers le serveur public |
| ha-collector | `~/docker/ha-collector` | Poll de l'API REST Home Assistant (`/api/states`, token long-lived), push HTTPS des états filtrés vers le serveur public |
| Nextcloud 35 | `~/nextcloud` | `nextcloud25` sur `:8080` (+ redis + mariadb), exposé via `dendrijvercloud.duckdns.org` (tunnel 8888 → Caddy du serveur public) ; recherche unifiée OCS + `fulltextsearch` (plateforme SQL native) |
| Euro-Office DS | `~/docker/eurooffice` | `eurooffice-ds` sur `:8082` (fork d'ONLYOFFICE Document Server), connecteur Nextcloud `eurooffice`, éditeur servi sous `dendrijvercloud.duckdns.org/eurooffice/` ; plugin IA (sidebar, complétions) monté depuis `~/docker/eurooffice/sdkjs-plugins/` et relié au Minichat via `/ai-proxy` (voir Minichat, « complétions bureau ») |

Flux solaire (voir [SOLAR_LOCAL_COLLECTOR.md](SOLAR_LOCAL_COLLECTOR.md)) :

```text
Micro-onduleur 192.168.1.24:6668
   │ poll 2 s (TinyTuya 3.5, clé locale en secret 0600)
   ▼
solar-collector
   ├─ MQTT : home/solar/inverter/{state,availability,raw}
   │         + découverte → 11 capteurs Home Assistant
   └─ HTTPS : POST https://dendrijver.duckdns.org/api/solar/measurements
             (Bearer SOLAR_PUSH_TOKEN, throttlé : changement ou 60 s)
```

**Prévision solaire** (côté serveur public, pas de collecteur) : le scheduler
déclenche `SolarForecastHandler` (cron `25 * * * *`) → `SolarForecastService`
appelle l'API publique `api.forecast.solar/estimate` (gratuite, sans clé) →
résultat stocké dans `key_value 'solar_forecast'` (Wh attendus par jour, pic
prévu). Coordonnées : `OPENWEATHERMAP_LAT/LON` si configurées, sinon celles de
la maison (cf. AirQualityService). kWp : `SOLAR_FORECAST_KWP` si forcé, sinon
estimé depuis la production maximale jamais relevée (table `solar_stat`,
collecteur Tuya) ; orientation : `SOLAR_FORECAST_DECLINATION`/`AZIMUT`
(défauts 35°/0 = plein sud). Consommateurs : widget Solaire de la tablette,
`GET /api/solar/forecast` et l'outil `solar_forecast` du mode Assistant du
Minichat.

Aucun port du serveur home n'est exposé sur Internet ; les collecteurs sont
les seuls à initier une connexion sortante (vers le serveur public).

Flux Home Assistant (voir [HA_LOCAL_COLLECTOR.md](HA_LOCAL_COLLECTOR.md)) :

```text
Home Assistant 192.168.1.59:8123 (Wiser + futures intégrations)
   │ poll /api/states 30 s (token long-lived)
   ▼
ha-collector
   └─ HTTPS : POST https://dendrijver.duckdns.org/api/home/states
             (Bearer HOME_PUSH_TOKEN, throttlé : changement ou 60 s)
             -> key_value 'home' (snapshot) + 'heating' (synthèse)
```

## 3. Serveur public (217.154.14.130) — dashboard Symfony

Machine Ubuntu joignable en SSH (`deploy@217.154.14.130`), déploiement via
`scripts/deploy-prod.sh` (clone GitHub → build image → `compose.prod.yml`,
secrets déchiffrés en RAM depuis `~/secrets/secrets.tar.gz.gpg`).

- **Caddy Docker** termine le TLS et route le dashboard vers PHP, la
  signalisation `/camera-ws` vers `webcam-ws`, et Nextcloud et les images
  vers leurs tunnels sur l'hôte. Apache reste dans l'image PHP.
- `php` : API Symfony (`APP_ENV=prod`), sert aussi l'ingestion solaire
  `POST /api/solar/measurements` (token `SOLAR_PUSH_TOKEN`, chemin cloud
  Tuya conservé en repli via `SOLAR_CLOUD_ENABLED`), l'ingestion Home
  Assistant `POST /api/home/states` (token `HOME_PUSH_TOKEN`) et les flux SSE
  `GET /api/solar/stream` et `GET /api/heating/stream` consommés par les
  widgets de la tablette.
- `scheduler` / `messenger` : workers Messenger (tâches périodiques, caméra,
  thermor, fuel…), redémarrés toutes les heures (`--time-limit=3600`).
- `database` (MySQL 8) et `valkey` : volumes persistants.
- `webcam-ws` : WebSocket caméra, relais par Apache en `wss`.

Les secrets de production vivent uniquement dans l'archive GPG symétrique
`~/secrets/secrets.tar.gz.gpg` (manipulation par `scripts/{add,update,read,
copy}-prod-env.sh`, passphrase demandée interactivement). Rien de sensible
dans le dépôt Git ni dans les images.

## Flux récapitulatifs

| Flux | Protocole | Origine → Destination |
|---|---|---|
| Mesures onduleur | TCP 6668 (Tuya 3.5) | collecteur → micro-onduleur (LAN) |
| Capteurs domotiques | MQTT 1883 | collecteur → Mosquitto → Home Assistant (LAN) |
| Ingestion dashboard (solaire) | HTTPS POST + Bearer | solar-collector (home) → Symfony (public) |
| États Home Assistant | HTTPS POST + Bearer | ha-collector (home) → Symfony (public) |
| Déploiement | git push + deploy-prod.sh | poste dev → GitHub → serveur public |

## Chat IA « Minichat » (page `/chat`, API `/api/chat`)

Chat conversationnel par utilisateur (`DashboardUser`), deux modes de
génération :

- **Entités** : `ChatConversation` (titre, flag `archived`, scoping user) et
  `ChatMessage` (rôle user/assistant, contenu, mode `local`/`pro`, niveau
  `standard`/`deep`/`research`/`assistant`, statut `pending`/`running`/`waiting`/`done`/`error`,
  `summary`/`keywords` pour la mémoire).
- **Mode local** : le handler Messenger `GenerateChatReplyHandler` appelle le
  middleware LLM de `192.168.1.59:8090` (`POST /v1/chat/completions`,
  `RESEARCH_MIDDLEWARE_URL`/`RESEARCH_MIDDLEWARE_TOKEN`, verrou fichier côté
  middleware → 409). Quatre modes : **Recherche** (niveau `standard`, par
  défaut), **Réflexion** (niveau `deep`, raisonnement activé),
  **Assistant** (niveau `assistant`, données de la maison — voir plus bas) et
  **Investigation** (niveau `research` — voir plus bas) ; des profils internes
  « fast »/« fast_low » (`ChatMiddlewareClient::PROFILE_INTERNAL[/_REASONING]`)
  servent aux appels techniques (planification des requêtes, résumés mémoire). En dev, tunnel SSH
  `ssh -N -L 8090:127.0.0.1:8090 anthony@192.168.1.59` ; le conteneur `php`
  de dev ne joint pas directement le réseau de l'hôte (pare-feu), les workers
  Messenger manuels tournent en `--network host`. Alternative sans tunnel :
  stack de test locale `compose.llm.yml` (llama.cpp LFM3-1.7B sur CPU +
  émulation du middleware dans `Docker/llm/`, recherche/extract en réponses
  déterministes — voir LOCAL_SETUP.md). Un seul échange local à la
  fois (409 API par user + verrou middleware). **Pipeline recherche** :
  planification des requêtes → SearXNG (dédup par URL, max 2 sources par
  domaine, moteurs/domaines prioritaires d'abord) → **extraction plein texte**
  des meilleures pages via `POST /extract` du middleware (trafilatura, cache
  sqlite 7 j, repli sur l'extrait SearXNG en cas d'échec) → synthèse citée,
  citations `[n]` hors bornes retirées du texte final et liste de sources
  terminale retirée (`ChatResearchService::cleanCitations`) : les sources
  numérotées sont déjà affichées sous la réponse, les répéter dans le texte ne
  coûte que des tokens de sortie (même règle dans les prompts de synthèse
  Recherche/Réflexion/Investigation). La génération (locale
  comme pro) est **100 % asynchrone** : tous les endpoints d'envoi
  (`POST .../messages` 202 et `POST .../messages/stream` SSE) dispatchent un
  message `GenerateChatReply` au worker Messenger ; `ChatStreamService`
  (appelé uniquement par `GenerateChatReplyHandler`) publie ses événements
  (`created`/`stage`/`token`/`waiting`/`done`/`error`) sur un bus Valkey
  (`ChatEventBus`, liste `chat:stream:{id}` avec TTL 10 min), que le relais
  SSE du `ChatController` (`ChatStreamRelay`) retransmet au navigateur en
  direct. Fermer la page n'interrompt rien : seul le relais s'arrête, la
  génération continue dans le worker (repli : si les événements ont disparu,
  l'état terminal est relu en base). **Modèle local indisponible** (503 ou
  409 middleware) : le message passe en statut `waiting` avec le message
  « Modèle indisponible, requête en attente, traitement automatique » et le
  handler le redispatche toutes les 30 s (`GenerateChatReply::RETRY_DELAY_SECONDS`,
  30 tentatives max ≈ 15 min, puis erreur définitive) — l'événement `waiting`
  porte `retry_seconds` pour afficher le compte à rebours ; le statut
  `waiting` garde le verrou 409. **Push de
  fin** : l'appareil push identifié par le header `X-Push-Installation`
  (identité locale `dashboard.push.identity`, partagée avec la page
  notifications) reçoit une notification « Minichat » à l'état terminal via
  la `NotificationQueue` (source `chat`, URL `/chat`) ; sans appareil
  identifié, aucune notification. **Retry** :
  `POST /api/chat/conversations/{id}/messages/{messageId}/retry` réinitialise
  et redispatche le dernier message assistant en erreur (middleware
  indisponible, etc.), même flux SSE que l'envoi. **Ré-attachement** :
  `GET /api/chat/conversations/{id}/messages/{messageId}/stream` rejoue le
  relais SSE d'un message en cours (`pending`/`running`/`waiting`, 409 sinon)
  sans déclencher de génération — changement de conversation, rechargement de
  page ou flux interrompu retrouvent le texte déjà généré puis suivent la fin
  en direct (le bus rejoue depuis le curseur 0). **Questions de suivi** : la
  synthèse reçoit l'historique de la conversation en vrais tours
  user/assistant (`ChatContextBuilder::buildSynthesis`, fenêtre glissante) et
  la planification des requêtes reçoit un contexte récent borné, pour que les
  relances (« et pour X ? ») produisent des recherches autonomes.
- **Mode Assistant** (niveau `assistant`) : consultation des données réelles
  de la maison via une boucle d'outils, avant de répondre. `ChatToolLoopService`
  (routé par `ChatStreamService` pour ce niveau) boucle jusqu'à 4 décisions :
  le modèle (profil `assistant`, JSON strict `{"tool": …, "args": …}` ou
  `{"answer": true}`) choisit un outil de `ChatHomeToolsService` — lecture des
  snapshots KeyValue (météo, températures par pièce, chauffe-eau, solaire,
  prévision solaire, carburant, eau, air, trains, poubelles, rappels),
  **historique des relevés en base** (`measurements_history` : tables
  `heating_stat`, `solar_stat`, `water_heater_stat`, `fuel_stat`, fenêtre de 1
  à 30 jours — moyennes, min/max, consommations et séries par jour, là où les
  outils ci-dessus ne renvoient que la valeur actuelle),
  **recherche de produits** (`product_search` — pipeline shopping,
  voir plus bas), **consultation des conversations passées**
  (`past_conversations` — extraits de l'historique de l'utilisateur, voir
  « Consultation des conversations passées ») ou **création d'une règle de
  notification** (seul outil d'écriture, validé par
  `NotificationRuleManager::prepare`, cible tous les appareils push actifs).
  Le résultat est réinjecté dans l'étape suivante (la déduplication porte sur
  l'outil **et** ses arguments : un même outil peut être consulté pour
  plusieurs pièces ou plusieurs sources d'historique), puis la réponse finale
  est streamée. Tout JSON invalide, réponse vide ou outil inconnu est un repli
  sûr sur la réponse directe (jamais de blocage) ; indisponibilité/verrou du
  middleware → statut `waiting` comme les autres modes. Les prompts (décision
  d'outils, réponse finale) sont figés dans le service. Le profil
  `assistant` doit exister côté middleware (défaut : max_tokens 2000,
  temperature 0.15, reasoning_effort low) — un niveau inconnu du middleware
  est toléré (paramètres par défaut du serveur).
- **Pipeline shopping** (tous les modes locaux, activable par mode dans
  l'admin « Chat IA » — défaut : actif partout) : trois couches sur le serveur
  home, combinées par `ChatHomeToolsService`/`ChatResearchService` (chaque
  couche est best effort — un échec est omis, la requête ne plante jamais) :
  ① **métamoteur Node + Chromium headless** (conteneur
  `local-research-shopping` sur `127.0.0.1:8092`, source dans
  `/opt/local-research-agent/shopping` backupé dans
  `~/Nextcloud/Logiciels/local-research-agent/shopping/`) : rend les pages
  avec un vrai navigateur et passe les anti-bots simples — Amazon (prix
  structurés) et Cdiscount (intermittent : DataDome) ; adaptateurs par site
  (`adapters.js`), file séquentielle, cache 1 h, cooldown 20 s par site
  (hygiène anti-ban de l'IP maison). Le middleware l'expose derrière son
  token via `GET /shopping` (timeout 120 s). ② **catégorie SearXNG
  `shopping`** : moteur XPath custom `aliexpress` + `geizhals` réactivé
  (`settings.yml` du conteneur SearXNG, backup `settings.yml.bak-shopping`).
  ③ **restriction `site:` sur les moteurs généraux** pour Fnac et Darty
  (titres et liens, sans prix — l'anti-bot direct est infranchissable sans
  navigateur ; la piste DataDome en mode headed/Xvfb reste ouverte).
  Modes Recherche/Réflexion/Investigation : la planification peut marquer
  des requêtes produit (`"shopping"` dans le JSON de planification), routées
  vers les couches ① et ② (produits en tête des sources citées) ; mode
  Assistant : outil `product_search` (couches ① ② ③ via `ChatHomeToolsService`,
  le modèle choisit de le consulter).
- **Mode Investigation** (niveau `research`) : recherche multi-tours à haute
  fiabilité pour les questions complexes — le mode est **très lent**
  (plusieurs minutes), l'UI l'annonce explicitement et l'ETA de la génération
  est plafonnée à 30 min au lieu de 5. `ChatInvestigationService` (routé par
  `ChatStreamService` pour ce niveau) boucle de 2 à 4 tours : planification
  initiale (profil interne, la question brute en repli) → recherche
  SearXNG + extraction plein texte (sources dédupliquées par URL entre les
  tours, 8 sources nouvelles max par tour pour que le recoupement dispose
  encore de matière, 20 sources cumulées max) → **évaluation** (profil
  `research`, raisonnement maximal, JSON strict
  `answer`/`research_more`/`ask_user` avec `next_queries`/`missing`).
  **`answer` n'est acceptée qu'à partir du 2e tour** (`MIN_TURNS`) : le prompt
  d'évaluation l'interdit au tour 1, et la boucle ignore une conclusion trop
  précoce (repli sur les requêtes de l'évaluation, sinon sur des angles de
  recoupement dérivés de la question) — le minimum est garanti côté code.
  `answer` (ou épuisement des tours, ou JSON invalide après le tour minimal —
  repli sûr) → synthèse finale streamée sur toutes les sources
  cumulées, section « Limites » obligatoire, pas de limite de mots ;
  `research_more` → nouveau tour avec les requêtes de l'évaluation ;
  `ask_user` → message streamé demandant à l'utilisateur les informations
  manquantes (les sources déjà collectées accompagnent la demande, la
  réponse se fait dans la conversation en gardant le mode sélectionné) ; reste
  valable à tout tour, ce n'est pas une conclusion.
  Les prompts (évaluation, synthèse, clarification) sont figés dans le
  service. Le profil `research` du middleware (max_tokens 8000,
  temperature 0.1, reasoning_effort high) doit exister côté middleware —
  l'admin l'édite via `PUT /admin/config`.
- **Middleware (config dynamique)** : les paramètres des profils et du serveur
  vivent dans `/var/lib/local-research-agent/llm-config.json` (`llm_config.py`,
  sections « profiles » = effet immédiat par requête, « server » = paramètres
  de démarrage llama-server lus par `llm_supervisor.py`). `GET/PUT /admin/config`
  (même token Bearer) ; si la section serveur change, le middleware fait
  redémarrer le backend par le superviseur (commandes socket
  `research`/`restart`/`status`) — refus 409 si une génération est en cours,
  rollback automatique vers la dernière config connue si le démarrage échoue.
  Code source backupé hors git (`~/Nextcloud/Logiciels/local-research-agent`),
  déployé dans `/opt/local-research-agent/app` sur le serveur home.
- **Mode pro** : `MistralApiClient` appelle `https://api.mistral.ai/v1/chat/completions`
  (`MISTRAL_API_KEY`, modèle `MISTRAL_MODEL`, défaut `mistral-large-latest`),
  prompt système « expert » (fact-check, « je ne sais pas » plutôt
  qu'halluciner). L'usage cumulé est suivi par nos soins dans `KeyValue`
  (`ChatProUsage`) et exposé via `GET /api/chat/quota`.
- **Complétions IA « bureau » (Euro-Office)** : le plugin IA du document
  server Euro-Office (`.59`, sidebar de complétion/modification des
  documents Nextcloud) appelle l'endpoint compatible OpenAI
  `POST /api/chat/office/(chat/)?completions` via le `/ai-proxy` du DS
  (provider « Minichat » déclaré dans les AI settings de son panneau
  d'admin, JWT de session vérifié par le DS, bearer `OFFICE_AI_TOKEN`
  vérifié par le contrôleur — même modèle d'accès que les ingestions
  solaire/home). `ChatOfficeCompletionsService` relaie les messages du
  plugin intacts (contexte du document + échanges d'outils : assistant
  `tool_calls`, rôle « tool ») avec l'identité du Minichat en tête, et
  relaye les tool_calls natifs de la réponse (Mistral les émet face à un
  historique d'agent, même sans paramètre `tools` — sans ce relais la
  réponse semblait vide). Backend relu à chaque requête : clef
  KeyValue `office_ai_backend` (`local`/`pro`, bascule à chaud globale
  dans l'admin « Chat IA », section « Complétions bureau » — refus si
  `MISTRAL_API_KEY` est absente), à défaut `OFFICE_AI_BACKEND` (env,
  défaut `local` — middleware LLM, paramètres de la requête transmis
  tels quels — pas de « level », le middleware valide les profils
  contre une liste blanche) ou `pro` (Mistral). Un backend occupé
  (409) ou indisponible renvoie une réponse OpenAI au message lisible au
  lieu d'une erreur HTTP qui casserait la sidebar. Le chemin local passe
  au middleware le profil dédié `office` (raisonnement léger, budget
  large — éditable dans l'admin « Chat IA », comme les autres profils).
- **Mémoire (S4)** : après chaque réponse, un job `SummarizeChatMessage`
  (sweep cron toutes les minutes, messages terminés depuis plus d'1 min)
  génère résumé + mots-clés de l'échange et consolide le profil durable dans
  `ChatUserProfile`. Les résumés pertinents sont injectés dans le prompt des
  modes locaux comme du mode pro : recherche LIKE scopée user sur les
  mots-clés, comparaison normalisée (minuscules, accents pliés, pluriel
  naïf), score pondéré par la récence (+2 < 7 j, +1 < 30 j) et daté dans le
  prompt. Les anciens résumés restent valides : seul le nouveau message est
  résumé (plus de ré-indexation de toute la conversation à chaque échange).
  Re-summarize forcé : `php bin/console app:chat:summarize [--message-id=N]`.
- **Consultation des conversations passées** : `ChatConversationSearchService`
  interroge l'historique de l'utilisateur courant (conversations actives et
  archivées, conversation courante exclue, aucune fuite cross-user) : mots
  significatifs de la requête en LIKE sur le contenu, le résumé, les mots-clés
  et le titre (`ChatMessageRepository::searchUserHistory`), puis score (mots
  trouvés + bonus de récence de la mémoire), deux extraits par conversation et
  extrait court centré sur le premier mot. Le modèle ne voit que titre, date
  et extrait. Deux déclencheurs selon le mode : outil `past_conversations` en
  **mode Assistant** (c'est la boucle d'outils qui décide), et décision
  automatique `ChatConversationSearchService::recall` en **Réflexion** et
  **Investigation** (JSON strict `{"query": …}` ou `{"answer": true}`, profil
  du mode) dont le bloc est ajouté à la synthèse. Le mode Recherche reste
  volontairement simple : une seule planification, sans consultation de
  l'historique. Une décision illisible ou un middleware indisponible n'est
  jamais bloquant : la consultation est simplement omise.
- **Archivage** : au-delà de 10 conversations actives par utilisateur, la
  plus ancienne est archivée automatiquement à la création d'une nouvelle
  (jamais supprimée) ; `PATCH /api/chat/conversations/{id}/archive` pour
  (dés)archiver depuis l'UI (onglets Actives/Archivées).
- **UI** : page `/chat` (twig + `assets/chat.js`, logique pure testable dans
  `assets/chatLogic.cjs`), sélecteur de mode Recherche/Réflexion/Pro, contenu
  LLM rendu en `textContent` uniquement. Sélectionner une conversation dont
  le dernier message assistant est `pending`/`running`/`waiting` (changement
  de conversation, rechargement de page, flux interrompu) **re-attache**
  automatiquement le relais SSE : le texte déjà généré est rejoué puis la fin
  suivie en direct ; le polling 3 s ne reste qu'en repli si le ré-attachement
  échoue. **Bouton Stop** : annulation réelle de la génération —
  `POST .../messages/{id}/stop` pose le statut `stopped` (statut terminal,
  verrou libéré immédiatement) ; le worker le détecte à son prochain point
  d'émission (token/étape, lecture DB bornée à 1/16 des événements), persiste
  le texte partiel déjà streamé, publie « stopped » et la fermeture du flux
  HTTP libère le verrou du middleware. Le flux SSE attaché se termine sur
  l'événement `stopped` avec l'état final cohérent ; pas de résumé mémoire ni
  de notification push sur un message arrêté, pas de ré-attachement (statut
  terminal). Un message arrêté ne se relance pas (retry = messages en erreur
  uniquement) : renvoyer la question crée un nouvel échange.
- **Générations interrompues** : le verrou de génération est global par
  utilisateur (`hasRunningAssistantMessage` : un message assistant
  `pending`/`running`/`waiting` bloque tout nouvel envoi **et** toute
  suppression de conversation). Le handler clôt lui-même ses erreurs, mais un
  worker tué en pleine génération (redéploiement, kill) laissait le message en
  `running` pour toujours : sweep cron toutes les minutes
  (`ChatStaleGenerationSweepHandler`) qui passe en `error` (« Génération
  interrompue… Relancez la réponse ») les messages dont `started_at` — réécrit
  à chaque tentative, relances « modèle indisponible » comprises, et à défaut
  `created_at` — date de plus de 30 min. L'utilisateur retrouve la main et
  peut relancer la réponse (endpoint `retry`, réservé aux messages en erreur).
- **Progression/ETA** : `ChatStreamProgress` cale la barre sur une longueur
  ATTENDUE de réponse — moyenne glissante EWMA par profil (`standard`/`deep`/
  `research`/`assistant`/`pro`, `KeyValue` `chat_reply_tokens_rolling`,
  plafonnée par `max_tokens`) et non le plafond lui-même, que les réponses
  n'atteignent presque jamais. Les jetons comptés sont ceux réellement reçus
  (un événement SSE = un jeton), plus l'estimation `caractères / 4`.
  L'ETA est calibrée sur les mesures du moteur : le client demande
  `stream_options.include_usage`, llama.cpp renvoie `usage` (jetons de prompt
  et de sortie) et `timings` (débits pré-remplissage/génération) dans le
  dernier événement du flux, que le middleware transmet tel quel.
  `ChatProgressStats` en déduit, par profil, le débit de génération, le débit
  de pré-remplissage et le ratio caractères/jeton (`KeyValue`
  `chat_throughput_stats`) : l'ETA existe donc dès la PREMIÈRE seconde
  (attente du premier jeton + génération attendue) au lieu d'apparaître après
  12 jetons, et le débit appris prend le relais tant que le débit observé n'est
  pas fiable. Chaque étape du pipeline est chronométrée par `ChatStreamService`
  (mêmes clés par profil, `KeyValue` `chat_stage_timings`) : l'événement
  `stage` porte un `eta_seconds` couvrant le reste de l'étape courante puis les
  étapes suivantes (durée de synthèse = longueur attendue / débit appris), si
  bien que l'attente est chiffrée pendant la recherche et la lecture des pages,
  pas seulement pendant la génération. Plafonds : 300 s (30 min en
  Investigation) ; côté client l'ETA est lissée (EMA), reprise telle quelle au
  changement d'étape, la barre ne recule jamais, et le temps écoulé s'affiche
  quand l'ETA est inconnue.
- **Journal d'étapes et liens consultés** : le flux émet `stage`
  (message + progression + ETA) et, dès la sortie de SearXNG, `links` (sources
  trouvées, numérotées) — le mode Investigation en émet un par tour. L'UI
  empile une ligne par étape, la précédente restant affichée et marquée
  « terminé », avec les liens consultés sous l'étape de recherche.
- **Réglages (admin)** : page `/ornithorynque/chat-ia` (`ROLE_ADMIN` + CSRF)
  pilotant tous les paramètres LLM via `ChatAdminService`, avec un paragraphe
  d'aide par paramètre : profils par mode (effet immédiat), paramètres serveur
  (redémarrage auto), recherche shopping par mode et limites de longueur de
  réponse (première réponse courte — défaut 120 mots, échanges suivants —
  défaut 300, 0 = illimité). Les prompts système ne sont **pas** éditables :
  ils vivent dans le code des services de chat, avec les placeholders
  `{language}` (toujours « français », le Minichat étant exclusivement
  francophone), `{french_context}`, `{preferred_sources}`, `{length_rule}`. Snapshot des profils
  en `KeyValue` (`chat_llm_profiles`) pour l'estimation de progression du flux.
  Affiche aussi l'état du middleware (`GET /health` : LLM/SearXNG/génération
  en cours) et les profils mémorisés des utilisateurs, réinitialisables
  (`POST /ornithorynque/chat-ia/profile/{id}/reset`).

## Règles de sécurité transverses

- Aucun secret dans le dépôt Git : `.env` locaux (0600), archive GPG pour la
  prod, secrets du collecteur dans `secrets/tuya.env`.
- Le broker MQTT n'écoute que le LAN, avec authentification et ACL par compte.
- Le serveur public n'ouvre que les ports nécessaires ; le collecteur initie
  la connexion sortante (pas d'entrée réseau sur le serveur home).
- Lecture seule côté onduleur : jamais de commande DP105/DP108.
