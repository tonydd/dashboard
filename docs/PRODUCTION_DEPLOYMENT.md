# Déploiement Docker en production

Le service Caddy Docker termine le TLS et sert de point d'entrée au dashboard et à Nextcloud. Docker fournit également Symfony en `APP_ENV=prod`, MySQL, Valkey et les workers Scheduler et Messenger. L'image Symfony utilise PHP 8.4 avec Apache interne ; Composer s'exécute uniquement pendant le build de l'image.

Services et ports :

- Le projet externe `caddy-front` publie les ports TCP 80/443 et UDP 443 ; ses volumes persistent les certificats et la configuration. Il termine le TLS et sert de proxy : `compose.prod.yml` ne contient plus de service `web`.
- `php` sert Symfony/Apache sur `127.0.0.1:9100` par défaut.
- `php` sert aussi `/apk/*` en statique depuis le volume nommé `apk_media` (APK du client Android). Le
  déploiement ne remplit ni ne recrée ce volume : le binaire y est déposé une fois, selon
  `docs/CAMERA_APP_ROLLOUT.md`.
- `scheduler` exécute `messenger:consume scheduler_default` et redémarre automatiquement.
- `messenger` exécute `messenger:consume async` et redémarre automatiquement.
- `webcam-ws` exécute le serveur de signalisation caméra (`app:camera:ws`) sur `127.0.0.1:9102` par défaut ; il ne dépend pas de MySQL (jetons signés HMAC avec `APP_SECRET`).
- `database` utilise un volume Docker persistant et n'expose aucun port à l'hôte.
- `valkey` n'expose aucun port à l'hôte; son volume persistant et AOF conservent les files Messenger lors d'un redémarrage.

## Proxy Caddy

La configuration et les procédures du proxy se trouvent dans le projet indépendant `~/Nextcloud/Logiciels/Caddy-front`, copié dans `/home/deploy/caddy-front` sur le serveur. Il route les domaines dashboard et ancien domaine API vers Symfony, `/camera-ws` vers `webcam-ws`, Nextcloud via le tunnel hôte sur le port 8888, Euro-Office via le tunnel 8889 et Immich via le port 2283/2284. Le service d'images utilise le port hôte 9000 et exige le jeton de slideshow. L'ancien domaine API reste actif par précaution ; le site de test n'est plus servi. `host.docker.internal` est relié à la passerelle Docker de l'hôte : les tunnels doivent être accessibles depuis celle-ci, sans être accessibles depuis Internet.

Caddy obtient et renouvelle ses certificats automatiquement ; les domaines doivent résoudre vers le serveur et les ports 80/443 être accessibles depuis Internet. Ne pas supprimer `caddy_data` lors d'un redéploiement et inclure ce volume dans les sauvegardes. Caddy est le seul terminateur TLS : l'Apache hôte et son timer Certbot ne sont plus utilisés.

Laisser `CAMERA_WS_URL` vide dans le `.env` Symfony : le navigateur déduit automatiquement `wss://…/camera-ws`. Les intégrations utilisent `/api/...`. Sans images `.jpg` locales, `/api/background` répond `404`.

## Relais TURN (caméra)

> État 2026-12-16 : le conteneur TURN tourne sur public-server et a passé
> l’allocation authentifiée. Le compose source et le compose déployé utilisent
> maintenant l’option set compatible avec coturn/coturn:4.19.2. Les ports
> publics côté Ionos restent à ouvrir.

Le serveur de signalisation ne relaie que du SDP : deux pairs derrière des NAT symétriques ne se
connectent jamais sans relais. Le relais TURN (coturn) est donc **un projet Compose séparé sur le
serveur public**, pas un service de `compose.prod.yml` :

- TURN transporte de l'UDP (3478 et la plage de relais 49160-49260) et l'autossh qui publie les
  services du serveur home ne forwarde que du **TCP** : aucune redirection de port SSH ne peut
  exposer ces ports. coturn doit tourner sur la machine qui porte l'IP publique.
- Le garder hors de `compose.prod.yml` évite qu'un redéploiement du dashboard coupe les flux
  relayés des téléphones caméra.

Fichiers fournis dans le dépôt : `Docker/turn/compose.yml` et `Docker/turn/.env.turn.example`.

```bash
# sur le serveur public
mkdir -p ~/turn && cp -r Docker/turn/* ~/turn/
cd ~/turn && cp .env.turn.example .env.turn && chmod 600 .env.turn
# renseigner PUBLIC_IP et CAMERA_TURN_SECRET (openssl rand -hex 32)
docker compose --env-file .env.turn -f compose.yml up -d
docker compose --env-file .env.turn -f compose.yml logs -f
```

Ports à ouvrir sur le pare-feu du serveur public (et dans le pare-feu de l'hébergeur, qui accepte les
**plages** : `49160-49199` compte pour une seule règle, trois règles au total) :

| Port | Protocole | Usage |
|---|---|---|
| `3478` | UDP et TCP | écoute TURN (`turn:` et repli TCP pour les réseaux filtrants) |
| `49160-49199` | UDP | plage de relais : **une** règle pour toute la plage, une session relayée simultanée par port |

Caddy-front ne détient que TCP 80/443 et UDP 443 : aucun conflit, et coturn ne doit surtout pas être
placé derrière Caddy (ce n'est pas du HTTP).

Aucun nom de domaine n'est nécessaire : `turn:<IP publique>:3478` suffit, les clients ICE n'exigent
pas de DNS. Un sous-domaine (`turn.<domaine>`, enregistrement A) ne devient utile que pour passer à
`turns:` sur 5349 avec un certificat dédié, ou pour survivre à un changement d'IP.

Côté Symfony, dans le `.env` chiffré (jamais dans `.env.compose.prod`) :

| Variable | Valeur |
|---|---|
| `CAMERA_TURN_URLS` | `turn:<IP publique>:3478?transport=udp,turn:<IP publique>:3478?transport=tcp` |
| `CAMERA_TURN_SECRET` | **identique** au `CAMERA_TURN_SECRET` de `.env.turn`, sinon toute allocation est refusée |
| `CAMERA_TURN_TTL` | durée des credentials éphémères en secondes (défaut `3600`) |

Tant que `CAMERA_TURN_URLS` ou `CAMERA_TURN_SECRET` est vide, `POST /api/camera/token` ne renvoie
pas de champ `iceServers` et les clients (web comme Android) restent en STUN public : le relais peut
donc être déployé après coup, sans redéploiement des clients.

Vérification, dans cet ordre :

```bash
# 1. le relais répond et accepte un credential calculé comme Symfony
turnutils_uclient -v -u "$(date -d '+1 hour' +%s):test" \
  -w "$(printf '%s' "$(date -d '+1 hour' +%s):test" | openssl dgst -sha1 -hmac "$CAMERA_TURN_SECRET" -binary | base64)" \
  -p 3478 <IP publique>

# 2. le jeton publié par l'API contient bien les serveurs ICE
curl -s -X POST https://<domaine>/api/camera/token \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: <csrf>" \
  -d '{"role":"viewer"}'
```

Compter ~1,5 à 2 Mbit/s de bande passante par flux **relayé** (le P2P direct reste prioritaire et ne
consomme rien sur le serveur). Dimensionnement de la plage : un port par session relayée simultanée ;
40 ports suffisent pour plusieurs téléphones, et l'élargir ne demande qu'une règle de plus côté
pare-feu et un redémarrage de coturn.

## Configuration et secrets

Le script de déploiement s'attend à trouver dans l'archive GPG, extraite sous `/dev/shm` :

- `.env` : variables Symfony et secrets backend existants.
- `.env.compose.prod` : paramètres MySQL Docker et, facultativement, le dossier hôte des fonds d'écran (`BACKGROUND_HOST_PATH`), basé sur `.env.compose.prod.example`.
- `database.sql.gz` : export initial de la base MySQL existante, requis uniquement lors du premier déploiement dans un volume vide.

Ces fichiers doivent être à la racine de l'archive, pas dans un sous-dossier. `.env.compose.prod.example` et `.env.example` sont des modèles du dépôt, pas des fichiers à inclure dans l'archive. Le script exige `.env` et `.env.compose.prod`, ainsi que le dump uniquement si le volume MySQL Docker est vide.

La configuration serveur de la météo et du nom de station carburant se place dans le `.env` Symfony chiffré sous `OPENWEATHERMAP_API_URL`, `OPENWEATHERMAP_API_KEY`, `OPENWEATHERMAP_LAT`, `OPENWEATHERMAP_LON`, `OPENWEATHERMAP_UNITS`, `OPENWEATHERMAP_LANG` et `FUEL_API_STATION_NAME`. La clé météo reste dans l'environnement du conteneur PHP et n'est jamais intégrée aux assets ni renvoyée au navigateur. Le jeton `BACKGROUND_TOKEN`, ou l'ancien `VITE_BACKGROUND_TOKEN`, est requis par Caddy pour protéger le service d'images : le script Caddy-front le récupère dans l'environnement PHP et refuse un jeton vide ou contenant d'autres caractères que lettres, chiffres, `_` et `-`. Il est ajouté à l'URL de l'image et est donc visible dans le navigateur. Les anciens fichiers `.env.production.vue` ou `.env.vue` restent facultatifs ; les nouveaux noms sans `VITE_` sont prioritaires.

`THERMOR_API_TOKEN` est facultatif : sans cette variable, la lecture de l'état du chauffe-eau reste disponible, mais les commandes de pilotage répondent `503` jusqu'à sa configuration.

### Infrastructure Web Push

Les inscriptions sont accessibles depuis la page Notifications ; les administrateurs y gèrent les envois, rappels et règles. Les variables `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` et `VAPID_SUBJECT` sont facultatives et vides par défaut, mais nécessaires pour envoyer. Les placer ensemble dans le `.env` Symfony de l'archive chiffrée, et non dans `.env.compose.prod` : ce fichier Symfony alimente les services `php`, `scheduler` et `messenger` sans être remplacé par l'interpolation Compose. Le sujet est une URL HTTPS ou une adresse de contact `mailto:`.

Sur une base existante, la migration `Version20261202130000` doit être appliquée avant l'utilisation de la page ; prévoir une sauvegarde et noter que le script de déploiement applique les migrations après le démarrage de MySQL.

Les services `scheduler` et `messenger` doivent tous deux fonctionner : le premier recherche chaque minute les livraisons en attente, le second les transmet. Une acceptation par le fournisseur ne garantit pas la réception sur l'appareil et un doublon reste possible après un incident. Les livraisons terminées sont purgées après sept jours.

Les rappels sont également balayés chaque minute par `scheduler`. Ils utilisent `APP_TIMEZONE` pour le calcul des dates et les deux workers pour l'envoi. Après un arrêt, le rattrapage est limité à 24 heures et une récurrence ne produit que sa dernière échéance ; les détails des calendriers et des états sont décrits dans [la configuration locale](LOCAL_SETUP.md#infrastructure-web-push).

Les règles conditionnelles utilisent aussi ce balayage et les deux workers ; une règle météo active ajoute une collecte OpenWeatherMap toutes les 15 minutes. Vérifier le quota du fournisseur et la fraîcheur des sources décrite dans [la configuration locale](LOCAL_SETUP.md#infrastructure-web-push).

Le proxy doit servir `/notification-worker.js` à la racine en HTTPS. Les conditions d'installation, notamment sur iOS/iPadOS, et la réactivation après révocation ou expiration sont décrites dans [la configuration locale](LOCAL_SETUP.md#infrastructure-web-push).

Le fichier frontend optionnel `DASHBOARD_ENV_FILE`, chargé ensuite par `php`, ne doit pas définir ces variables : il primerait sur le fichier Symfony pour ce seul service.

Générer la paire avec la procédure protégée de [configuration locale](LOCAL_SETUP.md#infrastructure-web-push), puis transférer le fichier obtenu par un canal sécurisé et reporter ses valeurs dans le `.env` Symfony de l'archive chiffrée. Supprimer ensuite les copies en clair ; ne jamais afficher ou journaliser la clé privée, la placer dans une commande ou l'exposer au navigateur. Limiter l'accès à l'archive, aux environnements des conteneurs et à Docker.

Pour la rotation, générer une nouvelle paire, remplacer les deux clés simultanément dans l'archive et redéployer afin de recréer `php`, `scheduler` et `messenger` avec les mêmes valeurs. Prévoir une réactivation sur chaque appareil inscrit avec l'ancienne clé publique ; ne pas supprimer l'ancienne paire avant d'avoir organisé cette transition.

Pour préparer l'archive, partir de l'archive actuelle, la déchiffrer dans un dossier temporaire sous `/dev/shm`, puis y ajouter ou remplacer `.env.compose.prod`. Copier les valeurs du modèle `.env.compose.prod.example` et renseigner les identifiants MySQL et les ports loopback libres (`9100` pour PHP et `9102` pour la caméra par défaut).

Deux scripts modifient l'archive chiffrée en place (déchiffrement en RAM, vérification post-réencrypt, sauvegarde `.bak` puis remplacement atomique) :

```sh
scripts/update-prod-env.sh NOM VALEUR              # met à jour la variable dans tous les .env* où elle existe déjà
scripts/add-prod-env.sh NOM VALEUR FICHIER         # ajoute ou met à jour la variable dans un fichier précis
```

Deux autres scripts lisent l'archive sans la modifier :

```sh
scripts/read-prod-env.sh NOM FICHIER               # affiche la valeur de la variable (praticable en $(...))
scripts/copy-prod-env.sh SRC CIBLE VAR[=CIBLE_VAR]… # copie des variables d'un membre à l'autre, une seule phrase secrète
```

Par exemple pour la signalisation caméra : `scripts/add-prod-env.sh CAM_WS_BIND_PORT 9102 .env.compose.prod`. Pour récupérer les intégrations météo depuis l'ancien `.env` du frontend Vue : `scripts/copy-prod-env.sh .env.vue .env VITE_OPENWEATHERMAP_API_KEY=OPENWEATHERMAP_API_KEY VITE_OPENWEATHERMAP_LAT=OPENWEATHERMAP_LAT VITE_OPENWEATHERMAP_LON=OPENWEATHERMAP_LON`. Les variables absentes de la source sont ignorées avec un avertissement, et l'archive reste intacte si rien n'a été copié. Les scripts détectent le mode GPG de l'archive (clé publique ou symétrique) et le conservent au réencrypt. `BACKGROUND_HOST_PATH` est facultatif; s'il est omis, Compose utilise `./symfony/var/backgrounds` dans le checkout de déploiement. Générer des mots de passe MySQL distincts, de préférence hexadécimaux, et ne jamais committer le fichier réel. Recréer ensuite le `tar.gz`, le chiffrer avec le même mécanisme GPG que l'archive actuelle, puis vérifier que le script `gpg --decrypt ... | tar xz` peut le lire. Ne remplacer l'archive de production qu'après cette vérification.

Le backend utilise toujours `BACKGROUND_PATH` pour servir le fond d'écran quotidien via `/api/background`. Si aucun fichier `.jpg` n'est présent dans le dossier monté, le déploiement ne bloque plus, mais cette route ne pourra pas fournir d'image.

Pour créer le dump initial depuis la base MySQL actuelle, exécuter par exemple `mysqldump -u UTILISATEUR -p --single-transaction --routines --triggers --events --databases NOM_BASE | gzip > /dev/shm/database.sql.gz`, puis vérifier le résultat avec `gzip -t /dev/shm/database.sql.gz`. Le dump contient les données de production : le garder temporairement en RAM et le chiffrer dans l'archive. Conserver également une sauvegarde indépendante avant la bascule. Les redéploiements suivants n'ont pas besoin de `database.sql.gz` tant que le volume Docker contient déjà les tables.

Le fichier Symfony et les identifiants MySQL restent dans `/dev/shm`; le `.env` Symfony est injecté au runtime. Aucun secret n'est incorporé aux assets Twig/JavaScript. Les mots de passe MySQL utilisés dans `DATABASE_URL` doivent être URL-safe; des secrets hexadécimaux conviennent.

## Données MySQL

Le premier démarrage crée une base vide dans le volume `database_data`. Le script refuse d'appliquer les migrations si aucune table n'existe et qu'aucun export initial n'est fourni. Le dump `database.sql.gz` doit provenir d'une sauvegarde cohérente de la base actuelle; le script ne réimporte pas ce dump lors des déploiements suivants si la base contient déjà des tables.

Avant le tout premier déploiement, créer l'export depuis l'ancienne base avec `mysqldump --single-transaction --databases <nom_base> | gzip` et l'ajouter à l'archive chiffrée. Conserver également une sauvegarde indépendante avant toute bascule.

Prévoir des sauvegardes régulières du volume de production. Les migrations sont exécutées après le démarrage et la vérification de MySQL.

## Déploiement et exploitation

Remplacer l'ancien script de déploiement par `scripts/deploy-prod.sh`. Il clone le dépôt, déchiffre les secrets en RAM, construit et démarre les services, importe le dump uniquement au premier démarrage et applique les migrations. La branche à déployer se passe en premier argument (défaut `main`) :

```sh
scripts/deploy-prod.sh            # branche main
scripts/deploy-prod.sh revamp-front
```

La validation, la bascule et le retour arrière du proxy sont documentés dans le projet Caddy-front. Son script lit le jeton d'images depuis le conteneur PHP et le transmet à Caddy ; toute personne ayant accès à Docker peut le consulter. Ne pas publier les sorties de `docker inspect` ni les URLs d'images contenant ce jeton.

Les services Docker `scheduler` et `messenger` remplacent respectivement le worker de tâches planifiées et le consommateur de messages async. Valkey persiste les files avec AOF dans son volume Docker; inclure ce volume dans la stratégie de sauvegarde/récupération. Pour les déploiements suivants, l'archive peut omettre `database.sql.gz`.

Le scheduler relève les départs de Soultz-sous-Forêts depuis Train Nomade toutes les deux minutes. Le calendrier des déchets 2026–2027 est importé en base par migration ; une nouvelle extraction et une migration sont nécessaires pour 2028.

Après avoir vérifié que le worker Docker `dashboard-prod-scheduler-1` fonctionne, désactiver l'ancien worker Supervisor. Si aucun autre programme n'est géré par Supervisor :

```sh
sudo supervisorctl stop symfony_scheduler
sudo mv /etc/supervisor/conf.d/symfony_scheduler.conf /etc/supervisor/symfony_scheduler.conf.disabled
sudo supervisorctl reread
sudo supervisorctl update
sudo systemctl disable --now supervisor
```

Le script de déploiement n'interagit plus avec Supervisor et ne demande donc plus son mot de passe sudo.

Les commandes Compose utilisent le nom de projet fixe `dashboard-prod` afin de conserver le même volume MySQL entre les déploiements :

```sh
docker compose -p dashboard-prod --env-file /dev/shm/.../.env.compose.prod -f compose.prod.yml ps
docker compose -p dashboard-prod --env-file /dev/shm/.../.env.compose.prod -f compose.prod.yml logs -f web php scheduler messenger webcam-ws database valkey
```

Le volume `camera_media` est purgé automatiquement (budget disque, cf. `docs/CAMERA_WEBSERVICE.md` §7.3). Les MP4 de conversions échouées peuvent être inspectés puis purgés avec `php bin/console messenger:failed:show` et `php bin/console messenger:failed:remove`, à exécuter dans le conteneur `messenger`.
