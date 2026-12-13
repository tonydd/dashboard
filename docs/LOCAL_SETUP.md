# Lancer le dashboard localement

## Architecture

- `symfony/templates/dashboard/` : pages `/tablet` et `/slideshow` rendues par Twig.
- `symfony/` : API Symfony 7.4/PHP servie sur `http://localhost:8000`.
- `db` : MySQL 8.0, publié sur `localhost:33061`.
- `valkey` : cache partagé Symfony, sessions et files Messenger async, publié uniquement sur `127.0.0.1:6379`.
- Docker Compose orchestre Symfony, MySQL et Valkey.

## Prérequis

Docker Engine avec la commande `docker compose` est recommandé. Pour un lancement sans Docker :

- PHP 8.4+
- Extension PHP Redis
- Composer 2
- MySQL 8
- Valkey 8

## Configuration

1. Copier `.env.example` en `.env` à la racine pour la configuration Docker :

   ```sh
   cp .env.example .env
   ```

2. Renseigner au besoin `OPENWEATHERMAP_API_KEY`, `OPENWEATHERMAP_LAT`, `OPENWEATHERMAP_LON`, `FUEL_API_STATION_NAME` et `BACKGROUND_TOKEN` dans ce fichier. La clé OpenWeatherMap est passée uniquement au conteneur PHP; elle n'est jamais rendue dans le HTML ou les assets. `BACKGROUND_TOKEN` est ajouté à l'URL de l'image du slideshow et sera visible dans la requête du navigateur. Les anciennes variables `VITE_OPENWEATHERMAP_*`, `VITE_FUEL_API_STATION_NAME` et `VITE_BACKGROUND_TOKEN` sont aussi acceptées par Docker Compose pour faciliter la migration.

3. Pour lancer Symfony directement sans Docker, configurer ces valeurs dans `symfony/.env.local` avec les noms `OPENWEATHERMAP_*` (sans le préfixe `VITE_`). Les widgets non configurés affichent un état d'indisponibilité.

La page tablette rend immédiatement les valeurs métier déjà stockées. Météo et actualités commencent en état de chargement, puis sont demandées au navigateur après l'affichage de la page afin qu'une panne lente d'un fournisseur ne retarde pas le HTML.

4. Démarrer Docker Compose :

   ```sh
   docker compose up --build
   ```

5. Initialiser la base Symfony :

   ```sh
   docker compose exec php sh -c 'cd /var/www/html && php bin/console doctrine:migrations:migrate --no-interaction'
   ```

Symfony sert directement le dashboard sur `http://localhost:8000/tablet` et `http://localhost:8000/slideshow`.

## Base de données

Compose injecte dans le conteneur PHP une `DATABASE_URL` vers le service MySQL `db`; elle suit `MYSQL_ROOT_PASSWORD` et `MYSQL_DATABASE` du `.env` racine. PHPUnit utilise la suffixe `_test` configuré par Doctrine, donc sa base est `${MYSQL_DATABASE}_test`.
Le conteneur utilise aussi `VALKEY_URL` et `MESSENGER_TRANSPORT_DSN`, définis avec les valeurs par défaut `redis://valkey:6379` et `redis://valkey:6379/messages`. Valkey héberge le cache applicatif Symfony (dont le cache de résultats Doctrine en production), les sessions et le transport async Messenger. Les sessions restent isolées sur le gestionnaire mock-file dans l'environnement de test. Twig garde ses templates compilés sur disque et PHP OPcache reste en mémoire partagée.

```dotenv
DATABASE_URL="mysql://root:root@db:3306/symfony?serverVersion=8.0.39&charset=utf8mb4"
```

Pour initialiser la base de test puis lancer PHPUnit dans Docker :

```sh
docker compose exec php sh -c 'cd /var/www/html && php bin/console doctrine:database:create --if-not-exists --env=test && php bin/console doctrine:migrations:migrate --no-interaction --env=test'
docker compose exec php sh -c 'cd /var/www/html && php bin/phpunit'
```

Les parcours navigateur Playwright et leur matrice de couverture sont documentés dans [`docs/TESTING.md`](TESTING.md).

Pour lancer Symfony directement depuis l’hôte, définir `DATABASE_URL` dans `symfony/.env.local` avec l’adresse publiée, par exemple `mysql://root:root@127.0.0.1:33061/symfony?serverVersion=8.0.39&charset=utf8mb4`.
Le lancement direct requiert aussi l'extension PHP Redis et Valkey accessible via `VALKEY_URL` (par défaut `redis://127.0.0.1:6379`). Pour traiter les messages async depuis l'hôte, définir `MESSENGER_TRANSPORT_DSN=redis://127.0.0.1:6379/messages` et lancer un consommateur `messenger:consume async`.

Les paramètres MySQL et le dossier hôte des fonds d’écran peuvent être adaptés dans `.env` avec `BACKGROUND_HOST_PATH`. Docker utilise `./symfony/var/backgrounds` par défaut.

## Infrastructure Web Push

Les appareils peuvent être inscrits depuis la page « Notifications » accessible depuis Statut. Les trois variables peuvent rester vides sans empêcher le démarrage, mais l'envoi exige une configuration VAPID valide.

Sur une base existante, appliquer les migrations avant d'ouvrir la page Notifications : la migration `Version20261202130000` crée les tables nécessaires. La commande locale figure dans les étapes de démarrage ci-dessus.

L'envoi manuel depuis la page Notifications est réservé aux administrateurs et exige l'identité secrète d'un appareil actif. Il met les notifications en attente pour les autres appareils actifs. Les envois acceptés sont limités globalement à 10 par minute dans Valkey ; si Valkey est indisponible, la limite ne peut pas être vérifiée et la requête échoue.

La reprise nécessite les deux consommateurs `scheduler_default` et `async` décrits ci-dessous. Le scheduler recherche les livraisons en attente chaque minute, y compris après un arrêt ; une livraison confirmée par le fournisseur n'atteste pas sa réception par l'appareil. Les erreurs temporaires sont retentées au maximum trois fois au total ; un abonnement expiré (404 ou 410) est désactivé. Le fournisseur conserve le message au maximum une heure. Un incident après l'acceptation peut produire un doublon. Les données de livraison terminées sont purgées après sept jours.

Les administrateurs créent et gèrent les rappels sur la page Notifications. Les dates sont saisies dans `APP_TIMEZONE` (par défaut `Europe/Paris`) et stockées en UTC ; tous les services doivent utiliser le même fuseau. Si ce fuseau change, vérifier et modifier les rappels existants : leur prochaine échéance déjà enregistrée ne change pas automatiquement. La saisie guidée propose des intervalles divisant 60 minutes, des jours de semaine et des mois ; les intervalles mensuels divisant 12 sont ancrés sur janvier. Le mode avancé accepte cinq champs cron numériques (listes, plages et pas). La prévisualisation indique l'expression exécutée et la prochaine échéance. Une heure inexistante est sautée pour une récurrence et refusée pour une saisie ponctuelle ; une heure répétée ne déclenche qu'à sa première occurrence. Le 29, 30 ou 31 d'un mois absent est sauté, sans report. La date de fin est incluse.

Après un arrêt du scheduler, les rappels uniques sont rattrapés pendant 24 heures ; pour une récurrence seule la dernière échéance de cette fenêtre est émise. Les échéances plus anciennes sont signalées expirées. Sans appareil cible actif, l'échéance est signalée et ne sera pas rejouée. Une réactivation ignore les échéances survenues pendant la désactivation ; une échéance unique passée doit être modifiée. Modifier ou supprimer un rappel ne retire pas les notifications déjà mises en file.

Les règles conditionnelles sont évaluées chaque minute par le scheduler et partagent la file de livraison des rappels. La page Notifications permet aux administrateurs de les configurer et affiche leur état, leur mesure et leurs cibles actives. Une condition vraie à l'activation déclenche une notification ; le retour à faux réarme la règle. Une répétition facultative est comprise entre 60 secondes et 30 jours. Une mesure indisponible ne modifie pas l'état ; sans cible active, une notification due reste en attente d'une prochaine évaluation valide. La modification de la condition ou la réactivation réinitialise l'état ; les notifications déjà en file ne sont pas annulées.

L'API `GET /api/push/sources` décrit les sources, unités, opérateurs et paramètres disponibles. `POST /api/push/rules` et `PUT /api/push/rules/{id}` acceptent les champs JSON `name`, `title`, `message`, `source`, `condition` (`operator`, `threshold`, `parameter` facultatif), `repeatIntervalSeconds` (entier ou null), `enabled`, `targetAll` et `targets` (identifiants numériques). Les opérateurs numériques sont `lt`, `lte`, `eq`, `gte` et `gt` ; pour une suppression de train, seul `eq` avec un booléen est admis. `PATCH /api/push/rules/{id}/enabled` reçoit `{"enabled":true}` ou `false` ; `DELETE /api/push/rules/{id}` supprime la règle. Toutes les mutations exigent le jeton `X-CSRF-Token` de `/api/session`.

Les limites de fraîcheur sont de 30 min pour la météo (observation et collecte), 5 min pour chauffage et solaire, 15 min pour le chauffe-eau, 10 min pour les trains (avec temps réel et expiration fournisseur), 3 h pour les carburants et 36 h pour la collecte d'eau. Le score d'eau exige aussi des prélèvements datés de moins de 366 jours : une réponse vide ou non datée est indisponible pour les règles. Les collectes de déchets utilisent les dates futures du calendrier configuré. Le prochain train est identifié par son numéro et son heure prévue. Une règle extérieure active ajoute une collecte OpenWeatherMap toutes les 15 min, partagée entre les règles, en plus des requêtes météo du tableau de bord ; tenir compte de cette cadence dans le quota fournisseur. Une modification des unités météo nécessite d'attendre la prochaine collecte.

Web Push exige HTTPS, sauf sur `localhost` ; l'accès depuis un téléphone à l'adresse IP locale en HTTP ne suffit pas. Sur iOS/iPadOS 16.4 ou ultérieur, ajouter le site à l'écran d'accueil puis l'ouvrir depuis son icône avant d'activer les notifications. Le navigateur doit également prendre en charge les notifications et les service workers ; l'autorisation est demandée uniquement lors de l'activation. Si elle est refusée, la modifier dans les réglages du navigateur ou du système. Une PWA et un navigateur peuvent avoir des inscriptions distinctes sur le même appareil.

Chaque inscription conserve une identité secrète dans le stockage local du navigateur ; effacer ces données peut nécessiter un désabonnement local et une nouvelle inscription. Un appareil révoqué par l'administrateur reste désactivé jusqu'à une activation explicite sur cet appareil. Si un abonnement expire ou si la clé VAPID change, ouvrir la page Notifications et suivre l'instruction de réactivation.

En cas d'échec, vérifier d'abord la configuration VAPID, la permission et les appareils actifs dans la page, puis Valkey et les deux workers. Une règle dont la source est indisponible ou périmée attend une mesure valide ; consulter les états affichés et les journaux applicatifs sans y copier de secrets ni d'abonnements. Une mise en file ne confirme pas la réception.

Pour préparer une paire de clés, après le démarrage du conteneur PHP, générer un fichier local ignoré par Git, lisible uniquement par son propriétaire :

```sh
(umask 077; set -C; docker compose exec -T php sh -c 'cd /var/www/html && php -r '"'"'require "vendor/autoload.php"; $keys = \Minishlink\WebPush\VAPID::createVapidKeys(); echo "VAPID_PUBLIC_KEY=".$keys["publicKey"].PHP_EOL."VAPID_PRIVATE_KEY=".$keys["privateKey"].PHP_EOL;'"'"'' > .vapid-keys.local)
```

Copier les valeurs dans le `.env` racine avec un éditeur sécurisé, puis supprimer `.vapid-keys.local`. Définir aussi `VAPID_SUBJECT` comme une adresse `mailto:` de contact ou une URL HTTPS. Ne pas publier, journaliser ou transmettre la clé privée au navigateur ; éviter les commandes affichant les environnements et les secrets dans l'historique du shell. Recréer le conteneur `php` après modification de `.env` ; les workers locaux lancés avec `docker compose exec php` héritent de sa configuration. Sans Docker, utiliser `symfony/.env.local`.

Pour une rotation, générer une nouvelle paire, remplacer les deux clés ensemble et recréer le conteneur et ses workers. Les abonnements liés à l'ancienne clé publique doivent être réactivés sur chaque appareil ; conserver la paire existante tant que cette transition n'est pas organisée.

## Pilotage du mode absence

Le pilotage du chauffe-eau via l’API exige un jeton Bearer distinct, gardé côté serveur. Générer un secret puis le définir dans le `.env` à la racine :

```sh
openssl rand -hex 32
```

```dotenv
THERMOR_API_TOKEN=<secret généré>
APP_TIMEZONE=Europe/Paris
```

Pour un lancement sans Docker, définis ces variables dans `symfony/.env.local` ou exporte-les dans l’environnement du processus PHP.

Recréer le service PHP pour charger ces variables :

```sh
docker compose up -d --force-recreate php
```

Activer et désactiver le mode absence :

```sh
export THERMOR_API_TOKEN='<même valeur que dans .env>'

curl -X POST http://localhost:8000/api/thermor/absence-mode \
  -H "Authorization: Bearer $THERMOR_API_TOKEN"

curl -X DELETE http://localhost:8000/api/thermor/absence-mode \
  -H "Authorization: Bearer $THERMOR_API_TOKEN"
```

L’activation suit la séquence Overkiz du chauffe-eau : mise à l’heure, début maintenant, fin dans un an, puis activation du mode programmé (`prog`). L’API répond `202 Accepted` lorsque les commandes sont acceptées par Overkiz. L’endpoint `GET /api/thermor` continue de fournir le dernier relevé stocké.

## Planning heures creuses / heures pleines

Le relevé du chauffe-eau (`ThermorMessage`) est déclenché par cron toutes les 15 minutes (`ScheduleProvider`, `cron('*/15 * * * *')`) : un appel `/setup` par minute épuise le quota Overkiz (verrouillage du compte en prod le 2026-12-13). Le `ThermorScheduleHandler` reste vérifié chaque minute (`ThermorScheduleMessage`), mais après un refus pour quota (`ThermorRateLimitedException`) il enregistre un cooldown de 15 min dans la clé `key_value` `thermor_schedule_retry` (`ThermorScheduleService::rememberReconcileFailure()`, `RETRY_COOLDOWN_SECONDS = 900`) et `isReconcileDue()` bloque les tentatives jusqu'à échéance. Il lit l’état actuel chez Overkiz et n’envoie pas de commande si le chauffe-eau est déjà dans l’état attendu. Le fuseau utilisé est `APP_TIMEZONE`.

Au premier passage du handler, le planning est créé dans la table `key_value` (colonne `key_name`, valeur `thermor_schedule`). Le JSON contient les sept jours; chaque jour possède une liste de plages creuses. Le planning initial est 00:00–08:00 tous les jours :

```json
{
  "days": {
    "monday": [{"start": "00:00", "end": "08:00"}],
    "tuesday": [{"start": "00:00", "end": "08:00"}],
    "wednesday": [{"start": "00:00", "end": "08:00"}],
    "thursday": [{"start": "00:00", "end": "08:00"}],
    "friday": [{"start": "00:00", "end": "08:00"}],
    "saturday": [{"start": "00:00", "end": "08:00"}],
    "sunday": [{"start": "00:00", "end": "08:00"}]
  }
}
```

Le planning se modifie par `POST /api/thermor/actions/off-peak-schedule` (admin + jeton CSRF `X-CSRF-Token`, corps `{"days": {...}}`) ou directement en base. Pour ajouter une seconde plage creuse le lundi, par exemple 12:00–13:00 :

```sql
UPDATE key_value
SET value = JSON_SET(
    value,
    '$.days.monday',
    JSON_ARRAY(
        JSON_OBJECT('start', '00:00', 'end', '08:00'),
        JSON_OBJECT('start', '12:00', 'end', '13:00')
    )
)
WHERE key_name = 'thermor_schedule';
```

Les heures sont au format 24 h `HH:MM`; les débuts sont inclus et les fins exclues. Une plage ne traverse pas minuit : il faut la répartir entre les deux jours. Les plages doivent être ordonnées et ne pas se chevaucher.

Les tâches planifiées de l'application partagent le transport Symfony Scheduler `scheduler_default`. Le cron externe doit donc démarrer/maintenir ce consommateur (et non appeler une commande dédiée au planning) :

```sh
docker compose exec -T php sh -c 'cd /var/www/html && php bin/console messenger:consume scheduler_default --time-limit=3600'
```

Le tableau des trains de Soultz-sous-Forêts est alimenté toutes les deux minutes par Train Nomade (données SNCF, licence ODbL), puis stocké dans `key_value`. En l'absence du worker, une actualisation ponctuelle est possible avec `docker compose exec -T php sh -c 'cd /var/www/html && php bin/console app:trains:refresh'`. La date de péremption de la source est affichée comme une indisponibilité du direct.

Les collectes SMICTOM de Soultz-sous-Forêts/Hohwiller proviennent d'une extraction ponctuelle des PDF 2026 et 2027, importée par migration dans `key_value` (`waste_collections`). Il n'y a pas d'import automatique : une nouvelle extraction et une migration sont nécessaires pour 2028 ; après la dernière date enregistrée, le widget indique que le calendrier est indisponible. Après une modification directe en base ou par migration, invalider l'entrée partagée avec `php bin/console cache:pool:delete cache.app key_value.WasteCollections`.

En production Docker, le service `scheduler` maintient ce consommateur et le service `messenger` traite les messages async; ils redémarrent automatiquement. En local, lancer un consommateur async séparé si l'application a placé des messages en file :

```sh
docker compose exec -T php sh -c 'cd /var/www/html && php bin/console messenger:consume async --time-limit=3600'
```

Le cache applicatif partagé et les sessions sont stockés dans Valkey. Le cache système Symfony, les templates compilés et les fichiers de cache de compilation restent locaux au conteneur.

Pour un lancement sans Docker, depuis `symfony/`, utilisez de même :

```sh
php bin/console messenger:consume scheduler_default --time-limit=3600
```

## Chat IA : stack LLM de test locale

Le chat IA local (génération, mémoire, résumés, renommage des conversations)
nécessite normalement le research-middleware de `192.168.1.59` via tunnel SSH.
La stack `compose.llm.yml` permet de tout tester sur le poste de dev, sans
tunnel et sans toucher au serveur home :

```sh
scripts/fetch-llm-model.sh                  # une fois : télécharge LFM3-1.7B Q4_K_M (~1,1 Go)
docker compose -f compose.yml -f compose.llm.yml up -d
```

Services démarrés (les workers `messenger`/`scheduler` remplacent les
consommateurs manuels de la section précédente tant que la stack tourne) :

- `llm` : llama.cpp (image `ghcr.io/ggml-org/llama.cpp:server`) servant le même
  modèle que la production (LFM3-1.7B Q4_K_M), sur CPU.
- `middleware` : émulation locale du research-middleware
  (`Docker/llm/middleware_stub.py`), contract-compatible avec le dashboard
  (Bearer token, `level` fast/fast_low/local/standard/deep/research/assistant/
  office/classify/classify_low, verrou 409,
  `/health`, `/admin/config`, `/shopping`). La génération est réelle ; la recherche web
  et l'extraction renvoient des réponses déterministes en dur (pas de SearXNG
  local). Publié sur `127.0.0.1:${MIDDLEWARE_BIND_PORT:-8090}` pour le
  débogage — le décaler si le tunnel SSH vers `.59` est actif.

L'endpoint « bureau » du Minichat (complétions Euro-Office, format OpenAI)
se teste avec la même stack — définir `OFFICE_AI_TOKEN` dans le `.env` racine
puis, avec le conteneur `php` joignant le réseau de la stack LLM :

```sh
docker compose run --rm --no-deps -p 8010:80 \
  -e OFFICE_AI_TOKEN=dev-token -e RESEARCH_MIDDLEWARE_URL=http://middleware:8090 \
  -e RESEARCH_MIDDLEWARE_TOKEN="$RESEARCH_MIDDLEWARE_TOKEN" \
  php php -S 0.0.0.0:80 -t /var/www/html/public
curl -X POST http://localhost:8010/api/chat/office/chat/completions \
  -H "Authorization: Bearer dev-token" -H "Content-Type: application/json" \
  -d '{"model":"minichat-office","messages":[{"role":"user","content":"Complète : "}]}'
```

Sans token (`OFFICE_AI_TOKEN` vide) l'endpoint répond 503 ; backend
occupé/indisponible → réponse OpenAI au message lisible (jamais d'erreur
HTTP qui casserait la sidebar).

Vérification rapide du pipeline complet (génération → sweep mémoire → résumé →
renommage) :

1. Se connecter au dashboard (`/login`), ouvrir `/chat`, envoyer un message en
   mode Recherche : la réponse arrive en SSE avec des sources.
1a. Jeu de l'attente : dès l'envoi d'un message, une carte de jeu (2048,
   Puissance 4, Pendu, Simon, Tap) s'ouvre sous le message envoyé, avec
   l'invitation « Un petit jeu en attendant votre réponse ? ». Elle reste
   ouverte une fois la réponse terminée : seule la croix la ferme (le bouton dé
   de l'en-tête la rouvre, la partie en cours est conservée). Le nœud est
   réinséré dans le fil après chaque étape du flux — logique dans
   `assets/chatGame.js`, rendu et animations dans `assets/chatGameView.js` et
   `assets/styles/chat.css`, tests Node dans `tests/Frontend/chatGame.test.cjs`.
1b. Mode **Assistant** (sélecteur de mode) : la réponse consulte d'abord les
   données réelles de la maison (étape « Consultation : … »), puis cite la
   valeur réelle (ou signale une donnée indisponible au lieu d'inventer). La
   prévision solaire du widget nécessite une exécution du scheduler
   (`25 * * * *`, ou `/api/solar/forecast` renvoie `available: false` avant).
1c. Mode **Investigation** (sélecteur de mode) : la réponse passe par
   plusieurs tours de recherche (étapes « Tour 1/4 », « évaluation des
   éléments collectés ») — le modèle 1,7 B produit souvent une évaluation
   hors format JSON, auquel cas le repli sûr répond après le premier tour ;
   le mode est très lent par conception (l'UI et l'ETA le disent).
2. Attendre ~2 min (sweep chaque minute + délai d'1 min après la réponse) : la
   conversation est renommée avec un titre court généré par le modèle.
3. Pour court-circuiter le délai : `docker compose exec -T php sh -c 'cd
   /var/www/html && php bin/console app:chat:summarize'`.
4. La page admin `/ornithorynque/chat-ia` affiche l'état du middleware
   (`llm` et `searxng` vrais, génération en cours).

La génération est asynchrone (worker `messenger`) : quitter la page ou cliquer
Stop n'interrompt rien. Revenir sur la conversation (ou recharger la page)
**re-attache** le relais SSE : le texte déjà généré est rejoué puis la fin
suivie en direct ; le polling 3 s ne reste qu'en repli. Trois chemins faciles
à tester sur cette stack :

- **Attente modèle indisponible** : `docker compose -f compose.yml -f
  compose.llm.yml stop middleware`, envoyer un message → la bulle affiche
  « Modèle indisponible, requête en attente, traitement automatique »
  (statut `waiting`, relance automatique toutes les 30 s) ; redémarrer le
  conteneur → la réponse se complète toute seule.
- **Survie à la fermeture de la page** : envoyer un message puis fermer
  l'onglet pendant la génération ; le message est `done` en base quelques
  instants plus tard. Un push « Réponse prête. » part vers l'appareil
  (enregistrez-le d'abord via la page notifications, et vérifiez la ligne
  `source_type = 'chat'` dans `notification_occurrence`).
- **Ré-attachement après rechargement** : envoyer un message puis recharger
  la page (F5) pendant la génération : la bulle retrouve le texte déjà généré
  et continue de se remplir en direct jusqu'au bout (barre de progression et
  ETA visible ; l'ETA est masquée tant que le débit n'est pas fiable, puis
  plafonnée à 300 s — 30 min en mode Investigation).

Deux pièges classiques après une modification de code sur cette stack :

- les workers `messenger`/`scheduler` sont des processus longs : `up -d` ne
  les recrée pas quand seul le volume change — `docker compose restart
  messenger scheduler` après une édition PHP, sinon le worker garde l'ancien
  code en mémoire ;
- la page sert les assets compilés de `symfony/public/assets/` :
  `docker compose exec -T php sh -c 'cd /var/www/html && php bin/console
  asset-map:compile'` après une édition de `assets/*.js`, sinon le navigateur
  charge l'ancien bundle.

Le fichier du modèle vit dans `Docker/llm/models/` (ignoré par Git). Variables
optionnelles dans `.env` : `LLM_MODEL_FILE`, `LLM_THREADS` (défaut 6),
`LLM_CTX`, `MIDDLEWARE_BIND_PORT`, `RESEARCH_MIDDLEWARE_TOKEN` (défaut
`dev-middleware-token` si absent).

Arrêt complet :

```sh
docker compose -f compose.yml -f compose.llm.yml down
```

## Lancement sans Docker

Backend :

```sh
cd symfony
composer install
php bin/console doctrine:migrations:migrate
php -S 0.0.0.0:8000 -t public
```

Dans ce mode, `DATABASE_URL` doit pointer vers le MySQL local.

## Variables personnelles

Ne jamais committer `.env`, `symfony/.env` ni `symfony/.env.local`. Les secrets éventuels présents uniquement dans ces fichiers locaux doivent être régénérés avant toute publication du repository.

Les intégrations suivantes sont optionnelles ou personnelles : Spotify, Google Calendar, OpenWeatherMap, Tuya/Solar, Atlantic/Overkiz, Mistral et les dossiers de fonds d’écran.
