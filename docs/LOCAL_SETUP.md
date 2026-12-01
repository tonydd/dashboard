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

Le `ThermorScheduleHandler` applique le mode absence pendant les heures pleines et le désactive pendant les heures creuses. Il lit l’état actuel chez Overkiz et n’envoie pas de commande si le chauffe-eau est déjà dans l’état attendu. Le fuseau utilisé est `APP_TIMEZONE`. Le traitement est enregistré dans le `ScheduleProvider`, à raison d'une vérification par minute.

Au premier passage du handler, le planning est créé dans `current_stat_value` avec le type `thermor_schedule`. Le JSON contient les sept jours; chaque jour possède une liste de plages creuses. Le planning initial est 00:00–08:00 tous les jours :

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

Le planning se modifie directement en base, sans endpoint API dédié. Pour ajouter une seconde plage creuse le lundi, par exemple 12:00–13:00 :

```sql
UPDATE current_stat_value
SET value = JSON_SET(
    value,
    '$.days.monday',
    JSON_ARRAY(
        JSON_OBJECT('start', '00:00', 'end', '08:00'),
        JSON_OBJECT('start', '12:00', 'end', '13:00')
    )
)
WHERE type = 'thermor_schedule';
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
