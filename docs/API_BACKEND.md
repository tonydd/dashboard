# API backend — documentation pour client Android

Documentation de l'API HTTP du dashboard Symfony, destinée à une application
Android native. Elle décrit le contrat réel du backend (contrôleurs
`symfony/src/Controller/`), pas une spécification cible.

Le webservice caméra (jeton + WebSocket de signalisation WebRTC) est documenté
séparément : [CAMERA_WEBSERVICE.md](CAMERA_WEBSERVICE.md).

## Environnements et URL de base

| Environnement | URL de base | Remarques |
|---|---|---|
| Dev local (Docker Compose) | `http://localhost:8000` | `compose.yml`, service `php` |
| Production | `https://<hôte public>` | Caddy-front (TLS) devant le backend `127.0.0.1:9100` |

Toutes les routes sont en HTTPS en production. Les cookies de session sont
`HttpOnly`, `SameSite=Lax`, `Secure` en production : l'application doit donc
conserver le cookie jar entre les appels et ne jamais exposer ces cookies à du
contenu tiers.

Toutes les routes de données sont sous le préfixe `/api`. Les chemins de
signalisation caméra ne sont pas sous `/api` (voir la doc dédiée).

## Authentification

Le backend n'émet **pas** de jeton Bearer pour les clients : l'authentification
est une **session PHP** portée par un cookie, complétée par un jeton CSRF pour
toute requête mutante, et facultativement par un cookie « appareil de confiance »
qui évite de ressaisir le mot de passe.

### `POST /api/login` — ouvrir une session

**Auth** : publique.

**Paramètres** (corps JSON) :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `username` | body | string | oui | Identifiant du compte (`DashboardUser.username`). |
| `password` | body | string | oui | Mot de passe en clair. |
| `trustDevice` | body | bool | non | Si **strictement** `true`, enregistre l'appareil et renvoie le cookie `dashboard_trusted_device`. |
| `deviceName` | body | string | non | Nom de l'appareil de confiance (80 caractères max, normalisé), utilisé seulement si `trustDevice` vaut `true`. |

**Réponse `200`** :

```json
{
  "authenticated": true,
  "trustedDevice": true
}
```

| Champ | Type | Description |
|---|---|---|
| `authenticated` | bool | Toujours `true` en cas de succès. |
| `trustedDevice` | bool | Reprend la valeur de `trustDevice` reçue dans la requête. |

En-tête de réponse supplémentaire quand `trustDevice=true` :
`Set-Cookie: dashboard_trusted_device=<64 caractères hex>; Path=/; Expires=+10 ans; HttpOnly; SameSite=Lax` (`Secure` en production).

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | identifiants invalides, ou plus de 5 tentatives échouées en 15 min (`login_throttling`) | `{"error":"Authentication required."}` |

Remarques Android : le succès ne renvoie ni jeton ni identité ; enchaîner sur
`GET /api/session` pour récupérer le jeton CSRF et vérifier le compte connecté.
Le cookie de session est renouvelé à chaque login : remplacer l'ancien.

### `GET /api/session` — état de session et jeton CSRF

**Auth** : publique (répond toujours `200`).

**Paramètres** : aucun.

**Réponse `200`** :

```json
{
  "authenticated": true,
  "csrfToken": "e2b0c3a4b1f8a0d9c7e6f5a4b3c2d1e0.9kL3mN"
}
```

| Champ | Type | Description |
|---|---|---|
| `authenticated` | bool | `true` si le cookie de session (ou un cookie d'appareil de confiance) identifie un compte. |
| `csrfToken` | string | Jeton CSRF (identifiant de jeton `api`), à renvoyer dans l'en-tête `X-CSRF-Token` de toute requête mutante. Toujours présent. |

Remarques Android : appeler cet endpoint au démarrage (et après toute réponse
`401` sur une requête mutante) pour renouveler `csrfToken`. Le jeton est lié à
la session : il change si la session change.

### `POST /api/logout` — fermer la session

**Auth** : session + en-tête `X-CSRF-Token`.

**Paramètres** : aucun corps.

**Réponse `204`** : pas de contenu. Révoque l'appareil de confiance associé au
cookie, efface ce cookie (`dashboard_trusted_device=; Expires=epoch`) puis
invalide la session côté serveur.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou `X-CSRF-Token` absent/invalide | `{"error":"Authentication required."}` |

### Appareil de confiance

- Cookie `dashboard_trusted_device`, valeur opaque de 64 caractères hexadécimaux,
  durée 10 ans, `HttpOnly`, `SameSite=Lax`.
- Il ré-authentifie l'appareil sans mot de passe à chaque requête
  (`TrustedDeviceAuthenticator`), sauf sur `POST /api/login`.
- Il est révoqué par `POST /api/logout` et par l'écran d'administration des
  appareils de confiance.
- Conséquence Android : persister la valeur de ce cookie dans un stockage
  chiffré (EncryptedSharedPreferences) suffit pour rester connecté entre deux
  lancements, sans re-login.

## Autorisations

Deux profils, matérialisés par les rôles Symfony. Tout compte possède
`ROLE_VIEWER` ; `ROLE_ADMIN` est un rôle additionnel.

| Niveau | Ce qu'il autorise |
|---|---|
| Session absente | `POST /api/login`, `GET /api/session`, et les endpoints machine-à-machine protégés par Bearer token |
| `ROLE_VIEWER` (tout compte) | lecture : météo, actualités, statut serveur, chauffage, solaire, informations locales, carburant, qualité de l'air et de l'eau, Thermor, recettes, ingrédients, unités, tags, chat, images de fond, jeton caméra |
| `ROLE_ADMIN` | tout `ROLE_VIEWER` + toutes les écritures : réglages du diaporama, mode absence Thermor, appareils de notification, règles de notification, rappels, envoi manuel de notification, création/suppression de recette, modification d'ingrédient, enregistrement d'image de fond de tablette |

Les endpoints `/api/push/rules*` et `/api/push/reminders*` sont intégralement
réservés à `ROLE_ADMIN`, y compris en lecture (annotation de classe).

### Codes d'erreur transverses

| Code | Signification exacte |
|---|---|
| `401` | Pas de session valide **ou** en-tête `X-CSRF-Token` absent/invalide sur une route protégée par CSRF. Corps : `{"error":"Authentication required."}` |
| `403` | Session valide mais rôle insuffisant (`ROLE_ADMIN` requis). Corps : page d'erreur Symfony (HTML), pas du JSON — ne pas tenter de parser. |
| `400` | Corps JSON absent ou illisible (`json_decode` en échec) ou charge utile structurellement invalide. |
| `422` | JSON valide mais valeur métier refusée (champ manquant, type incorrect, hors bornes). |
| `503` | Flux externe non configuré ou momentanément indisponible. |

## Conventions d'échange

- **Requêtes** : corps JSON, `Content-Type: application/json`. Une seule
  exception : `PUT /api/ingredients/{id}` lit des champs de formulaire
  (`application/x-www-form-urlencoded`) — un corps JSON y est ignoré.
- **Réponses** : `application/json; charset=utf-8`, sauf les flux SSE
  (`text/event-stream`) et les images binaires.
- **Dates** : chaînes au format `DATE_ATOM` (`2026-12-08T14:32:07+01:00`) pour
  les horodatages applicatifs ; `YYYY-MM-DD` pour les dates civiles ; epoch
  **secondes** pour les flux externes relayés (OpenWeather). Utiliser
  `OffsetDateTime`/`LocalDate`, jamais `Instant` pour les dates civiles.
- **Nullabilité** : le backend sérialise les entités Doctrine et les tableaux de
  services ; un champ peut être `null` **ou absent** selon l'état des données.
  Toujours désérialiser avec `ignoreUnknownKeys = true` et des propriétés
  nullables.
- **Pagination** : une seule liste est paginée, `GET /api/ingredients` (paramètre
  `page`, limites dans les en-têtes `X-Count`/`X-Next-Page`/`X-Previous-Page`).
  Partout ailleurs les listes sont bornées par le métier (5 actualités, 3
  départs, 48 h de météo…) ou par une fenêtre de rétention (`days`).
- **CSRF** : requis uniquement sur les routes annotées `IsCsrfTokenValid`
  (`X-CSRF-Token`), c'est-à-dire toutes les écritures. Les lectures n'en ont pas
  besoin.
- **Méthodes non restreintes** : quelques routes invocables ne déclarent aucune
  méthode HTTP (`/api/fuel`, `/api/airQuality`, `/api/waterQuality`,
  `/api/background`, `/api/tags`, `/api/units`, `/api/ingredients`) ; la
  documentation les présente en `GET`, forme attendue par tous les clients.
- **Pas de versionnement d'API, pas de HATEOAS** : aucun `ETag`, et les réponses
  JSON ne portent aucun `Cache-Control` exploitable — la fraîcheur se gère côté
  client (seules les deux routes d'image posent un cache, voir « Images de
  fond »).

### Endpoints machine-à-machine (Bearer token, hors session)

Ces routes sont en `PUBLIC_ACCESS` et vérifient un jeton statique comparé en
temps constant. Une application Android n'a pas à les appeler.

| Route | Jeton | Usage |
|---|---|---|
| `POST /api/solar/measurements` | `SOLAR_PUSH_TOKEN` | collecteur solaire local |
| `POST /api/home/states` | `HOME_PUSH_TOKEN` | collecteur Home Assistant local |
| `POST /api/chat/office/completions` | `OFFICE_AI_TOKEN` | plugin IA du serveur de documents Euro-Office |

### Flux temps réel (SSE)

Trois endpoints diffusent du `text/event-stream` : `GET /api/heating/stream`,
`GET /api/solar/stream`, et les flux du chat. Ils partagent le même contrat :
cookie de session obligatoire, nom d'événement explicite (pas de `message`),
ligne de commentaire `: keep-alive` après 60 s de silence, et **fermeture
serveur au bout de 300 s** — la reconnexion est à la charge du client.

## Intégration Android — points de vigilance

1. **Cookie jar partagé** : un seul `OkHttpClient` avec `CookieJar` en mémoire
   (ou persistant chiffré) pour `POST /api/login`, `GET /api/session` et les
   flux SSE. Sans persistance, un redémarrage de l'app perd la session.
2. **Jeton CSRF** : interceptor qui ajoute `X-CSRF-Token` sur `POST`/`PUT`/
   `PATCH`/`DELETE` avec la dernière valeur lue sur `/api/session` ; sur `401`,
   relire `/api/session` puis rejouer la requête une fois (le jeton peut avoir
   été renouvelé avec la session).
3. **`403`** : signifie un manque de rôle, pas une session expirée. Ne pas
   déconnecter l'utilisateur, afficher une action non autorisée.
4. **Pas de jeton Bearer applicatif** : ne pas concevoir d'authentification par
   header ; la persistance repose sur les cookies (`PHPSESSID` +
   `dashboard_trusted_device`).
5. **SSE** : `okhttp-sse` (Retrofit ne gère pas les flux), `readTimeout` au-delà
   de 60 s, reconnexion manuelle après la coupure serveur à 300 s.
6. **Types** : les octets et compteurs cumulés dépassent `Int` (utiliser `Long`),
   les pourcentages et températures sont des flottants, les identifiants
   `camera-N`/`viewer-N` sont des chaînes non persistables.
7. **Web Push, pas FCM** : le backend signe des notifications Web Push (VAPID).
   Une app Android native ne peut pas recevoir ces notifications sans
   implémentation VAPID côté client (ou WebView) — voir le domaine
   « Notifications push » ci-dessous.

## Index des endpoints

Les domaines sont documentés dans l'ordre ci-dessous. Le jeton de signalisation
caméra (`POST /api/camera/token`) est documenté dans
[CAMERA_WEBSERVICE.md](CAMERA_WEBSERVICE.md).

| Méthode et chemin | Auth | Domaine |
|---|---|---|
| `POST /api/login` | publique | Authentification |
| `GET /api/session` | publique | Authentification |
| `POST /api/logout` | session + CSRF | Authentification |
| `GET /api/weather` | session | Tableau de bord |
| `GET /api/news` | session | Tableau de bord |
| `POST /api/dashboard/settings/slideshow-return` | session + CSRF + admin | Réglages du diaporama |
| `POST /api/dashboard/settings/slideshow-duration` | session + CSRF + admin | Réglages du diaporama |
| `GET /api/status` | session | Supervision du serveur |
| `GET /api/status/history` | session | Supervision du serveur |
| `GET /api/heating` | session | Chauffage |
| `GET /api/heating/stream` | session | Chauffage |
| `GET /api/heating/history` | session | Chauffage |
| `POST /api/home/states` | Bearer (public) | Chauffage |
| `GET /api/solar` | session | Solaire |
| `GET /api/solar/forecast` | session | Solaire |
| `GET /api/solar/stream` | session | Solaire |
| `POST /api/solar/measurements` | Bearer (public) | Solaire |
| `GET /api/local/trains` | session | Informations locales |
| `GET /api/local/waste` | session | Informations locales |
| `GET /api/fuel` | session | Carburants |
| `GET /api/airQuality` | session | Qualité de l'air |
| `GET /api/waterQuality` | session | Qualité de l'eau potable |
| `GET /api/thermor` | session | Chauffe-eau Thermor |
| `POST /api/thermor/absence-mode` | session + CSRF + admin + Bearer | Chauffe-eau Thermor |
| `DELETE /api/thermor/absence-mode` | session + CSRF + admin + Bearer | Chauffe-eau Thermor |
| `GET /api/background` | session | Images de fond |
| `GET /api/slideshow/image` | session | Images de fond |
| `GET /api/tablet-background/image` | session | Images de fond |
| `GET /api/recipes` | session | Recettes |
| `GET /api/recipes/latest` | session | Recettes |
| `GET /api/recipe/{id}` | session | Recettes |
| `POST /api/recipes` | session + CSRF + admin | Recettes |
| `DELETE /api/recipe/{id}` | session + CSRF + admin | Recettes |
| `GET /api/recipes/autocomplete` | session | Recettes |
| `GET /api/ingredients` | session | Ingrédients |
| `GET /api/ingredients/autocomplete` | session | Ingrédients |
| `PUT /api/ingredients/{id}` | session + CSRF + admin | Ingrédients |
| `GET /api/tags` | session | Tags |
| `GET /api/units` | session | Unités |
| `GET /api/units/autocomplete` | session | Unités |
| `GET /api/push/sources` | session + admin | Notifications push |
| `POST /api/push/device` | session + CSRF | Notifications push |
| `GET /api/push/device` | session | Notifications push |
| `DELETE /api/push/device` | session + CSRF | Notifications push |
| `PATCH /api/push/devices/{id}` | session + CSRF + admin | Notifications push |
| `DELETE /api/push/devices/{id}` | session + CSRF + admin | Notifications push |
| `GET /api/push/rules` | session + admin | Notifications push |
| `POST /api/push/rules` | session + CSRF + admin | Notifications push |
| `PUT /api/push/rules/{id}` | session + CSRF + admin | Notifications push |
| `PATCH /api/push/rules/{id}/enabled` | session + CSRF + admin | Notifications push |
| `DELETE /api/push/rules/{id}` | session + CSRF + admin | Notifications push |
| `GET /api/push/reminders` | session + admin | Notifications push |
| `POST /api/push/reminders/preview` | session + CSRF + admin | Notifications push |
| `POST /api/push/reminders` | session + CSRF + admin | Notifications push |
| `PUT /api/push/reminders/{id}` | session + CSRF + admin | Notifications push |
| `PATCH /api/push/reminders/{id}/enabled` | session + CSRF + admin | Notifications push |
| `DELETE /api/push/reminders/{id}` | session + CSRF + admin | Notifications push |
| `POST /api/push/send` | session + CSRF + admin | Notifications push |
| `GET /api/chat/priority-engines` | session | Chat IA |
| `PUT /api/chat/priority-engines` | session | Chat IA |
| `GET /api/chat/quota` | session | Chat IA |
| `GET /api/chat/preferences` | session | Chat IA |
| `POST /api/chat/conversations` | session | Chat IA |
| `GET /api/chat/conversations` | session | Chat IA |
| `GET /api/chat/conversations/{id}` | session | Chat IA |
| `PATCH /api/chat/conversations/{id}/archive` | session | Chat IA |
| `DELETE /api/chat/conversations/{id}` | session | Chat IA |
| `POST /api/chat/similar-conversations` | session | Chat IA |
| `POST /api/chat/conversations/{id}/messages` | session | Chat IA |
| `POST /api/chat/conversations/{id}/messages/stream` | session | Chat IA |
| `POST /api/chat/conversations/{id}/messages/{messageId}/retry` | session | Chat IA |
| `POST /api/chat/conversations/{id}/messages/{messageId}/stop` | session | Chat IA |
| `GET /api/chat/conversations/{id}/messages/{messageId}/stream` | session | Chat IA |
| `POST /api/chat/office/chat/completions` | Bearer (public) | Chat IA |
| `POST /api/camera/token` | session + CSRF | [Webservice caméra](CAMERA_WEBSERVICE.md) |
| `POST /api/camera/events` | session + CSRF | [Webservice caméra](CAMERA_WEBSERVICE.md) |

## Tableau de bord — météo et actualités

Ces deux endpoints relaient des flux externes (OpenWeatherMap One Call 3.0, flux RSS de la commune) : ils ne renvoient aucune donnée stockée en base et appellent l'amont à chaque requête (`timeout` 8 s, pas de cache).

### `GET /api/weather` — météo courante et prévisions

Renvoie la réponse OpenWeatherMap One Call 3.0 telle quelle, après avoir vérifié la présence de la clé `current`.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : le corps est la réponse upstream non filtrée (`DashboardFeedService::weather()` renvoie `$data` tel quel). L'appel amont est fait avec `lat`/`lon` configurés, `units` normalisé (`metric` par défaut) et `lang` (`fr` par défaut) : températures en °C, vent en m/s, descriptions en français.

```json
{
  "lat": 48.9374,
  "lon": 7.8843,
  "timezone": "Europe/Paris",
  "timezone_offset": 7200,
  "current": {
    "dt": 1796640727,
    "sunrise": 1796620200,
    "sunset": 1796650800,
    "temp": 4.2,
    "feels_like": 1.8,
    "pressure": 1018,
    "humidity": 87,
    "dew_point": 2.1,
    "uvi": 0.42,
    "clouds": 90,
    "visibility": 10000,
    "wind_speed": 3.6,
    "wind_deg": 210,
    "wind_gust": 6.1,
    "weather": [
      {
        "id": 804,
        "main": "Clouds",
        "description": "couvert",
        "icon": "04d"
      }
    ]
  },
  "minutely": [
    {
      "dt": 1796640780,
      "precipitation": 0
    }
  ],
  "hourly": [
    {
      "dt": 1796642400,
      "temp": 4.5,
      "feels_like": 2.0,
      "pressure": 1018,
      "humidity": 85,
      "dew_point": 2.2,
      "uvi": 0.51,
      "clouds": 88,
      "visibility": 10000,
      "wind_speed": 3.4,
      "wind_deg": 205,
      "wind_gust": 5.9,
      "weather": [
        {
          "id": 803,
          "main": "Clouds",
          "description": "nuages épars",
          "icon": "04d"
        }
      ],
      "pop": 0.12
    },
    {
      "dt": 1796646000,
      "temp": 5.1,
      "feels_like": 2.6,
      "pressure": 1017,
      "humidity": 82,
      "dew_point": 2.3,
      "uvi": 0.63,
      "clouds": 75,
      "visibility": 10000,
      "wind_speed": 3.1,
      "wind_deg": 200,
      "wind_gust": 5.4,
      "weather": [
        {
          "id": 802,
          "main": "Clouds",
          "description": "nuages dispersés",
          "icon": "03d"
        }
      ],
      "pop": 0.08
    }
  ],
  "daily": [
    {
      "dt": 1796686800,
      "sunrise": 1796706600,
      "sunset": 1796737200,
      "moonrise": 1796694000,
      "moonset": 1796744400,
      "moon_phase": 0.84,
      "summary": "Ciel couvert toute la journée, maximales autour de 6 °C.",
      "temp": {
        "day": 5.6,
        "min": 1.4,
        "max": 6.2,
        "night": 2.1,
        "eve": 3.8,
        "morn": 1.8
      },
      "feels_like": {
        "day": 3.1,
        "night": 0.2,
        "eve": 3.0,
        "morn": 0.4
      },
      "pressure": 1018,
      "humidity": 84,
      "dew_point": 2.0,
      "wind_speed": 3.4,
      "wind_deg": 210,
      "wind_gust": 6.0,
      "weather": [
        {
          "id": 804,
          "main": "Clouds",
          "description": "couvert",
          "icon": "04d"
        }
      ],
      "clouds": 92,
      "pop": 0.18,
      "rain": 0.4,
      "uvi": 1.1
    },
    {
      "dt": 1796773200,
      "sunrise": 1796793060,
      "sunset": 1796823600,
      "moonrise": 1796780280,
      "moonset": 1796831280,
      "moon_phase": 0.88,
      "summary": "Éclaircies le matin, pluie faible en soirée.",
      "temp": {
        "day": 7.2,
        "min": 2.0,
        "max": 8.1,
        "night": 4.4,
        "eve": 5.2,
        "morn": 2.3
      },
      "feels_like": {
        "day": 5.4,
        "night": 2.8,
        "eve": 4.1,
        "morn": 0.9
      },
      "pressure": 1012,
      "humidity": 79,
      "dew_point": 3.6,
      "wind_speed": 4.1,
      "wind_deg": 235,
      "wind_gust": 7.3,
      "weather": [
        {
          "id": 801,
          "main": "Clouds",
          "description": "nuages peu nombreux",
          "icon": "02d"
        }
      ],
      "clouds": 45,
      "pop": 0.42,
      "rain": 1.2,
      "uvi": 1.3
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `lat` | float | Latitude utilisée pour l'appel amont (`OPENWEATHERMAP_LAT`). |
| `lon` | float | Longitude utilisée pour l'appel amont (`OPENWEATHERMAP_LON`). |
| `timezone` | string | Fuseau IANA renvoyé par OpenWeather. |
| `timezone_offset` | int | Décalage en secondes par rapport à UTC. |
| `current` | object | Conditions courantes ; **seule clé dont la présence est vérifiée** par le backend. |
| `current.dt` | int | Horodatage Unix en **secondes**. |
| `current.sunrise` | int | Lever du soleil, epoch secondes. |
| `current.sunset` | int | Coucher du soleil, epoch secondes. |
| `current.temp` | float | Température, °C (unités `metric`). |
| `current.feels_like` | float | Température ressentie, °C. |
| `current.pressure` | int | Pression, hPa. |
| `current.humidity` | int | Humidité relative, %. |
| `current.dew_point` | float | Point de rosée, °C. |
| `current.uvi` | float | Indice UV. |
| `current.clouds` | int | Couverture nuageuse, %. |
| `current.visibility` | int | Visibilité, mètres. |
| `current.wind_speed` | float | Vent, m/s. |
| `current.wind_deg` | int | Direction du vent, degrés. |
| `current.wind_gust` | float | Rafales, m/s (absent si non fourni par l'amont). |
| `current.weather` | array&lt;object&gt; | Tableau de conditions ; le dashboard lit `weather[0].description` et `weather[0].icon`. |
| `current.weather[].id` | int | Code météo OpenWeather. |
| `current.weather[].main` | string | Catégorie (`Clouds`, `Rain`…). |
| `current.weather[].description` | string | Libellé localisé (langue `fr` par défaut). |
| `current.weather[].icon` | string | Code icône (`04d`), utilisable sur `https://openweathermap.org/img/wn/{icon}@2x.png`. |
| `minutely` | array&lt;object&gt; | Prévisions à 1 min (1 h) ; absent selon l'offre OpenWeather. |
| `minutely[].dt` | int | Epoch secondes. |
| `minutely[].precipitation` | float | Précipitation, mm/h. |
| `hourly` | array&lt;object&gt; | Prévisions horaires (48 entrées). |
| `hourly[].dt` | int | Epoch secondes. |
| `hourly[].temp` | float | °C. |
| `hourly[].feels_like` | float | °C. |
| `hourly[].pressure` | int | hPa. |
| `hourly[].humidity` | int | %. |
| `hourly[].dew_point` | float | °C. |
| `hourly[].uvi` | float | Indice UV. |
| `hourly[].clouds` | int | %. |
| `hourly[].visibility` | int | m. |
| `hourly[].wind_speed` | float | m/s. |
| `hourly[].wind_deg` | int | degrés. |
| `hourly[].wind_gust` | float | m/s. |
| `hourly[].weather` | array&lt;object&gt; | Même structure que `current.weather`. |
| `hourly[].pop` | float | Probabilité de précipitation, 0–1. |
| `daily` | array&lt;object&gt; | Prévisions journalières (8 entrées) ; consommées par le dialogue de prévisions du dashboard. |
| `daily[].dt` | int | Epoch secondes du jour. |
| `daily[].sunrise` | int | Epoch secondes. |
| `daily[].sunset` | int | Epoch secondes. |
| `daily[].moonrise` | int | Epoch secondes. |
| `daily[].moonset` | int | Epoch secondes. |
| `daily[].moon_phase` | float | Phase de lune, 0–1. |
| `daily[].summary` | string | Résumé textuel ; **facultatif**, le front l'affiche seulement s'il est présent. |
| `daily[].temp.day` | float | °C. |
| `daily[].temp.min` | float | °C. |
| `daily[].temp.max` | float | °C. |
| `daily[].temp.night` | float | °C. |
| `daily[].temp.eve` | float | °C. |
| `daily[].temp.morn` | float | °C. |
| `daily[].feels_like.day` | float | °C. |
| `daily[].feels_like.night` | float | °C. |
| `daily[].feels_like.eve` | float | °C. |
| `daily[].feels_like.morn` | float | °C. |
| `daily[].pressure` | int | hPa. |
| `daily[].humidity` | int | %. |
| `daily[].dew_point` | float | °C. |
| `daily[].wind_speed` | float | m/s. |
| `daily[].wind_deg` | int | degrés. |
| `daily[].wind_gust` | float | m/s. |
| `daily[].weather` | array&lt;object&gt; | Même structure que `current.weather`. |
| `daily[].clouds` | int | %. |
| `daily[].pop` | float | Probabilité de précipitation, 0–1. |
| `daily[].rain` | float | Volume de pluie, mm ; absent les jours secs. |
| `daily[].uvi` | float | Indice UV maximal. |
| `alerts` | array&lt;object&gt; | Alertes météo OpenWeather ; **absent** quand aucune alerte n'est émise. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |
| `503` | Météo non configurée (`OPENWEATHERMAP_API_KEY` vide ou `TO_BE_DEFINED`, coordonnées invalides/hors bornes, `OPENWEATHERMAP_UNITS` hors `metric`/`imperial`/`standard`) | `{"error":"La météo n’est pas configurée."}` |
| `503` | Appel amont en échec : timeout 8 s, statut HTTP non-2xx, JSON illisible, ou réponse sans clé `current` | `{"error":"La météo est momentanément indisponible."}` |

**Notes Android** : `dt`, `sunrise`, `sunset` sont des **epoch secondes**, pas des millisecondes (`Instant.ofEpochSecond`). Les tableaux `hourly`/`daily` sont longs (≈ 48 + 8 entrées, ~10–20 Ko au total) : ne désérialiser que les champs utiles avec `@JsonIgnoreProperties(ignoreUnknown = true)`. `daily[].summary`, `alerts`, `minutely`, `current.wind_gust`, `daily[].rain` sont **optionnels** (nullables/absents). Le endpoint appelle OpenWeather à chaque requête : côté app, 10 min de cache est cohérent avec le rafraîchissement du dashboard (`refreshWeather` toutes les 600 s).

### `GET /api/news` — dernières actualités

Renvoie au maximum les 5 premiers éléments du flux RSS `https://www.soultzsousforets.fr/rss/actus.php`, dans l'ordre du flux.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`**

```json
{
  "items": [
    {
      "title": "Marché de Noël : le programme complet",
      "link": "https://www.soultzsousforets.fr/actualites/marche-de-noel-programme"
    },
    {
      "title": "Collecte des sapins du 8 au 19 janvier",
      "link": "https://www.soultzsousforets.fr/actualites/collecte-des-sapins"
    },
    {
      "title": "Travaux rue des Écoles : circulation alternée",
      "link": "https://www.soultzsousforets.fr/actualites/travaux-rue-des-ecoles"
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `items` | array&lt;object&gt; | 0 à 5 éléments, ordre du flux RSS. |
| `items[].title` | string | Titre de l'article (`<title>`), espaces de tête/pied supprimés. |
| `items[].link` | string | URL absolue de l'article (`<link>`). |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |
| `503` | Flux injoignable, statut HTTP non-2xx, ou XML invalide (`simplexml_load_string` renvoie `false`) | `{"error":"Les actualités sont momentanément indisponibles."}` |

**Notes Android** : aucun champ date, auteur ou résumé n'est exposé ; un item manquant produit `{"items":[]}` (cas non traité comme une erreur). Aucun cache serveur : chaque appel interroge le site de la commune (timeout 8 s), donc prévoir un rafraîchissement de l'ordre de 15 min (le dashboard utilise 900 s).

## Réglages du diaporama

Deux valeurs persistées en base (clé `dashboard_slideshow_return_seconds` / `dashboard_slideshow_duration_seconds`) : durée d'affichage de la tablette avant bascule sur le diaporama, et durée du diaporama avant retour. Aucun endpoint de lecture : les valeurs courantes ne sont utilisées que par les pages HTML.

### `POST /api/dashboard/settings/slideshow-return` — durée avant bascule sur le diaporama

Enregistre le nombre de secondes après lequel `/tablet` bascule sur `/slideshow` (défaut 900 s si aucune valeur valide n'est stockée).

**Auth** : session + `X-CSRF-Token` + `ROLE_ADMIN` (les deux contrôles s'appliquent : jeton CSRF puis rôle).

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `seconds` | body | int | oui | Entier entre 60 et 86400 inclus. Un flottant (`900.0`), une chaîne (`"900"`) ou une valeur hors bornes est rejeté. |

**Réponse `200`**

```json
{
  "seconds": 900
}
```

| Champ | Type | Description |
|---|---|---|
| `seconds` | int | Valeur effectivement enregistrée (identique à l'entrée validée). |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente **ou** `X-CSRF-Token` absent/invalide (jeton vérifié en priorité) | corps 401 standard |
| `403` | Session valide sans `ROLE_ADMIN` | page HTML d'erreur Symfony par défaut (pas de JSON) |
| `400` | Corps non décodable en JSON (`json_decode` lève `JsonException`) | `{"error":"A JSON object with an integer seconds value is required."}` |
| `422` | `seconds` absent, non entier (`is_int` faux) ou hors de [60, 86400] | `{"error":"seconds must be an integer between 60 and 86400."}` |

**Notes Android** : envoyer un entier Kotlin (`Int`), pas un `Float` — la sérialisation d'un `Double` produit `900.0`, refusé en `422`. La valeur n'est pas relue par un endpoint : la conserver côté client si l'écran de réglage doit rester cohérent.

### `POST /api/dashboard/settings/slideshow-duration` — durée du diaporama

Même contrat que l'endpoint précédent, mais pour la durée d'affichage de `/slideshow` (défaut 1200 s).

**Auth** : session + `X-CSRF-Token` + `ROLE_ADMIN` (les deux contrôles s'appliquent : jeton CSRF puis rôle).

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `seconds` | body | int | oui | Entier entre 60 et 86400 inclus. |

**Réponse `200`**

```json
{
  "seconds": 1200
}
```

| Champ | Type | Description |
|---|---|---|
| `seconds` | int | Valeur effectivement enregistrée. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou `X-CSRF-Token` absent/invalide | corps 401 standard |
| `403` | Session valide sans `ROLE_ADMIN` | page HTML d'erreur Symfony par défaut (pas de JSON) |
| `400` | Corps non décodable en JSON | `{"error":"A JSON object with an integer seconds value is required."}` |
| `422` | `seconds` absent, non entier ou hors de [60, 86400] | `{"error":"seconds must be an integer between 60 and 86400."}` |

## Supervision du serveur

Ces deux endpoints exposent l'état de la machine hôte (lecture directe de `/proc` et `/sys/class/thermal`, API Docker via socket Unix, sonde TCP vers le service caméra) et l'historique des métriques échantillonnées toutes les 5 minutes par le scheduler.

### `GET /api/status` — instantané complet du serveur

Agrège en un seul document les métriques hôte, l'état des conteneurs Docker, la vitalité du worker Messenger, la joignabilité du service caméra et la fraîcheur des flux.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`**

```json
{
  "now": "2026-12-08T14:32:07+01:00",
  "server": {
    "hostname": "dell-server-home",
    "loadAvg": [0.42, 0.55, 0.48],
    "cores": 8,
    "cpuTempCelsius": 47.5,
    "memory": {
      "totalBytes": 16777216000,
      "availableBytes": 9663676416,
      "usedPercent": 42
    },
    "swap": {
      "totalBytes": 4294967296,
      "freeBytes": 3221225472,
      "usedPercent": 25
    },
    "disk": {
      "totalBytes": 494384795648,
      "freeBytes": 280202444800,
      "usedPercent": 43
    },
    "uptimeSeconds": 1834923,
    "network": {
      "rxBytes": 84213366784,
      "txBytes": 19363921920
    },
    "gpuTempCelsius": null,
    "gpuLoadPercent": null,
    "phpProcessCount": 17,
    "opcache": {
      "usedBytes": 89128960,
      "hitRate": 99.7
    }
  },
  "docker": {
    "available": true,
    "reason": null,
    "totalSwapBytes": 0,
    "containers": [
      {
        "id": "3f8a1c9b7d21",
        "name": "dashboard-php",
        "image": "ghcr.io/tonydd/dashboard-php:latest",
        "state": "running",
        "status": "Up 3 days",
        "cpuPercent": 2.14,
        "memoryUsedBytes": 148897792,
        "memoryLimitBytes": 2147483648,
        "memoryPercent": 6.9,
        "swapBytes": 0
      },
      {
        "id": "9c2e5f4a1b80",
        "name": "dashboard-valkey",
        "image": "valkey/valkey:8-alpine",
        "state": "running",
        "status": "Up 3 days (healthy)",
        "cpuPercent": 0.35,
        "memoryUsedBytes": 20971520,
        "memoryLimitBytes": 1073741824,
        "memoryPercent": 2.0,
        "swapBytes": 0
      }
    ]
  },
  "messenger": {
    "lastHeartbeat": "2026-12-08T14:31:52+01:00",
    "ageSeconds": 15,
    "alive": true
  },
  "cameraWs": {
    "target": "webcam-ws:8080",
    "reachable": true
  },
  "config": {
    "weather": true,
    "thermor": true
  },
  "feeds": {
    "solar": {
      "ageSeconds": 6,
      "staleAfterSeconds": 300
    },
    "fuel": {
      "ageSeconds": 5400,
      "staleAfterSeconds": 10800
    },
    "thermor": {
      "ageSeconds": 42,
      "staleAfterSeconds": 1200
    },
    "waterQuality": {
      "ageSeconds": 21000,
      "staleAfterSeconds": 93600
    }
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `now` | string | Horodatage de la réponse, format `DATE_ATOM`. |
| `server` | object | Instantané lu à chaque requête (`/proc`, `/sys`, `opcache`, `nvidia-smi`). |
| `server.hostname` | string\|null | `gethostname()`, `null` si indisponible. |
| `server.loadAvg` | array&lt;float&gt; | `sys_getloadavg()` : charge moyenne 1, 5 et 15 min (3 valeurs ; `[]` si indisponible). |
| `server.cores` | int\|null | Nombre de processeurs logiques (`/proc/cpuinfo`). |
| `server.cpuTempCelsius` | float\|null | Première zone thermique valide, °C (arrondi 0,1 ; plage acceptée −20 à 130 °C). |
| `server.memory` | object\|null | `null` si `/proc/meminfo` illisible. |
| `server.memory.totalBytes` | int | RAM totale, octets. |
| `server.memory.availableBytes` | int | RAM disponible, octets. |
| `server.memory.usedPercent` | int | 0–100. |
| `server.swap` | object\|null | `null` si aucun swap (`SwapTotal = 0`) ou meminfo illisible. |
| `server.swap.totalBytes` | int | Octets. |
| `server.swap.freeBytes` | int | Octets. |
| `server.swap.usedPercent` | int | 0–100. |
| `server.disk` | object | Toujours présent ; zéros si `disk_total_space` échoue. |
| `server.disk.totalBytes` | int | Octets du volume de `/var/www/html`. |
| `server.disk.freeBytes` | int | Octets libres. |
| `server.disk.usedPercent` | int | 0–100 (`0` si total inconnu). |
| `server.uptimeSeconds` | int\|null | `/proc/uptime`, secondes. |
| `server.network` | object\|null | Somme des interfaces hors `lo` ; `null` si aucune interface lisible. |
| `server.network.rxBytes` | int | Octets reçus (cumulés depuis le boot). |
| `server.network.txBytes` | int | Octets émis (cumulés depuis le boot). |
| `server.gpuTempCelsius` | float\|null | Zone thermique dont le `type` contient `gpu`, °C ; `null` sinon. |
| `server.gpuLoadPercent` | float\|null | `nvidia-smi`, % ; `null` sans GPU NVIDIA. |
| `server.phpProcessCount` | int\|null | Processus dont `comm` commence par `php`. |
| `server.opcache` | object | Toujours présent. |
| `server.opcache.usedBytes` | int\|null | Mémoire OPcache utilisée, octets. |
| `server.opcache.hitRate` | float\|null | Taux de succès, % (1 décimale) ; `null` sans statistiques. |
| `docker` | object | Résultat de `DockerStatsService` (mis en cache 10 s). |
| `docker.available` | bool | `false` si socket Docker absent/illisible ou API en erreur. |
| `docker.reason` | string\|null | Motif lisible quand `available=false` (ex. `"Socket Docker absent (/var/run/docker.sock non monté)"`). |
| `docker.totalSwapBytes` | int\|null | Somme des swaps des conteneurs ; `null` si aucune métrique de swap. |
| `docker.containers` | array&lt;object&gt; | Tous les conteneurs (`all=1`), triés par `name` (`strcmp`). |
| `docker.containers[].id` | string | 12 premiers caractères de l'ID Docker. |
| `docker.containers[].name` | string | Nom sans `/` initial. |
| `docker.containers[].image` | string | Image (`""` si absente). |
| `docker.containers[].state` | string | `running`, `exited`… (`"unknown"` si absent). |
| `docker.containers[].status` | string | Libellé Docker (`"Up 3 days"`). |
| `docker.containers[].cpuPercent` | float\|null | % CPU (2 décimales) ; `null` si stats indisponibles, `0.0` si delta système nul. |
| `docker.containers[].memoryUsedBytes` | int\|null | Mémoire moins le cache inactif, octets. |
| `docker.containers[].memoryLimitBytes` | int\|null | Limite mémoire du conteneur, octets. |
| `docker.containers[].memoryPercent` | float\|null | % de la limite (1 décimale). |
| `docker.containers[].swapBytes` | int\|null | Swap du conteneur, octets. |
| `messenger` | object | Vitalité du worker Messenger. |
| `messenger.lastHeartbeat` | string\|null | Dernier heartbeat, `DATE_ATOM` ; `null` si jamais reçu. |
| `messenger.ageSeconds` | int\|null | Âge du heartbeat, secondes, borné à ≥ 0. |
| `messenger.alive` | bool | `true` si `ageSeconds <= 300`. |
| `cameraWs.target` | string | `hôte:port` sondé (`CAMERA_WS_INTERNAL_HOST`/`PORT`). |
| `cameraWs.reachable` | bool | Résultat de `fsockopen` (timeout 1 s). |
| `config.weather` | bool | Météo configurée (même règle que `GET /api/weather`). |
| `config.thermor` | bool | Les 4 variables `ATLANTIC_*` sont non vides. |
| `feeds` | object | Fraîcheur des flux stockés en base. |
| `feeds.solar.ageSeconds` | int\|null | Âge de la clé `solar`, secondes ; `null` si jamais écrite. |
| `feeds.solar.staleAfterSeconds` | int | Seuil fixe `300`. |
| `feeds.fuel.ageSeconds` | int\|null | Âge de la clé `fuel`. |
| `feeds.fuel.staleAfterSeconds` | int | Seuil fixe `10800`. |
| `feeds.thermor.ageSeconds` | int\|null | Âge de la clé `thermor`. |
| `feeds.thermor.staleAfterSeconds` | int | Seuil fixe `1200` (relevé toutes les 15 min). |
| `feeds.waterQuality.ageSeconds` | int\|null | Âge de la clé `water_quality`. |
| `feeds.waterQuality.staleAfterSeconds` | int | Seuil fixe `93600`. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : les compteurs d'octets (`rxBytes`, `txBytes`, `totalBytes`, `memoryUsedBytes`…) doivent être désérialisés en `Long` (jusqu'à 2^63−1). `loadAvg` contient 3 éléments mais peut être vide : traiter comme liste, pas comme triple fixe. La requête n'est pas instantanée : elle inclut une sonde TCP bloquante (1 s), un éventuel `shell_exec nvidia-smi` et l'API Docker (timeout 4 s) — prévoir un timeout client ≥ 10 s. Les stats Docker sont mutualisées par un cache de 10 s, les métriques hôte sont relues à chaque appel.

### `GET /api/status/history` — historique des métriques serveur

Série temporelle des échantillons enregistrés par le scheduler (`ServerMetricsMessage`, toutes les 300 s), tronquée à la fenêtre de rétention de 7 jours.

**Auth** : session seule.

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `days` | query | int | non | Nombre de jours en arrière, défaut 7. Borné à [1, 7] par `max(1, min(7, $days))` ; une valeur non numérique (`days=abc`) devient `0` puis est ramenée à 1. |

**Réponse `200`**

```json
{
  "days": 2,
  "retentionDays": 7,
  "summary": {
    "minTemp": 41.2,
    "maxTemp": 58.9,
    "avgTemp": 49.6,
    "currentTemp": 47.5
  },
  "points": [
    {
      "recordedAt": "2026-12-06T14:30:00+01:00",
      "cpuTempCelsius": 46.8,
      "cpuLoad1m": 0.38,
      "memoryUsedPercent": 41,
      "swapUsedPercent": 24,
      "dockerSwapBytes": 0
    },
    {
      "recordedAt": "2026-12-06T14:35:00+01:00",
      "cpuTempCelsius": 47.1,
      "cpuLoad1m": 0.44,
      "memoryUsedPercent": 42,
      "swapUsedPercent": 25,
      "dockerSwapBytes": 0
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `days` | int | Nombre de jours effectivement appliqué (après bornage). |
| `retentionDays` | int | Rétention maximale, constante `7`. |
| `summary` | object | Statistiques calculées sur les températures CPU de la période. |
| `summary.minTemp` | float\|null | Température minimale, °C ; `null` si aucun point. |
| `summary.maxTemp` | float\|null | Température maximale, °C. |
| `summary.avgTemp` | float\|null | Moyenne, °C (1 décimale). |
| `summary.currentTemp` | float\|null | Dernière température de la série ; si la série est vide, valeur lue en direct sur `/sys` (peut être `null`). |
| `points` | array&lt;object&gt; | Échantillons triés par `recordedAt` croissant. |
| `points[].recordedAt` | string | `DATE_ATOM`. |
| `points[].cpuTempCelsius` | float\|null | °C. |
| `points[].cpuLoad1m` | float\|null | Charge 1 min arrondie à 2 décimales. |
| `points[].memoryUsedPercent` | int\|null | 0–100. |
| `points[].swapUsedPercent` | int\|null | 0–100. |
| `points[].dockerSwapBytes` | int\|null | Somme des swaps Docker au moment du relevé, octets. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : aucune pagination ; à 1 point / 5 min, 7 jours ≈ 2016 points (~200 Ko), donc préférer `days=1` pour un affichage mobile. Les relevés `dockerSwapBytes`, `memoryUsedPercent` ou `swapUsedPercent` peuvent être `null` (valeurs indisponibles au moment du relevé) : série à trous, à filtrer avant un graphe.

## Chauffage (Home Assistant / Wiser)

Les données proviennent d'un collecteur local qui pousse l'état des entités Home Assistant sur `POST /api/home/states` ; le backend en dérive une synthèse pièce par pièce (`climate.*`), stockée en clé/valeur et diffusée en SSE.

### `GET /api/heating` — synthèse courante par pièce

Renvoie la dernière synthèse chauffage enregistrée (une entrée par entité `climate.*`), triée par nom de pièce.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`**

```json
{
  "updatedAt": "2026-12-08T14:31:40+01:00",
  "heatingRooms": 1,
  "rooms": [
    {
      "entityId": "climate.chambre_wiser_room_chauffage",
      "name": "Chambre",
      "temperature": 19,
      "setpoint": null,
      "hvacMode": null,
      "hvacAction": "idle",
      "heating": false,
      "energyKwh": null,
      "humidity": null,
      "updatedAt": "2026-12-08T13:31:32+00:00"
    },
    {
      "entityId": "climate.salon_wiser_room_chauffage",
      "name": "Salon",
      "temperature": 20.4,
      "setpoint": 21,
      "hvacMode": "auto",
      "hvacAction": "heating",
      "heating": true,
      "energyKwh": 101.5,
      "humidity": 56,
      "updatedAt": "2026-12-08T13:31:32+00:00"
    }
  ],
  "actuators": [
    {
      "entityId": "sensor.salon_wiser_heatingactuator_energie_fournie",
      "room": "Salon",
      "index": 1,
      "energyKwh": 60.5
    },
    {
      "entityId": "sensor.salon_wiser_heatingactuator_energie_fournie_2",
      "room": "Salon",
      "index": 2,
      "energyKwh": 41
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `updatedAt` | string | Instant de l'ingestion (heure serveur), `DATE_ATOM`. |
| `heatingRooms` | int | Nombre de pièces avec `hvac_action=heating`. |
| `rooms` | array&lt;object&gt; | Une entrée par entité `climate.*`, triée par `name` (`strcasecmp`). |
| `rooms[].entityId` | string | `entity_id` Home Assistant. |
| `rooms[].name` | string | Attribut `name` (sinon `friendly_name`, sinon `entityId`), première lettre en majuscule. |
| `rooms[].temperature` | float\|null | Attribut `current_temperature`, °C. |
| `rooms[].setpoint` | float\|null | Attribut `temperature` (consigne), °C. |
| `rooms[].hvacMode` | string\|null | Attribut `hvac_mode` (`auto`, `heat`, `off`…). |
| `rooms[].hvacAction` | string\|null | Attribut `hvac_action` (`heating`, `idle`…). |
| `rooms[].heating` | bool | `true` si `hvac_action == "heating"`. |
| `rooms[].energyKwh` | float\|null | Somme des compteurs `sensor.<pièce>_wiser_heatingactuator_energie_fournie[_N]` de la pièce, **kWh cumulés depuis la mise en service** ; `null` si la pièce n'a pas de capteur. |
| `rooms[].humidity` | float\|null | `sensor.<pièce>_wiser_room_humidite`, %. |
| `rooms[].updatedAt` | string\|null | `last_updated` Home Assistant tel que poussé (fuseau du collecteur, souvent UTC). |
| `actuators` | array&lt;object&gt; | Un élément par compteur d'énergie d'actionneur. |
| `actuators[].entityId` | string | `entity_id` du capteur d'énergie. |
| `actuators[].room` | string | Nom de pièce dérivé de l'entité `climate` correspondante. |
| `actuators[].index` | int | Numéro d'actionneur dans la pièce (`_2` → 2, sinon 1). |
| `actuators[].energyKwh` | float | Compteur de l'actionneur, kWh. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : si aucune ingestion n'a encore eu lieu, le corps est un **tableau JSON vide** (`[]`) et non un objet — le parseur doit accepter les deux (`JsonElement`/`Object` selon la racine). `setpoint`, `temperature`, `hvacMode`, `hvacAction`, `energyKwh`, `humidity` et `rooms[].updatedAt` sont nullables. `energyKwh` est un cumul (kWh), pas une puissance : l'écart entre deux relevés donne la consommation. Cet endpoint n'est pas rafraîchi en continu : utiliser le flux SSE pour un affichage temps réel.

### `GET /api/heating/stream` — flux SSE de la synthèse chauffage

Flux `text/event-stream` qui pousse la synthèse chauffage à chaque changement de la valeur stockée (et immédiatement à la connexion).

**Auth** : session seule (cookie de session obligatoire ; l'échec d'authentification renvoie du JSON, pas du SSE).

**Paramètres** : aucun.

**Réponse `200`** : en-têtes `Content-Type: text/event-stream`, `Cache-Control: no-cache`, `X-Accel-Buffering: no`. Trames exactes (une trame vide sépare deux blocs) :

```text
event: heating
data: {"updatedAt":"2026-12-08T14:31:40+01:00","heatingRooms":1,"rooms":[{"entityId":"climate.salon_wiser_room_chauffage","name":"Salon","temperature":20.4,"setpoint":21,"hvacMode":"auto","hvacAction":"heating","heating":true,"energyKwh":101.5,"humidity":56,"updatedAt":"2026-12-08T13:31:32+00:00"}],"actuators":[]}

```

Trame de keep-alive (ligne de commentaire, aucune donnée, sans événement) :

```text
: keep-alive

```

| Champ | Type | Description |
|---|---|---|
| nom d'événement | string | Toujours `heating` (`HeatingStream::eventName()`), à écouter explicitement ; aucun événement `message` n'est émis. |
| `data` | string (JSON) | Objet identique au corps de `GET /api/heating` (tableau vide `[]` si rien n'a été enregistré). |

Cadence : relecture de la valeur stockée toutes les **2 s** ; une trame n'est émise **que si le JSON a changé** (première trame toujours émise à la connexion). Après **60 s** sans changement ni émission, une ligne `: keep-alive` est envoyée. La connexion est **fermée par le serveur au bout de 300 s** ; aucun champ `retry:` n'est émis.

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée (réponse JSON classique, le flux n'est jamais ouvert) | corps 401 standard |

**Notes Android** : utiliser `okhttp3:okhttp-sse` (`EventSources.createFactory(client)`), pas Retrofit. Le `data` est un objet JSON complet à parser comme `GET /api/heating`. Régler le `readTimeout` du client SSE au-delà de 60 s (sinon le keep-alive est suivi d'une coupure au bout des 5 min) et **reconnecter explicitement** à la fermeture du flux (le serveur coupe à 300 s ; un `EventSource` navigateur le fait seul, OkHttp non — réutiliser le même `CookieJar`). Les événements `heating` arrivent avec une latence ≤ 2 s après l'écriture en base.

### `GET /api/heating/history` — historique et statistiques par pièce

Série temporelle par entité `climate.*` sur la fenêtre de rétention (30 jours), avec statistiques agrégées et consommation calculée.

**Auth** : session seule.

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `days` | query | int | non | Défaut 7, borné à [1, 30] (`max(1, min(30, $days))`) ; `days=abc` → 0 → ramené à 1. |

**Réponse `200`**

```json
{
  "days": 7,
  "retentionDays": 30,
  "rooms": [
    {
      "entityId": "climate.salon_wiser_room_chauffage",
      "name": "Salon",
      "summary": {
        "currentTemp": 20.5,
        "currentSetpoint": 21,
        "heating": false,
        "hvacAction": "idle",
        "minTemp": 19,
        "maxTemp": 21.2,
        "avgTemp": 20.1,
        "heatingPercent": 41.2,
        "energyKwh": 101.5,
        "consumedKwh": 1.5,
        "samples": 672
      },
      "points": [
        {
          "ts": "2026-12-08T12:00:00+01:00",
          "temperature": 20.4,
          "setpoint": 21,
          "heating": true,
          "energyKwh": 100
        },
        {
          "ts": "2026-12-08T12:15:00+01:00",
          "temperature": 20.5,
          "setpoint": 21,
          "heating": false,
          "energyKwh": 101.5
        }
      ]
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `days` | int | Fenêtre appliquée après bornage. |
| `retentionDays` | int | Rétention, constante `30`. |
| `rooms` | array&lt;object&gt; | Une entrée par entité présente en base sur la période, triée par `entityId` (`ksort`). |
| `rooms[].entityId` | string | `entity_id`. |
| `rooms[].name` | string | Nom de la pièce issu de la synthèse courante ; à défaut, l'`entityId`. |
| `rooms[].summary` | object | Statistiques sur la période. |
| `rooms[].summary.currentTemp` | float\|null | Température du dernier échantillon, °C. |
| `rooms[].summary.currentSetpoint` | float\|null | Consigne du dernier échantillon, °C. |
| `rooms[].summary.heating` | bool | `true` si le dernier échantillon a `hvac_action=heating`. |
| `rooms[].summary.hvacAction` | string\|null | `hvac_action` du dernier échantillon. |
| `rooms[].summary.minTemp` | float\|null | Minimum sur la période (échantillons non nuls), °C. |
| `rooms[].summary.maxTemp` | float\|null | Maximum, °C. |
| `rooms[].summary.avgTemp` | float\|null | Moyenne, °C (1 décimale). |
| `rooms[].summary.heatingPercent` | float\|null | Part des échantillons en chauffe, % (1 décimale). |
| `rooms[].summary.energyKwh` | float\|null | Compteur cumulé du dernier échantillon, kWh. |
| `rooms[].summary.consumedKwh` | float | Somme des accroissements positifs du compteur sur la période, kWh (2 décimales) ; repart à 0 si le compteur a été réinitialisé. |
| `rooms[].summary.samples` | int | Nombre d'échantillons. |
| `rooms[].points` | array&lt;object&gt; | Points triés par `ts` croissant. |
| `rooms[].points[].ts` | string | `DATE_ATOM`. |
| `rooms[].points[].temperature` | float\|null | °C. |
| `rooms[].points[].setpoint` | float\|null | °C. |
| `rooms[].points[].heating` | bool | `hvac_action=heating` à cet instant. |
| `rooms[].points[].energyKwh` | float\|null | Compteur cumulé, kWh. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : un échantillon est inséré **uniquement si l'état change, ou au plus toutes les 15 min** : la densité réelle des `points` est donc irrégulière (≈ 672 points/pièce sur 7 jours si rien ne bouge). Aucune pagination : sur 30 jours la réponse peut dépasser plusieurs centaines de Ko. `hvacMode` est stocké en base mais **n'est pas exposé** ici (seul `hvacAction` l'est).

### `POST /api/home/states` — ingestion des états Home Assistant

Point d'ingestion machine-à-machine utilisé par le collecteur local `ha-collector` : il transmet la sortie de `/api/states` de Home Assistant, filtrée par domaine. Le backend en dérive la synthèse chauffage et l'historique.

**Auth** : publique (route en `PUBLIC_ACCESS`), protégée par un Bearer token comparé en temps constant à `HOME_PUSH_TOKEN`. Aucun cookie de session ni jeton CSRF.

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `Authorization` | header | string | oui | `Bearer <HOME_PUSH_TOKEN>`, schéma insensible à la casse. |
| `states` | body | array&lt;object&gt; | oui | 1 à 500 entrées. Tableau vide ou > 500 → 400. |
| `states[].entity_id` | body | string | oui | Non vide et contenant un `.` (ex. `climate.salon`). |
| `states[].state` | body | string | oui | Valeur brute de l'entité (`heat`, `20.4`…). |
| `states[].attributes` | body | object | non | Absent, `null` ou objet ; un scalaire est refusé. |
| `states[].last_updated` | body | string | non | Recopié tel quel et exposé comme `rooms[].updatedAt` dans la synthèse. |

Le corps complet (tous les états) est stocké tel quel sous la clé `home` (`{"updatedAt":…,"states":[…]}`) ; seule la synthèse `climate.*` alimente `GET /api/heating`.

**Réponse `202`**

```json
{
  "status": "recorded"
}
```

| Champ | Type | Description |
|---|---|---|
| `status` | string | Toujours `"recorded"`. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `503` | `HOME_PUSH_TOKEN` non configuré (vide) | `{"error":"Home push is not configured."}` |
| `401` | En-tête `Authorization` absent, mal formé ou token différent (+ `WWW-Authenticate: Bearer`) | `{"error":"A valid Bearer token is required."}` |
| `400` | JSON invalide, `states` absent/non tableau/vide, ou plus de 500 entrées | `{"error":"A JSON payload with a non-empty states array (at most 500 entries) is required."}` |
| `400` | Un état échoue à la validation (`entity_id` non string/sans point, `state` non string, `attributes` non objet) | `{"error":"Each state must be an object with a non-empty entity_id string, a state string and an optional attributes object."}` |

**Notes Android** : endpoint réservé au collecteur Python local (token de machine), sans rapport avec le parcours de connexion Android ; ne pas l'exposer dans l'application. Le collecteur envoie à chaque changement ou au plus toutes les 60 s (`PUSH_INTERVAL`), avec un poll Home Assistant à 30 s (`POLL_SECONDS`).

## Solaire

Production AC d'un micro-onduleur Tuya poussée par un collecteur local (`POST /api/solar/measurements`), prévision horaire par `forecast.solar`, et diffusion temps réel en SSE.

### `GET /api/solar` — production courante

Renvoie la dernière valeur de production stockée en clé/valeur. Trois formes possibles selon l'état de l'onduleur (voir notes).

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** (onduleur disponible, mesure enregistrée pendant la fenêtre de production)

```json
{
  "id": 1042,
  "ts": "2026-12-08T12:34:56+01:00",
  "production": 452.5
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant de la ligne `solar_stat` normalisée (`SolarStat`) ; **absent** des deux autres formes de réponse. |
| `ts` | string | Horodatage de la mesure, `DATE_ATOM` (forme sérialisée RFC 3339 pour la forme `SolarStat`). |
| `production` | float\|null | Puissance AC, **watts** ; `null` quand l'onduleur est indisponible. |
| `available` | bool | Présent **uniquement** et toujours `false` quand l'onduleur est déclaré indisponible. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : trois corps distincts coexistent — `{"id","ts","production"}` (mesure en fenêtre solaire), `{"ts","production":0}` (mesure hors fenêtre : la valeur mesurée n'est **pas** conservée, `production` vaut toujours `0`), `{"ts","production":null,"available":false}` (onduleur indisponible), et `[]` si rien n'a jamais été enregistré. Modéliser avec `production: Float?` et `available: Boolean?`. `production` est en **watts** (pas en kW) ; c'est une puissance instantanée, pas une énergie.

### `GET /api/solar/forecast` — prévision de production PV

Prévision `forecast.solar` stockée par le scheduler (rafraîchissement horaire, minute 25), exprimée en Wh par jour et en watts au pic.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`**

```json
{
  "ts": "2026-12-08T13:25:02+01:00",
  "available": true,
  "daily": {
    "2026-12-08": 3120,
    "2026-12-09": 2480,
    "2026-12-10": 1540
  },
  "peakWatts": 812,
  "peakHour": "12h00",
  "params": {
    "declination": 35,
    "azimuth": 0,
    "kwp": 2.75,
    "kwpEstimated": true
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `ts` | string | Instant du calcul, `DATE_ATOM`. |
| `available` | bool | `false` quand `forecast.solar` a échoué : le corps se réduit alors à `{"ts","available"}`. |
| `daily` | object | Clés `YYYY-MM-DD` (triées), valeurs = énergie attendue en **Wh**. Présent seulement si `available=true`. |
| `peakWatts` | float\|null | Puissance maximale prévue, W ; `null` si l'amont ne fournit pas de série horaire. |
| `peakHour` | string\|null | Heure locale du pic au format `Hhi` (`"12h00"`), fuseau `Europe/Paris`. |
| `params` | object | Paramètres de calcul (configuration serveur). |
| `params.declination` | float | Inclinaison, degrés (`SOLAR_FORECAST_DECLINATION`, défaut 35). |
| `params.azimuth` | int | Azimut, degrés, 0 = plein sud (`SOLAR_FORECAST_AZIMUT`, défaut 0). |
| `params.kwp` | float | Puissance crête utilisée, kWp (forcée par `SOLAR_FORECAST_KWP`, sinon estimée). |
| `params.kwpEstimated` | bool | `true` si `kwp` a été estimé à partir de la production maximale relevée, `false` s'il est configuré. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : `daily` est un **objet** dont les clés sont des dates (`YYYY-MM-DD`), pas un tableau : nécessite un `Map<String, Double>` (les valeurs sont numériques JSON, donc flottantes à la lecture). Une prévision indisponible renvoie `{"ts":…,"available":false}` sans `daily`/`peakWatts`/`params`, et `[]` si la clé n'a jamais été écrite. Données rafraîchies au mieux une fois par heure : pas de polling agressif nécessaire.

### `GET /api/solar/stream` — flux SSE de la production

Flux `text/event-stream` qui pousse la valeur solaire stockée à chaque changement (le collecteur pousse toutes les 2 à 60 s).

**Auth** : session seule (l'échec d'authentification renvoie du JSON, pas du SSE).

**Paramètres** : aucun.

**Réponse `200`** : en-têtes `Content-Type: text/event-stream`, `Cache-Control: no-cache`, `X-Accel-Buffering: no`.

```text
event: solar
data: {"id":1042,"ts":"2026-12-08T12:34:56+01:00","production":452.5}

```

```text
: keep-alive

```

| Champ | Type | Description |
|---|---|---|
| nom d'événement | string | Toujours `solar` (`SolarStream::eventName()`), à écouter explicitement. |
| `data` | string (JSON) | Corps identique à `GET /api/solar` (une des trois formes, ou `[]`). |

Cadence : relecture toutes les **2 s**, émission **uniquement si le JSON change** (première trame toujours immédiate). Ligne `: keep-alive` après **60 s** sans émission. Fermeture serveur au bout de **300 s**, sans champ `retry:`.

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : même topologie que `GET /api/heating/stream` (OkHttp SSE, reconnexion manuelle à la fermeture des 5 min, keep-alive 60 s à couvrir par le timeout de lecture, cookie jar partagé). Le `data` doit tolérer les trois formes de `GET /api/solar` et le tableau vide.

### `POST /api/solar/measurements` — ingestion des mesures de l'onduleur

Point d'ingestion machine-à-machine du collecteur solaire local (TinyTuya), qui pousse la même charge utile que sur MQTT.

**Auth** : publique (route en `PUBLIC_ACCESS`), protégée par un Bearer token comparé en temps constant à `SOLAR_PUSH_TOKEN`. Aucun cookie de session ni jeton CSRF.

**Paramètres**

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `Authorization` | header | string | oui | `Bearer <SOLAR_PUSH_TOKEN>`, schéma insensible à la casse. |
| `available` | body | bool | non | Disponibilité de l'onduleur. Si présent, doit être un booléen strict (`true`/`false`), pas `"false"`. |
| `ac_power` | body | number | conditionnel | Puissance AC, **watts**. Obligatoire (numérique et fini) sauf si `available=false` ; interdit si `available=false`. |

**Réponse `202`**

```json
{
  "status": "recorded"
}
```

| Champ | Type | Description |
|---|---|---|
| `status` | string | `"recorded"` : mesure en fenêtre de production, ligne `solar_stat` créée/mise à jour + clé `solar` réécrite. |

Les autres issues renvoient également un corps `{"status": <string>}` :

| Corps | Code | Signification |
|---|---|---|
| `{"status":"unavailable"}` | `202` | `available=false` : l'onduleur est marqué indisponible, aucune ligne de mesure créée. |
| `{"status":"current"}` | `202` | Hors fenêtre de production avec `available=true` : la valeur courante est publiée, sans ligne d'historique. |
| `{"status":"ignored_outside_production_period"}` | `200` | Hors fenêtre et sans `available=true` : la mesure est ignorée (statut HTTP **200**, pas 202). |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `503` | `SOLAR_PUSH_TOKEN` non configuré (vide) | `{"error":"Solar push is not configured."}` |
| `401` | En-tête `Authorization` absent/mal formé ou token différent (+ `WWW-Authenticate: Bearer`) | `{"error":"A valid Bearer token is required."}` |
| `400` | JSON invalide (non-objet) ou `available` présent mais non booléen | `{"error":"A JSON object with a boolean availability is required."}` |
| `400` | `available=false` accompagné d'un `ac_power` | `{"error":"An unavailable inverter cannot provide a power measurement."}` |
| `400` | `ac_power` absent, non numérique ou non fini (`"1e9999"`) | `{"error":"A JSON payload with a numeric ac_power value is required."}` |

**Notes Android** : endpoint réservé au collecteur (token de machine). Une lecture valide de `0` W est une vraie mesure (`{"available":true,"ac_power":0}`), à distinguer d'une indisponibilité (`available=false`, sans `ac_power`). L'historique `solar_stat` n'est alimenté que dans la fenêtre de production, calculée sur une table mensuelle codée en dur (ex. décembre : 8 h 30 – 16 h 30, heure serveur).

## Informations locales

Widgets d'information locale : 3 prochains départs de la gare (flux Train Nomade / SNCF rafraîchi toutes les 120 s par le scheduler) et prochaines collectes de déchets (calendrier importé en base par migration, sans rafraîchissement par API).

### `GET /api/local/trains` — prochains départs

Renvoie au maximum les 3 prochains départs non passés de la gare 87213421, à partir du dernier relevé stocké.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** (relevé disponible)

```json
{
  "available": true,
  "stale": false,
  "collectedAt": "2026-12-08T14:30:04+01:00",
  "departures": [
    {
      "number": "2",
      "destination": "Strasbourg",
      "scheduled": "2026-12-08T14:41:00+01:00",
      "estimated": "2026-12-08T14:46:00+01:00",
      "delay": 300,
      "platform": "1",
      "cancelled": false,
      "noRealtime": false
    },
    {
      "number": "3",
      "destination": "Wissembourg",
      "scheduled": "2026-12-08T15:02:00+01:00",
      "estimated": "2026-12-08T15:02:00+01:00",
      "delay": 0,
      "platform": null,
      "cancelled": true,
      "noRealtime": true
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `available` | bool | `true` si un relevé exploitable est stocké. |
| `stale` | bool | `true` si le relevé est périmé (`perime_apres <= maintenant`) : les infos temps réel ne sont plus fiables. |
| `collectedAt` | string | Instant de collecte du flux amont, `DATE_ATOM`. |
| `departures` | array&lt;object&gt; | 0 à 3 départs, triés par `estimated` croissant, départs passés exclus. |
| `departures[].number` | string | Numéro de circulation — **chaîne**, pas un entier. |
| `departures[].destination` | string | Nom de destination résolu (`noms`), à défaut le code brut. |
| `departures[].scheduled` | string | Horaire théorique, `DATE_ATOM` (fuseau `Europe/Paris`). |
| `departures[].estimated` | string | Horaire estimé = théorique + `delay`, `DATE_ATOM` (à ignorer visuellement si `stale`). |
| `departures[].delay` | int | Retard en **secondes** (`0` si l'amont n'en fournit pas). |
| `departures[].platform` | string\|null | Voie, `null` si non annoncée. |
| `departures[].cancelled` | bool | `true` si le départ est annulé (`an` ou `x`). |
| `departures[].noRealtime` | bool | `true` si l'horaire est théorique (pas de temps réel). |

Lorsqu'aucun relevé exploitable n'est stocké (ou que sa date de service est illisible), le corps est réduit à :

```json
{
  "available": false
}
```

| Champ | Type | Description |
|---|---|---|
| `available` | bool | `false` : aucun horaire exploitable, aucune autre clé n'est émise. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : le corps n'a pas de schéma constant — l'absence de relevé renvoie `{"available":false}` **sans** `stale`/`collectedAt`/`departures` : toutes les autres propriétés doivent être nullables, et `available` doit être lu avant le reste. `number` est une chaîne. `delay` est en secondes (le dashboard l'affiche en minutes). Relevé amont renouvelé toutes les 120 s : un rafraîchissement de 60 à 120 s côté app est cohérent.

### `GET /api/local/waste` — prochaines collectes

Renvoie la prochaine date de collecte, à venir ou du jour, pour chaque type de déchet, à partir du calendrier stocké (comparaison à la date du jour en `Europe/Paris`).

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`**

```json
{
  "household": "2026-12-16",
  "recycling": "2026-12-11"
}
```

| Champ | Type | Description |
|---|---|---|
| `household` | string\|null | Prochaine collecte des ordures ménagères, date locale `YYYY-MM-DD` ; `null` si le calendrier est absent, invalide, ou épuisé. |
| `recycling` | string\|null | Prochaine collecte du recyclage, date locale `YYYY-MM-DD` ; `null` dans les mêmes cas. |

**Erreurs**

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | corps 401 standard |

**Notes Android** : les valeurs sont des **dates civiles sans heure** (`YYYY-MM-DD`, fuseau `Europe/Paris`), à parser en `LocalDate` (pas en `Instant`) pour éviter tout décalage de fuseau. Les deux clés peuvent être `null` simultanément : ne pas considérer ce cas comme une erreur réseau. Le calendrier n'est pas rafraîchi par un endpoint (importé en base par migration) : la réponse est stable sur plusieurs jours, un cache local long est sans risque.

## Carburants

### `GET /api/fuel` — prix des carburants de la station suivie

Relit la valeur `fuel` de la table `key_value`, écrite toutes les heures par le collecteur (`FuelService::update()`, cron `5 * * * *` sur l'API prix-carburants pour la station 67250002) : aucun appel réseau au moment de la requête.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : objet indexé par le **nom du cas** de l'énumération `FuelType` (`Gazole`, `SP98`, `SP95E10`). Chaque valeur est l'entité `FuelStat` normalisée par le Serializer Symfony (tous les getters, aucune valeur `null` supprimée). Les clés sont dans l'ordre renvoyé par l'API amont et peuvent être absentes si la station ne publie pas le carburant.

```json
{
  "Gazole": {
    "id": 58214,
    "ts": "2026-07-14T06:05:09+00:00",
    "type": "B7",
    "price": 1.712
  },
  "SP98": {
    "id": 58215,
    "ts": "2026-07-14T06:05:09+00:00",
    "type": "E5",
    "price": 1.849
  },
  "SP95E10": {
    "id": 58216,
    "ts": "2026-07-14T06:05:09+00:00",
    "type": "E10",
    "price": 1.783
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `Gazole` | object | Entrée du gazole. Clé présente seulement si le carburant figure dans la réponse amont **et** dans la liste blanche `['Gazole', 'SP95-E10', 'SP98']`. |
| `SP98` | object | Entrée du SP98, même contrat que `Gazole`. |
| `SP95E10` | object | Entrée du SP95-E10, même contrat que `Gazole`. |
| `<clé>.id` | int | Identifiant de la ligne `FuelStat` en base. |
| `<clé>.ts` | string | Date RFC 3339 (`Y-m-d\TH:i:sP`) posée à chaque collecte, dans le fuseau du processus PHP (UTC en conteneur). Rafraîchie à chaque cycle horaire même quand le prix ne change pas. |
| `<clé>.type` | string | Code `picto` de l'amont : `B7` (gazole), `E5` (SP98), `E10` (SP95-E10). Même information que la clé, sous forme de code. |
| `<clé>.price` | float | Prix en euros par litre, repris tel quel de `Price.value` de l'API amont. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : quand aucune collecte n'a encore eu lieu, la réponse est un **tableau JSON vide** `[]` (et non `{}`) — désérialiser avec un type tolérant aux deux formes. Les trois clés ne sont pas garanties : itérer sur les entrées reçues plutôt que sur une liste fixe. `id` change dès que le collecteur crée une nouvelle ligne (comparaison stricte `===` du prix) : ne pas l'utiliser comme identifiant stable. Les prix sont des flottants (`Double`), jamais des chaînes. Aucun en-tête de cache n'est posé : rafraîchir au rythme du collecteur, 1 h.

## Qualité de l'air

### `GET /api/airQuality` — indice et polluants courants

Relit la valeur `air_quality` de `key_value`, calculée par `AirQualityService::evaluateAirQuality()` à partir des mesures Open-Meteo (`current`), avec un cycle de rafraîchissement de 6 h (cron `0 */6 * * *`).

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : objet à 8 clés fixes, toutes toujours présentes (les `null` ne sont pas supprimés).

```json
{
  "score": 7.6,
  "status": "Bonne qualité",
  "aqi": 88,
  "aqi_level": "moderate",
  "pm25": 28.0,
  "pm10": 34.0,
  "ozone": 132.0,
  "updated_at": "2026-07-14T10:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `score` | float | Note sur 10, **valeur dérivée** : part de 10,0, bonifications additives par polluant sous seuil et pénalités (−3 PM2,5 ≥ 50, −2 PM10 ≥ 80, −2 ozone ≥ 100, −1 NO2 ≥ 80, −1 SO2 ≥ 40, −1 CO ≥ 8), plafonnée à 10,0 puis arrondie à une décimale. |
| `status` | string | Libellé dérivé de `score` : `Qualité excellente` (≥ 8,5), `Bonne qualité` (≥ 7,0), `Qualité moyenne` (≥ 5,5), `Qualité médiocre` (≥ 3,5), `Qualité faible` (≥ 2,0), sinon `Mauvaise qualité`. |
| `aqi` | int\|float\|null | Indice US AQI repris sans transformation de `current.us_aqi` (échelle 0–500) ; `null` si l'amont n'a rien renvoyé. |
| `aqi_level` | string | Classe dérivée de `aqi` : `good` (< 50), `moderate` (< 100), `unhealthy_sensitive` (< 150), `unhealthy` (< 200), `very_unhealthy` (< 300), sinon `hazardous`. Vaut `good` quand `aqi` est `null` (valeur initiale du calcul). |
| `pm25` | float\|null | Particules fines PM2,5 en µg/m³, valeur amont brute. |
| `pm10` | float\|null | Particules PM10 en µg/m³, valeur amont brute. |
| `ozone` | float\|null | Ozone en µg/m³, valeur amont brute. |
| `updated_at` | string\|null | Horodatage de la mesure amont (`current.time` d'Open-Meteo) : ISO 8601 **local, sans décalage ni secondes**, p. ex. `2026-07-14T10:00`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : deux formes de corps possible — `[]` (tableau vide, aucune collecte) ou l'objet ci-dessus. `pm25`, `pm10`, `ozone`, `aqi` et `updated_at` sont nullables ; le JSON peut encoder un flottant entier sans décimale (`28.0` devient `28`), donc utiliser `Double`/`toDouble()` et non `Int`. `updated_at` n'a pas de fuseau : le lire en `LocalDateTime`, pas en `OffsetDateTime`. `score` et `status` étant calculés, ne pas recalculer la classe à partir de `aqi`. Cycle amont : 6 h.

## Qualité de l'eau potable

### `GET /api/waterQuality` — conformité de l'eau du réseau

Relit la valeur `water_quality` de `key_value`, calculée par `WaterQualityService::evaluateWaterQuality()` à partir des analyses Hub'Eau du code commune 67474 (50 résultats max), avec un cycle de rafraîchissement de 12 h (cron `0 */12 * * *`).

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : objet à 4 clés fixes, toutes toujours présentes.

```json
{
  "score": 9.1,
  "status": "Excellente qualité",
  "sampleCount": 50,
  "oldestSampleAt": "2026-05-12"
}
```

| Champ | Type | Description |
|---|---|---|
| `score` | float | Note sur 10, **valeur dérivée** : moyenne pondérée des notes par catégorie (bactériologie 0,40, chimie 0,35, sensoriel 0,25) arrondie à une décimale. Une catégorie sans mesure compte pour 10,0. |
| `status` | string | Libellé dérivé de `score` : `Excellente qualité` (≥ 9), `Bonne qualité` (≥ 7), `Qualité moyenne` (≥ 5), `Qualité médiocre` (≥ 3), sinon `Eau non conforme`. |
| `sampleCount` | int | Nombre de **lignes de résultat** amont retenues (`count($data['data'])`, 0 à 50), et non un nombre de prélèvements distincts ni de paramètres. |
| `oldestSampleAt` | string\|null | Date civile (`YYYY-MM-DD`) du prélèvement le plus ancien parmi ces lignes. `null` si aucune ligne, **ou** si une seule date est absente/inexploitable (le calcul est alors abandonné pour l'ensemble). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : `[]` (tableau vide) si aucune collecte, sinon l'objet ci-dessus. Jeu d'analyses vide côté amont ⇒ objet complet avec `score` `10`, `status` `Excellente qualité`, `sampleCount` `0`, `oldestSampleAt` `null` : `oldestSampleAt == null` ne signifie donc pas « pas de données ». `oldestSampleAt` est une date civile (`LocalDate`), pas un instant. Cycle amont : 12 h.

## Chauffe-eau Thermor

### `GET /api/thermor` — état courant du chauffe-eau

Relit la valeur `thermor` de `key_value`, c'est-à-dire l'entité `WaterHeaterStat` normalisée, écrite toutes les 60 s depuis la passerelle Overkiz (`ThermorService::update()`), et y ajoute la prochaine plage creuse du planning quand le mode absence est actif.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : toutes les clés de l'entité, plus `nextHeatingSlot` conditionnel.

```json
{
  "id": 20457,
  "ts": "2026-07-14T09:41:12+00:00",
  "wh": 12849312,
  "available40Degrees": 132,
  "heatingState": false,
  "waterTemperature": 56.4,
  "absenceMode": true,
  "nextHeatingSlot": "demain 00:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant de la ligne `WaterHeaterStat` en base ; une nouvelle ligne est créée dès qu'une des cinq mesures change. |
| `ts` | string | Date RFC 3339 (`Y-m-d\TH:i:sP`) de la dernière collecte, fuseau du processus PHP (UTC en conteneur). Rafraîchie toutes les 60 s. |
| `wh` | int | Compteur **cumulé** d'énergie électrique en **wattheures** (`core:ElectricEnergyConsumptionState`). Dépassera un `Int` 32 bits : lire en `Long`. |
| `available40Degrees` | int | Volume d'eau chaude disponible ramené à 40 °C, en **litres** (`core:RemainingHotWaterState`) ; 0 à ~200 pour la cuve installée. |
| `heatingState` | bool | `true` si la résistance chauffe (`core:HeatingStatusState` différent de `off`). |
| `waterTemperature` | float\|null | Température d'eau mesurée en °C (`modbuslink:MiddleWaterTemperatureState`) ; `null` seulement si la colonne a été vidée, l'ingestion n'écrit que des valeurs numériques. |
| `absenceMode` | bool | Mode absence actif (`modbuslink:DHWAbsenceModeState`). La colonne est nullable en base mais le getter renvoie toujours un booléen. |
| `nextHeatingSlot` | string\|null | **Présent uniquement si `absenceMode` vaut `true`** ; libellé calculé du prochain début de plage creuse strictement futur : `aujourd'hui HH:MM`, `demain HH:MM` ou `<jour> HH:MM` (jour en français minuscule, ex. `jeudi 00:00`). `null` si le planning ne contient aucune plage future sur 7 jours. La clé est absente quand `absenceMode` est `false`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |
| `500` | Planning stocké (`thermor_schedule`) syntaxiquement invalide : `ThermorScheduleService::getSchedule()` lève `InvalidArgumentException`, non intercepté | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : `[]` (tableau vide) tant qu'aucune collecte n'a eu lieu. `nextHeatingSlot` est un libellé **affichable tel quel**, pas une date parsable. `absenceMode` et `nextHeatingSlot` sont décorrélés du rafraîchissement des mesures : interroger l'endpoint après un `POST`/`DELETE` sur `/absence-mode` pour voir la bascule (l'appel est asynchrone côté passerelle). Cycle amont : 60 s, c'est aussi la cadence de rafraîchissement pertinente.

### `POST /api/thermor/absence-mode` — activer le mode absence

Demande à la passerelle Overkiz de passer le chauffe-eau en mode absence pour un an (`setAbsenceMode` `prog`, dates d'absence envoyées à l'instant de l'appel et à +1 an) ; l'état `thermor` n'est pas modifié par l'appel lui-même.

**Auth** : session + `X-CSRF-Token` + `ROLE_ADMIN`, **et** en-tête `Authorization: Bearer <THERMOR_API_TOKEN>` (triple contrôle, dans cet ordre : CSRF, rôle, Bearer).

**Paramètres** : aucun corps. Deux en-têtes obligatoires : `X-CSRF-Token` (jeton `api` lu sur `GET /api/session`) et `Authorization: Bearer <token>`.

**Réponse `202`** :

```json
{
  "enabled": true,
  "validUntil": "2027-07-14T11:05:00+02:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `enabled` | bool | Toujours `true` pour cette route (valeur demandée à la passerelle). |
| `validUntil` | string | Fin de la période d'absence envoyée à la passerelle : date RFC 3339 (`Y-m-d\TH:i:sP`) calculée à `now + 1 an` dans le fuseau `APP_TIMEZONE` (Europe/Paris, d'où `+02:00` en été). Jamais `null` sur cette route. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente **ou** `X-CSRF-Token` absent/invalide (contrôlé avant le rôle) | `{"error":"Authentication required."}` |
| `403` | Session valide sans `ROLE_ADMIN` | Page d'erreur Symfony par défaut (pas de JSON applicatif) |
| `503` | `THERMOR_API_TOKEN` vide : contrôle non configuré (vérifié avant le Bearer) | `{"error":"Water-heater control is not configured."}` |
| `401` | En-tête `Authorization` absent, mal formé, ou token différent de `THERMOR_API_TOKEN` (comparaison `hash_equals`) ; réponse accompagnée de `WWW-Authenticate: Bearer` | `{"error":"A valid Bearer token is required."}` |
| `429` | Budget d'appels Overkiz épuisé (`ThermorRateLimitedException`) ; réponse accompagnée de l'en-tête `Retry-After: <secondes>` (minimum 1) | `{"error":"The water-heater API budget is exhausted; try again later."}` |
| `500` | Échec amont non intercepté après le contrôle d'accès : HTTP non-2xx Overkiz, appareil introuvable ou indisponible, commande non supportée par le modèle (`RuntimeException`/`OverkizApiException`) | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : le succès est `202 Accepted`, pas `200` — vérifier le code et non la réussite HTTP générique. Deux jetons différents sont nécessaires (`X-CSRF-Token` de session et Bearer d'exploitation) : sans le second, la route répond `401` avec un corps différent de celui des erreurs de session, d'où l'intérêt de lire le corps avant de déconnecter. La bascule n'étant confirmée que par la passerelle, relire `GET /api/thermor` (rafraîchissement 60 s) et respecter `Retry-After` en cas de `429`.

### `DELETE /api/thermor/absence-mode` — désactiver le mode absence

Envoie `setAbsenceMode` `off` à la passerelle pour lever le mode absence ; mêmes contrôles que l'activation.

**Auth** : session + `X-CSRF-Token` + `ROLE_ADMIN`, **et** en-tête `Authorization: Bearer <THERMOR_API_TOKEN>` (CSRF, puis rôle, puis Bearer).

**Paramètres** : aucun corps. Mêmes en-têtes obligatoires que le `POST`.

**Réponse `202`** :

```json
{
  "enabled": false,
  "validUntil": null
}
```

| Champ | Type | Description |
|---|---|---|
| `enabled` | bool | Toujours `false` pour cette route. |
| `validUntil` | string\|null | Toujours `null` : aucune période d'absence n'est calculée pour une désactivation. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente **ou** `X-CSRF-Token` absent/invalide (contrôlé avant le rôle) | `{"error":"Authentication required."}` |
| `403` | Session valide sans `ROLE_ADMIN` | Page d'erreur Symfony par défaut (pas de JSON applicatif) |
| `503` | `THERMOR_API_TOKEN` vide : contrôle non configuré | `{"error":"Water-heater control is not configured."}` |
| `401` | En-tête `Authorization` absent, mal formé, ou token différent (accompagné de `WWW-Authenticate: Bearer`) | `{"error":"A valid Bearer token is required."}` |
| `429` | Budget d'appels Overkiz épuisé (accompagné de `Retry-After`) | `{"error":"The water-heater API budget is exhausted; try again later."}` |
| `500` | Échec amont non intercepté (Overkiz non-2xx, appareil indisponible, commande non supportée) | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : `validUntil` est explicitement `null` ici, ne pas le confondre avec une valeur absente. Réponse `202` comme à l'activation ; confirmer l'état réel via `GET /api/thermor`.

## Images de fond

### `GET /api/background` — image de fond du jour

Renvoie **un flux binaire JPEG** (et non du JSON) : une image tirée au hasard dans le répertoire `BACKGROUND_PATH`, stable pendant toute la journée. La sélection n'est refaite que si la valeur `day_image` stockée n'a pas la date du jour ou n'est pas une chaîne exploitable.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : corps binaire, aucun JSON.

```http
HTTP/1.1 200 OK
Content-Type: image/jpeg
Content-Disposition: inline; filename=image.jpg
Content-Length: 428193
Last-Modified: Tue, 14 Jul 2026 06:00:12 GMT
Accept-Ranges: bytes
Cache-Control: public
```

| En-tête | Type | Description |
|---|---|---|
| `Content-Type` | string | Type MIME déduit du fichier ; `image/jpeg` pour les `.jpg` du répertoire (seule extension retenue par la sélection), `application/octet-stream` si la détection échoue. |
| `Content-Disposition` | string | Toujours `inline; filename=image.jpg` : le nom réel du fichier n'est pas exposé. |
| `Content-Length` | int | Taille du fichier en octets. |
| `Last-Modified` | string | Date HTTP de modification du fichier sur disque, pas la date de sélection. |
| `Cache-Control` | string | `public` sans `max-age` : aucun cache explicite n'est posé par le contrôleur. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |
| `404` | `BACKGROUND_PATH` n'est pas un répertoire, ou ne contient aucun fichier `.jpg` (message `No background images are configured.`), ce qui empêche aussi la sélection du jour de s'enregistrer | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : endpoint à traiter comme une ressource image (Coil/Glide), pas comme une réponse JSON ; il exige le cookie de session, donc le chargeur d'images doit partager le `OkHttpClient` et son cookie jar. Aucune taille maximale n'est appliquée côté backend : ne pas supposer une limite, et redimensionner côté client. Le contenu change au plus une fois par jour (changement de date serveur) : mettre en cache localement sur la journée.

### `GET /api/slideshow/image` — image aléatoire du diaporama

Renvoie **un flux binaire** (JPEG, PNG, WebP ou GIF) récupéré auprès du service distant `SLIDESHOW_IMAGE_URL` (défaut `https://dendrijver.duckdns.org/random-image/random`, jeton `BACKGROUND_TOKEN` en paramètre de requête si configuré), mis en cache 24 h côté serveur.

**Auth** : session seule.

**Paramètres** : aucun paramètre exploité ; le `?d=YYYYMMDD` utilisé par la page HTML est ignoré par le contrôleur.

**Réponse `200`** : corps binaire, aucun JSON.

```http
HTTP/1.1 200 OK
Content-Type: image/webp
Cache-Control: private, max-age=86400
```

| En-tête | Type | Description |
|---|---|---|
| `Content-Type` | string | Type MIME renvoyé par le service distant, minuscule et sans paramètres ; une des valeurs `image/jpeg`, `image/png`, `image/webp`, `image/gif`. |
| `Cache-Control` | string | `private, max-age=86400` (explicite dans le contrôleur) : l'image est réutilisable 24 h par le client. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |
| `404` | Image indisponible : `SLIDESHOW_IMAGE_URL` vide, service injoignable (timeout 15 s), statut non-2xx, type MIME hors des quatre autorisés, corps vide ou > 10 Mio (message `No slideshow image is available.`) | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : l'échec amont n'est jamais mis en cache côté serveur — un `404` peut donc disparaître à l'appel suivant, retenter une fois sans invalider la session. Le corps peut atteindre 10 Mio : prévoir un décodage borné (`BitmapFactory` en sous-échantillonnage) et un `readTimeout` > 15 s. `max-age=86400` évite de solliciter le backend plus d'une fois par jour sur le même appareil ; l'URL ne porte aucun paramètre de version, donc ajouter son propre `?d=YYYYMMDD` si un rafraîchissement quotidien est souhaité.

### `GET /api/tablet-background/image` — fond personnalisé de la tablette

Renvoie soit le fond **image** stocké (clé `tablet_background`, image encodée base64 en base), soit une **redirection** vers l'URL externe configurée pour ce même fond.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** (fond téléversé) : corps binaire, aucun JSON.

```http
HTTP/1.1 200 OK
Content-Type: image/png
Cache-Control: no-store
```

| En-tête | Type | Description |
|---|---|---|
| `Content-Type` | string | Type MIME enregistré à l'envoi : `image/jpeg`, `image/png`, `image/webp` ou `image/gif`. |
| `Cache-Control` | string | `no-store` (explicite) : à recharger à chaque affichage. |

**Réponse `302`** (fond défini par URL) : aucun corps, en-tête `Location: <url>` (URL absolue `http`/`https` enregistrée telle quelle). Aucun autre en-tête de contenu n'est posé.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |
| `404` | Aucun fond exploitable : clé `tablet_background` absente, `null` (fond effacé), ou valeur invalide (type inconnu, MIME hors liste, base64 illisible, URL non absolue) — message `No tablet background is configured.` | Corps d'erreur Symfony (HTML/pas de JSON applicatif) |

**Notes Android** : trois issues distinctes à gérer — `200` binaire, `302` vers une URL externe (laisser suivre les redirections, la cible n'exige pas le cookie de session), `404` quand rien n'est configuré (cas nominal d'un fond non personnalisé, ne pas le journaliser comme une erreur). Le corps d'un fond téléversé est borné à 5 Mio à l'enregistrement. Aucun endpoint JSON ne permet de modifier ce fond : `POST /tablet-background` est un formulaire HTML (Twig, `_csrf_token`) qui redirige vers la page de réglages.

## Recettes

### `GET /api/recipes` — liste complète des recettes

Renvoie toutes les recettes de la base, sérialisées avec le groupe `recipe:list` (`RecipeController::getRecipes()` → `RecipeRepository::findAll()`).

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : tableau JSON (jamais un objet), un élément par recette, sans pagination ni tri explicite — `findAll()` laisse l'ordre au moteur, en pratique l'ordre de la clé primaire.

```json
[
  {
    "id": 7,
    "name": "Tarte aux pommes",
    "description": "Pâte sablée, pommes, cannelle.",
    "duration": null,
    "preparationDuration": null,
    "cookingDuration": null,
    "difficulty": null
  },
  {
    "id": 6,
    "name": "Soupe de courge",
    "description": "Courge butternut, crème, muscade.",
    "duration": null,
    "preparationDuration": null,
    "cookingDuration": null,
    "difficulty": null
  }
]
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Clé primaire. |
| `name` | string | Nom de la recette (colonne `VARCHAR(255)`, non nulle). |
| `description` | string | Texte libre (colonne `TEXT`, non nulle). |
| `duration` | int\|null | Durée globale. `null` en pratique : aucun endpoint d'écriture ne renseigne ce champ. |
| `preparationDuration` | int\|null | Durée de préparation, même remarque que `duration`. |
| `cookingDuration` | int\|null | Durée de cuisson, même remarque. |
| `difficulty` | int\|null | Difficulté, même remarque. |

Les relations `recipeIngredients`, `recipeSteps` et `tags` ne sont **pas** incluses dans ce groupe, et le champ `slug` n'appartient à aucun groupe : il n'apparaît jamais dans les réponses JSON. L'entité `Recipe` ne comporte **aucun champ date** (pas de `createdAt`/`updatedAt`) : ne pas attendre d'horodatage.

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : réponse non paginée et non bornée — prévoir un `List<Recipe>` et un tri côté client si besoin (`name`, `id`). Les quatre champs numériques sont nullables : `Int?` Kotlin, jamais `Int`. Aucun horodatage n'existe dans le modèle, donc pas de tri « plus récent » possible autrement que par `id` décroissant.

### `GET /api/recipes/latest` — dix dernières recettes

Renvoie au maximum **10** recettes, triées par `id` décroissant (`RecipeRepository::findBy([], ['id' => 'DESC'], 10)`), sérialisées avec le groupe `recipe:list` — donc strictement la même forme que `GET /api/recipes`.

**Auth** : session seule.

**Paramètres** : aucun (la limite de 10 est codée en dur).

**Réponse `200`** : tableau JSON de 0 à 10 éléments, forme identique à `GET /api/recipes`.

```json
[
  {
    "id": 7,
    "name": "Tarte aux pommes",
    "description": "Pâte sablée, pommes, cannelle.",
    "duration": null,
    "preparationDuration": null,
    "cookingDuration": null,
    "difficulty": null
  }
]
```

| Champ | Type | Description |
|---|---|---|
| `[]` | array | Champs `id`, `name`, `description`, `duration`, `preparationDuration`, `cookingDuration`, `difficulty` — voir le tableau de `GET /api/recipes`. |

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : la notion de « dernière » repose uniquement sur `id` (valeur auto-incrémentée), pas sur une date de création. Un tableau vide `[]` est la réponse normale quand la base ne contient aucune recette.

### `GET /api/recipe/{id}` — détail d'une recette

Renvoie une recette complète, sérialisée avec le groupe `recipe:detail` (ingrédients, étapes et tags imbriqués). L'entité est résolue automatiquement par le résolveur `EntityValueResolver` de Doctrine à partir du paramètre de route.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la recette. |

**Réponse `200`** : objet unique. Les trois collections sont toujours présentes : tableau vide `[]` si la relation est vide, `null` seulement pour `unit` et pour les champs texte nullables.

```json
{
  "id": 7,
  "name": "Tarte aux pommes",
  "description": "Pâte sablée, pommes, cannelle.",
  "duration": null,
  "preparationDuration": null,
  "cookingDuration": null,
  "difficulty": null,
  "recipeIngredients": [
    {
      "id": 21,
      "quantity": 4,
      "unit": {
        "id": 2,
        "name": "Pièce",
        "code": "pc"
      },
      "ingredient": {
        "id": 12,
        "name": "Pomme",
        "description": "Fruit du pommier, variété Golden.",
        "picture": null,
        "emoji": "🍎"
      }
    },
    {
      "id": 22,
      "quantity": 2,
      "unit": {
        "id": 5,
        "name": "Cuillère à soupe",
        "code": "tbsp"
      },
      "ingredient": {
        "id": 34,
        "name": "Beurre demi-sel",
        "description": null,
        "picture": null,
        "emoji": "🧈"
      }
    }
  ],
  "recipeSteps": [
    {
      "id": 31,
      "description": "Éplucher et couper les pommes en lamelles.",
      "picture": null,
      "position": 0,
      "preparationDuration": null,
      "cookingDuration": null,
      "recipeIngredients": [
        {
          "id": 21,
          "quantity": 4,
          "unit": {
            "id": 2,
            "name": "Pièce",
            "code": "pc"
          },
          "ingredient": {
            "id": 12,
            "name": "Pomme",
            "description": "Fruit du pommier, variété Golden.",
            "picture": null,
            "emoji": "🍎"
          }
        }
      ]
    },
    {
      "id": 32,
      "description": "Beurrer le moule puis foncer la pâte.",
      "picture": null,
      "position": 1,
      "preparationDuration": null,
      "cookingDuration": null,
      "recipeIngredients": []
    }
  ],
  "tags": [
    {
      "id": 3,
      "code": "Dessert"
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Clé primaire. |
| `name` | string | Nom de la recette. |
| `description` | string | Texte libre. |
| `duration` | int\|null | Durée globale ; `null` en pratique. |
| `preparationDuration` | int\|null | Préparation ; `null` en pratique. |
| `cookingDuration` | int\|null | Cuisson ; `null` en pratique. |
| `difficulty` | int\|null | Difficulté ; `null` en pratique. |
| `recipeIngredients` | array | Ingrédients de la recette (`RecipeIngredient`), `[]` si aucun. |
| `recipeIngredients[].id` | int | Clé primaire de la ligne ingrédient. |
| `recipeIngredients[].quantity` | int | Quantité (entier, colonne non nulle). **Valeur calculée à la création** : `1` si la requête de création n'a pas fourni `quantity`. |
| `recipeIngredients[].unit` | object\|null | Unité (`Unit`), `null` possible (colonne `unit_id` nullable). |
| `recipeIngredients[].unit.id` | int | Clé primaire de l'unité. |
| `recipeIngredients[].unit.name` | string | Libellé de l'unité, **capitalisé par `Unit::getName()`** (`ucfirst`). |
| `recipeIngredients[].unit.code` | string | Code court (32 car. max), p. ex. `pc`, `tbsp`, `g`. |
| `recipeIngredients[].ingredient` | object | Ingrédient (`Ingredient`), non nul (colonne `ingredient_id` non nullable). |
| `recipeIngredients[].ingredient.id` | int | Clé primaire de l'ingrédient. |
| `recipeIngredients[].ingredient.name` | string | Nom, **capitalisé par `Ingredient::getName()`** (`ucfirst`). |
| `recipeIngredients[].ingredient.description` | string\|null | Description libre, `null` possible. |
| `recipeIngredients[].ingredient.picture` | string\|null | Chemin d'image (255 car. max), `null` en pratique. |
| `recipeIngredients[].ingredient.emoji` | string\|null | Emoji (16 car. max), `null` possible. |
| `recipeSteps` | array | Étapes (`RecipeStep`), `[]` si aucune. |
| `recipeSteps[].id` | int | Clé primaire de l'étape. |
| `recipeSteps[].description` | string | Texte de l'étape (colonne `TEXT` non nulle). |
| `recipeSteps[].picture` | string\|null | Chemin d'image (255 car. max), `null` en pratique. |
| `recipeSteps[].position` | int | Position de l'étape, **valeur dérivée** : indice (0-based) de l'étape dans le tableau `recipeSteps` de la requête de création. |
| `recipeSteps[].preparationDuration` | int\|null | `null` en pratique (jamais renseigné par l'API). |
| `recipeSteps[].cookingDuration` | int\|null | `null` en pratique (jamais renseigné par l'API). |
| `recipeSteps[].recipeIngredients` | array | Ingrédients rattachés à l'étape (même objet `RecipeIngredient` qu'au niveau recette), `[]` si aucun. |
| `tags` | array | Tags (`Tag`), `[]` si aucun. |
| `tags[].id` | int | Clé primaire du tag. |
| `tags[].code` | string | Libellé du tag, **capitalisé par `Tag::getCode()`** (`ucfirst`). |

Le `slug` de la recette, de l'ingrédient et du tag n'est jamais sérialisé (`recipe:detail` ne le couvre pas). Aucun champ date n'existe.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `404` | `id` ne correspond à aucune recette | Problem+JSON Symfony : `{"type":"https://tools.ietf.org/html/rfc2616#section-10","title":"An error occurred","status":404,"detail":"Not Found"}` (`detail` contient le message du résolveur `"App\\Entity\\Recipe" object not found by "Symfony\\Bridge\\Doctrine\\ArgumentResolver\\EntityValueResolver".` en environnement `dev`) |
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : `unit` est nullable (`Unit?`) alors que `ingredient` est toujours présent. Les collections sont des tableaux, jamais `null` : utiliser `emptyList()` comme valeur par défaut. `position` n'est pas un ordinal recalculé côté serveur après édition : il reflète l'ordre d'envoi à la création, trier sur ce champ pour l'affichage. Tous les champs `*Duration` de l'étape et de la recette sont `Int?`.

### `POST /api/recipes` — création d'une recette

Crée une recette, ses ingrédients (existants ou nouveaux), ses étapes et ses tags en une seule transaction (`RecipeController::createRecipe()`). Le corps est mappé sur `App\Model\RecipeDto` via `#[MapRequestPayload]`.

**Auth** : session + X-CSRF-Token + ROLE_ADMIN (jeton CSRF imposé par l'attribut de classe `#[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', methods: ['POST', 'DELETE'], tokenSource: SOURCE_HEADER)]` de `RecipeController` : il porte sur **toutes** les méthodes POST et DELETE du contrôleur, jamais sur les GET ; le contrôle CSRF s'exécute avant le contrôle de rôle).

**Paramètres** (corps JSON, `Content-Type: application/json`) :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | corps | string\|null | non | Doit être `null` ou absent. Une chaîne, même vide (`""`), renvoie `400` « La recette existe déjà » ; une valeur numérique échoue au mapping (`422`, le type attendu est `string`). |
| `name` | corps | string | oui | Nom ; slugifié (`SluggerInterface::slug()`) pour le contrôle d'unicité et stocké dans `slug`. |
| `description` | corps | string | oui | Texte libre (colonne non nulle). Chaîne vide acceptée. |
| `recipeIngredients` | corps | array | oui | Tableau d'objets ingrédient ; `[]` accepté. |
| `recipeSteps` | corps | array | oui | Tableau d'objets étape ; `[]` accepté. |
| `tags` | corps | array | oui | Tableau d'objets `{"id": int}` ; `[]` accepté, les identifiants inconnus sont silencieusement ignorés. |

Chaque élément de `recipeIngredients` :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `ingredient.id` | corps | int | non | Ingrédient existant, réutilisé tel quel (aucune vérification d'existence : un `id` inconnu mène à un `500`). |
| `ingredient.name` | corps | string | oui si `ingredient.id` absent | Ingrédient créé ou retrouvé par slug (voir la note de résolution ci-dessous). |
| `ingredient.emoji` | corps | string\|null | non | Emoji (16 car. max) utilisé seulement si l'ingrédient est créé. |
| `unit.id` | corps | int | non | Unité existante, réutilisée telle quelle (idem : `id` inconnu → `500`). |
| `unit.name` | corps | string | oui si `unit.id` absent | Unité créée ou retrouvée par slug. |
| `unit.code` | corps | string | non (mais voir note) | Code court (32 car. max) utilisé seulement si l'unité est créée ; la colonne est `NOT NULL` en base, donc un code `null` provoque un `500`. |
| `quantity` | corps | int | non | Quantité ; **`1` si le champ est absent** (`$recipeIngredient['quantity'] ?? 1`). Le contenu des objets de `recipeIngredients` n'est pas validé par le mapping (le DTO déclare `array`) : une valeur non numérique provoque un `500`. |

Chaque élément de `recipeSteps` :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `description` | corps | string | non | Texte de l'étape ; `""` si absent. |
| `recipeIngredients` | corps | array<int> | non | Indices (0-based) dans le tableau `recipeIngredients` de la même requête. Un indice hors bornes provoque un `500`. |
| `position` | corps | — | — | **Non accepté** : la position est dérivée de l'indice de l'étape dans le tableau (0, 1, 2…). |

Exemple minimal complet :

```json
{
  "id": null,
  "name": "Tarte aux pommes",
  "description": "Pâte sablée, pommes, cannelle.",
  "tags": [{ "id": 3 }],
  "recipeIngredients": [
    { "ingredient": { "id": 12 }, "unit": { "id": 2 }, "quantity": 4 },
    {
      "ingredient": { "name": "Beurre demi-sel", "emoji": "🧈" },
      "unit": { "name": "Cuillère à soupe", "code": "tbsp" },
      "quantity": 2
    }
  ],
  "recipeSteps": [
    { "description": "Éplucher et couper les pommes en lamelles.", "recipeIngredients": [0] },
    { "description": "Beurrer le moule puis foncer la pâte.", "recipeIngredients": [1] }
  ]
}
```

**Réponse `200`** : objet unique, sans identifiant de la recette créée.

```json
{ "success": true }
```

| Champ | Type | Description |
|---|---|---|
| `success` | bool | `true` dès que la transaction est validée. |

Résolution des ingrédients et unités non fournis par `id` (`initIngredient()` / `initUnit()`) : recherche par slug exact, puis recherche `LIKE %slug%` (`getAutocompleteResults()`), réutilisée **si et seulement si** elle renvoie exactement un résultat ; sinon création d'une nouvelle ligne (`Ingredient` avec `name`/`slug`/`emoji`, `Unit` avec `name`/`slug`/`code`). Le nom fourni est donc translittéré et mis en minuscules avec des tirets avant comparaison.

Aucune contrainte `#[Assert]` n'est déclarée sur `RecipeDto` (ni `auto_mapping` dans `config/packages/validator.yaml`) : le `422` ne provient que du mapping/désérialisation, pas d'une validation métier.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `400` | `id` non `null` dans le corps, ou une recette possède déjà le même slug | `{"success":false,"message":"La recette existe déjà"}` |
| `400` | Corps JSON mal formé (non décodable) | Problem+JSON Symfony : `detail` = `Request payload contains invalid "json" data.` en `dev`, `Bad Request` en production |
| `403` | `X-CSRF-Token` absent ou invalide (session valide), ou utilisateur authentifié sans `ROLE_ADMIN` | Problem+JSON Symfony `403` : `{"type":"https://tools.ietf.org/html/rfc2616#section-10","title":"An error occurred","status":403,"detail":"Forbidden"}` (`detail` vaut le message réel en environnement `dev` : `Invalid CSRF token.` ou `Access Denied. The user doesn't have ROLE_ADMIN.`) |
| `415` | `Content-Type` absent ou hors `json`/`form`/`xml` | Problem+JSON Symfony `415`, `detail` = `Unsupported format.` en `dev` |
| `422` | Corps ne correspondant pas au DTO : propriété obligatoire absente ou type incorrect | Problem+JSON `422` avec `violations` (voir l'exemple ci-dessous) |
| `500` | Toute autre erreur, dont : `ingredient.name` / `unit.name` manquant sur un objet à créer (`InvalidArgumentException('Ingredient name is null')`, `'Unit name is null'`), `ingredient.id` ou `unit.id` inexistant, indice d'étape hors bornes, `unit.code` absent pour une unité créée | `{"success":false,"message":"Erreur interne. Veuillez ré-essayer plus tard."}` — en environnement `dev` s'y ajoutent `debug` (message technique) et `trace` (tableau de lignes) |
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

Exemple de corps `422` pour un `name` absent (format Problem+JSON de Symfony ; `hint` nomme la propriété manquante) :

```json
{
  "type": "https://symfony.com/errors/validation",
  "title": "Validation Failed",
  "status": 422,
  "detail": "name: This value should be of type string.",
  "violations": [
    {
      "propertyPath": "name",
      "title": "This value should be of type string.",
      "template": "This value should be of type {{ type }}.",
      "parameters": {
        "{{ type }}": "string",
        "hint": "Failed to create object because the class misses the \"name\" property."
      }
    }
  ]
}
```

**Notes Android** : `Content-Type: application/json` et en-tête `X-CSRF-Token` (valeur `csrfToken` de `GET /api/session`) obligatoires ; le statut de succès est `200`, pas `201`, et **l'identifiant créé n'est pas renvoyé** — recharger via `GET /api/recipes/autocomplete?term=...` ou `GET /api/recipes/latest`. Les clés JSON inconnues (dont `duration`, `cookingDuration`, `preparationDuration`, `difficulty`, et tout champ de type four/thermostat/portions qui n'existe ni dans le DTO ni dans l'entité `Recipe`) sont ignorées sans erreur : inutile de les envoyer. `recipeSteps[].recipeIngredients` contient des **indices** d'ingrédients, pas des identifiants de lignes. `quantity` omis vaut `1` ; `unit` et `ingredient` doivent être présents sous forme d'objet, une clé absente produit un `500` (et non un `422`). Le tri des étapes à l'affichage se fait sur `position`. En `dev`, le corps du `500` contient `debug` et `trace` : ne pas les afficher en production.

### `DELETE /api/recipe/{id}` — suppression d'une recette

Supprime la recette ; les lignes `recipe_ingredient` et `recipe_step` suivent par cascade Doctrine (`cascade: ['persist','remove']`, `orphanRemoval` sur les étapes) et les tables de liaison `recipe_tag` / `recipe_step_ingredient` sont supprimées par les contraintes `ON DELETE CASCADE` de la base.

**Auth** : session + X-CSRF-Token + ROLE_ADMIN (jeton CSRF imposé par l'attribut de classe `#[IsCsrfTokenValid(... methods: ['POST', 'DELETE'] ...)]` de `RecipeController`, donc valable pour ce DELETE ; contrôle exécuté avant `#[IsGranted('ROLE_ADMIN')]`).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la recette à supprimer. |
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF d'identifiant `api`. |

**Réponse `200`** : objet unique, aucun corps de recette renvoyé.

```json
{ "success": true }
```

| Champ | Type | Description |
|---|---|---|
| `success` | bool | Toujours `true` après le `flush()`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `403` | `X-CSRF-Token` absent ou invalide, ou utilisateur authentifié sans `ROLE_ADMIN` | Problem+JSON Symfony `403` : `{"type":"https://tools.ietf.org/html/rfc2616#section-10","title":"An error occurred","status":403,"detail":"Forbidden"}` (`detail` vaut le message réel en environnement `dev` : `Invalid CSRF token.` ou `Access Denied. The user doesn't have ROLE_ADMIN.`) |
| `404` | `id` inconnu | Problem+JSON Symfony `404` (`detail` = `Not Found` en production, message du résolveur d'entité en `dev`) |
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : requête sans corps ; en-tête `X-CSRF-Token` obligatoire malgré la méthode `DELETE`. Réponse `200` avec `{"success":true}`, pas `204`.

### `GET /api/recipes/autocomplete` — recherche de recettes

Recherche les recettes dont le `slug` contient le terme fourni (`RecipeRepository::getAutocompleteResults()`, `WHERE r.slug LIKE '%<slug>%'`), sérialisées avec le groupe `recipe:list`.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `term` | query | string | oui en pratique | Terme **slugifié avant requête** (`SluggerInterface::slug()` : translittération, minuscules, espaces → `-`). Aucun seuil minimal de longueur. Une valeur vide (`?term=`) donne le slug `""`, donc `LIKE '%%'` : **toutes les recettes** sont renvoyées. Paramètre totalement absent : `slug(null)` déclenche un `TypeError`, donc une réponse `500`. |

Aucune limite de résultats n'est appliquée (`getAutocompleteResults()` n'appelle ni `setMaxResults()` ni `orderBy()`).

**Réponse `200`** : tableau JSON de forme identique à `GET /api/recipes`.

```json
[
  {
    "id": 7,
    "name": "Tarte aux pommes",
    "description": "Pâte sablée, pommes, cannelle.",
    "duration": null,
    "preparationDuration": null,
    "cookingDuration": null,
    "difficulty": null
  }
]
```

| Champ | Type | Description |
|---|---|---|
| `[]` | array | Champs `id`, `name`, `description`, `duration`, `preparationDuration`, `cookingDuration`, `difficulty` — voir `GET /api/recipes`. Tableau vide si aucune recette ne correspond. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `500` | Paramètre `term` absent (`slug(null)`) | Problem+JSON Symfony `500` (`detail` = `Internal Server Error` en production, message du `TypeError` en `dev`) |

**Notes Android** : toujours envoyer `term`, même vide, pour éviter le `500`. Le terme est slugifié avant la requête et comparé en `LIKE '%…%'` au `slug` des recettes (minuscules, sans accents, mots séparés par des tirets), et non au nom affiché : « Tarte Aux Pommes » comme « tarte aux pommes » donnent le même résultat, mais la correspondance reste une sous-chaîne du slug, donc tributaire des tirets (« tarte pomme » cherche `tarte-pomme`). Résultat non borné et non trié : filtrer et tronquer côté client.

## Ingrédients

### `GET /api/ingredients` — catalogue des ingrédients

Renvoie les ingrédients sérialisés avec le groupe `list` (`IngredientsController::getIngredients()`), en totalité ou par page de 20 selon le paramètre `page`, avec les compteurs dans des en-têtes `X-*`.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `page` | query | int | non | `0` ou absent (`InputBag::getInt()` par défaut) : **tous** les ingrédients, tri non explicite. `1`, `2`, … : pages de `IngredientsController::PER_PAGE = 20` éléments, triées par `id` croissant. |

En-têtes de pagination (`X-Count` est posé dans tous les cas ; les deux autres seulement quand `page` vaut au moins `1`) :

| En-tête | Description |
|---|---|
| `X-Count` | Nombre total d'ingrédients : `count($out)` avec `page = 0`, `$ingredientRepository->count()` sinon. |
| `X-Next-Page` | Numéro de la page suivante, présent seulement si `(page - 1) * 20 + 20 < X-Count`. |
| `X-Previous-Page` | Numéro de la page précédente, présent seulement si le décalage courant est supérieur à `0`. |

**Réponse `200`** : tableau JSON.

```json
[
  { "id": 12, "name": "Pomme", "picture": null, "slug": "pomme", "emoji": "🍎" },
  { "id": 13, "name": "Beurre demi-sel", "picture": null, "slug": "beurre-demi-sel", "emoji": "🧈" },
  { "id": 14, "name": "Farine", "picture": null, "slug": "farine", "emoji": null }
]
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Clé primaire. |
| `name` | string | Nom, **capitalisé par `Ingredient::getName()`** (`ucfirst`), 255 car. max. |
| `picture` | string\|null | Chemin d'image (255 car. max), `null` en pratique. |
| `slug` | string | Slug du nom, 255 car. max. Présent ici, absent des ingrédients imbriqués dans une recette. |
| `emoji` | string\|null | Emoji, 16 car. max, `null` possible. |

`description` n'appartient pas au groupe `list` : elle **n'est jamais renvoyée** par cet endpoint (seulement dans le détail d'une recette).

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : paramètre nommé `page` et numérotation à partir de `1` (la valeur `0` signifie « tout », pas « première page »). La pagination n'est pas dans le corps mais dans les en-têtes `X-Count` / `X-Next-Page` / `X-Previous-Page` : les lire via `Response.headers()`. Sans `page`, la réponse n'est pas bornée. Le champ `description` est absent : récupérer le détail d'une recette pour l'obtenir.

### `GET /api/ingredients/autocomplete` — recherche d'ingrédients

Recherche les ingrédients dont le `slug` contient le terme slugifié (`IngredientRepository::getAutocompleteResults()`, `LIKE '%<slug>%'`), sérialisés avec le groupe `list`.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `term` | query | string | non | Terme slugifié avant requête. Absent ou vide : renvoie immédiatement `[]` (`if (!$term) return new JsonResponse([])`). Aucun seuil minimal de longueur. |

Aucune limite de résultats ni tri explicite.

**Réponse `200`** : tableau JSON de forme identique à `GET /api/ingredients` (encodé en `JSON_UNESCAPED_UNICODE`, donc emojis et accents non échappés).

```json
[
  { "id": 12, "name": "Pomme", "picture": null, "slug": "pomme", "emoji": "🍎" }
]
```

| Champ | Type | Description |
|---|---|---|
| `[]` | array | Champs `id`, `name`, `picture`, `slug`, `emoji` — voir `GET /api/ingredients`. Tableau vide si `term` est absent/vide ou si aucun slug ne correspond. |

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses (un `term` absent renvoie `[]`, jamais une erreur).

**Notes Android** : désérialiser directement en `List<Ingredient>` ; jamais `null`, toujours un tableau. La comparaison porte sur le `slug` (sous-chaîne, sans accents, en minuscules) : envoyer de préférence le texte brut, le serveur le slugifie. Résultat non borné.

### `PUT /api/ingredients/{id}` — mise à jour d'un ingrédient

Réécrit `name`, `slug` (recalculé), `description` et `emoji` de l'ingrédient (`IngredientsController::editIngredient()`). Aucune validation : les valeurs absentes sont remplacées par la chaîne vide.

**Auth** : session + X-CSRF-Token + ROLE_ADMIN (jeton CSRF imposé par l'attribut de classe `#[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token', methods: ['PUT'], tokenSource: SOURCE_HEADER)]` de `IngredientsController` : il porte sur **toutes** les méthodes PUT du contrôleur, jamais sur les GET).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de l'ingrédient. |
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF d'identifiant `api`. |
| `name` | corps (form ou multipart) | string | non en théorie, oui en pratique | Lu via `$request->request->getString('name')` : absent ⇒ `""`. Un corps JSON est **ignoré** (le sac `$request->request` est vide), les trois valeurs deviennent alors `""`. |
| `description` | corps (form ou multipart) | string | non | Absent ⇒ `""` (la description existante est écrasée). |
| `emoji` | corps (form ou multipart) | string | non | Absent ⇒ `""` (chaîne vide en base, jamais `null`). |

**Réponse `200`** : objet unique, l'entité mise à jour n'est pas renvoyée.

```json
{ "success": true }
```

| Champ | Type | Description |
|---|---|---|
| `success` | bool | Toujours `true` après le `flush()`. |

Le `slug` est **recalculé** à chaque appel depuis `name` (`SluggerInterface::slug()`), il n'est pas fourni par le client. Les longueurs maximales en base sont 255 pour `name`/`description` (`TEXT`) et 16 pour `emoji`.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `403` | `X-CSRF-Token` absent ou invalide, ou utilisateur authentifié sans `ROLE_ADMIN` | Problem+JSON Symfony `403` : `{"type":"https://tools.ietf.org/html/rfc2616#section-10","title":"An error occurred","status":403,"detail":"Forbidden"}` (`detail` vaut le message réel en environnement `dev` : `Invalid CSRF token.` ou `Access Denied. The user doesn't have ROLE_ADMIN.`) |
| `404` | `id` inconnu | Problem+JSON Symfony `404` (`detail` = `Not Found` en production) |
| `401` | Session absente ou expirée | `{"error":"Authentication required."}` |

**Notes Android** : envoyer un corps `application/x-www-form-urlencoded` (ou `multipart/form-data`) et non du JSON — avec Retrofit, utiliser `@FormUrlEncoded` + `@Field`, pas `@Body`. Le contrôle CSRF est porté par l'attribut de classe et s'applique donc à ce `PUT` (en-tête `X-CSRF-Token` obligatoire). Toujours envoyer les trois champs : un champ omis est enregistré comme `""`, ce qui efface la valeur précédente. Aucun `400` de validation n'est produit par le contrôleur.

## Tags

### `GET /api/tags` — catalogue des tags

Renvoie tous les tags (`TagRepository::findAll()`), normalisés **sans groupe** : tous les attributs de l'entité sont donc sérialisés.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : tableau JSON, un objet par tag (aucune pagination, aucun tri explicite).

```json
[
  { "id": 3, "code": "Dessert", "slug": "dessert" },
  { "id": 4, "code": "Entrée", "slug": "entree" },
  { "id": 5, "code": "Végétarien", "slug": "vegetarien" }
]
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Clé primaire. |
| `code` | string | Libellé du tag, **capitalisé par `Tag::getCode()`** (`ucfirst`), 255 car. max. |
| `slug` | string | Slug du libellé, 255 car. max. Présent ici, absent des tags imbriqués dans une recette. |

L'entité `Tag` ne comporte que ces trois champs : aucune relation, aucune date.

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : la route n'est pas restreinte à une méthode (`#[Route('/api/tags')]` sans `methods`), mais le contrôleur ne contient qu'une méthode de lecture : aucun endpoint d'écriture de tag n'existe, n'utiliser que les `id` existants dans `POST /api/recipes`. Réponse non paginée : renvoyer une `List<Tag>` et trier côté client si nécessaire.

## Unités

### `GET /api/units` — catalogue des unités

Renvoie toutes les unités (`UnitRepository::findAll()`) sérialisées avec le groupe `list`.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse `200`** : tableau JSON, aucune pagination.

```json
[
  { "id": 2, "name": "Pièce", "code": "pc", "slug": "piece" },
  { "id": 5, "name": "Cuillère à soupe", "code": "tbsp", "slug": "cuillere-a-soupe" },
  { "id": 8, "name": "Gramme", "code": "g", "slug": "gramme" }
]
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Clé primaire. |
| `name` | string | Libellé, **capitalisé par `Unit::getName()`** (`ucfirst`), 255 car. max. |
| `code` | string | Code court, 32 car. max, non nul en base. |
| `slug` | string | Slug du libellé, 64 car. max. |

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : `code` est la forme courte à afficher à côté d'une quantité (32 car. max) ; il n'est pas déclaré unique en base (simple index `idx_unit_code`). Réponse non paginée, tri non garanti.

### `GET /api/units/autocomplete` — recherche d'unités

Recherche les unités dont le `slug` **ou** le `code` contient le terme slugifié (`UnitRepository::getAutocompleteResults()`, `u.slug LIKE '%<slug>%' OR u.code LIKE '%<slug>%'`), normalisées **sans groupe** (donc tous les attributs).

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `term` | query | string | non | Terme slugifié avant requête. Absent ou vide : renvoie `[]`. Aucun seuil minimal de longueur. |

Aucune limite de résultats ni tri explicite.

**Réponse `200`** : tableau JSON. Comme `GET /api/units` sérialise déjà les quatre attributs, la forme est identique.

```json
[
  { "id": 8, "name": "Gramme", "code": "g", "slug": "gramme" }
]
```

| Champ | Type | Description |
|---|---|---|
| `[]` | array | Champs `id`, `name`, `code`, `slug` — voir `GET /api/units`. Tableau vide si `term` est absent/vide ou si aucun slug/code ne correspond. |

**Erreurs** : aucun code d'erreur propre à cet endpoint en dehors des `401`/`403` transverses.

**Notes Android** : la recherche porte sur `slug` **ou** `code`, donc `?term=g` peut renvoyer « Gramme » (toutes les unités dont le slug ou le code contient `g`). Le terme est slugifié en minuscules avant la requête, mais la comparaison `LIKE` suit la collation de la table (`utf8_unicode_ci`, insensible à la casse) : un code stocké en majuscules reste trouvé. Réponse toujours un tableau, jamais `null`.

## Notifications push

### `GET /api/push/sources` — catalogue des sources de notification

Renvoie la map complète des sources déclarées par `NotificationSources::definitions()` : identifiants, libellés, unités, opérateurs de comparaison autorisés, fraîcheur maximale tolérée et paramètres éventuels.

**Auth** : session + ROLE_ADMIN (attribut `#[IsGranted('ROLE_ADMIN')]` posé **au niveau de la classe** `NotificationRuleController`, donc la lecture elle-même est réservée à l'administrateur).

**Paramètres** : aucun.

**Réponse** (`200`) : objet `sources` dont chaque clé est un identifiant de source. En-tête `Cache-Control: no-store` ajouté explicitement.

```json
{
  "sources": {
    "outdoor": {
      "label": "Température extérieure",
      "unit": "°C",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 1800
    },
    "room": {
      "label": "Température par pièce",
      "unit": "°C",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 300,
      "parameters": {
        "climate.salon": "Salon",
        "climate.chambre": "Chambre"
      }
    },
    "water_heater": {
      "label": "Température du chauffe-eau",
      "unit": "°C",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 900
    },
    "solar": {
      "label": "Production solaire",
      "unit": "W",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 300
    },
    "train_delay": {
      "label": "Retard du prochain train",
      "unit": "min",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 600
    },
    "train_cancelled": {
      "label": "Suppression du prochain train",
      "unit": null,
      "operators": ["eq"],
      "type": "boolean",
      "maxAgeSeconds": 600
    },
    "water_quality": {
      "label": "Score de qualité de l’eau",
      "unit": "/10",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 129600,
      "maxSampleAgeSeconds": 31622400
    },
    "waste": {
      "label": "Jours avant collecte",
      "unit": "jours",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": null,
      "parameters": {
        "household": "Ordures ménagères",
        "recycling": "Recyclage"
      }
    },
    "fuel": {
      "label": "Prix du carburant",
      "unit": "€/L",
      "operators": ["lt", "lte", "eq", "gte", "gt"],
      "maxAgeSeconds": 10800,
      "parameters": {
        "Gazole": "Gazole",
        "SP98": "SP98",
        "SP95E10": "SP95E10"
      }
    },
    "camera_motion": {
      "label": "Détection de mouvement",
      "unit": null,
      "operators": ["eq"],
      "type": "boolean",
      "maxAgeSeconds": 120,
      "parameters": {
        "Cam-Cuisine": "Cam-Cuisine"
      }
    }
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `sources` | object | Map `identifiant de source → définition`. Objet JSON, jamais un tableau ; l'ordre des clés suit la déclaration de `NotificationSources::definitions()`. |
| `sources.*.label` | string | Libellé français affichable tel quel. |
| `sources.*.unit` | string\|null | Unité de la valeur comparée ; `null` pour `train_cancelled` et `camera_motion`. |
| `sources.*.operators` | string[] | Opérateurs acceptés dans `condition.operator` : `lt` (<), `lte` (≤), `eq` (=), `gte` (≥), `gt` (>). `train_cancelled` n'accepte que `eq`. |
| `sources.*.maxAgeSeconds` | int\|null | Fraîcheur maximale de la mesure (`NotificationSources::read()` renvoie alors `reason: "stale"`). `null` pour `waste` : la date de collecte n'expire pas, seule la date de collecte calculée compte. |
| `sources.*.parameters` | object | Uniquement présent pour les sources paramétrées : `room`, `waste`, `fuel`, `camera_motion`. Map `valeur attendue dans condition.parameter → libellé`. Pour `camera_motion`, les clés sont les noms de caméra ayant déjà émis un événement (map vide `{}` tant qu'aucune n'a émis). |
| `sources.*.type` | string | Uniquement présent pour `train_cancelled` et `camera_motion` : `"boolean"` — `condition.threshold` doit alors être un booléen JSON. |
| `sources.*.maxSampleAgeSeconds` | int | Uniquement présent pour `water_quality` : 366 × 86400 = 31622400 s, âge maximal du plus ancien prélèvement. |

Catalogue exact des identifiants (aucun autre n'est accepté par `NotificationRuleManager::prepare()`) :

| Identifiant | Libellé | Unité | Paramètre requis | Opérateurs | Fraîcheur |
|---|---|---|---|---|---|
| `outdoor` | Température extérieure | °C | non | `lt`,`lte`,`eq`,`gte`,`gt` | 1800 s |
| `room` | Température par pièce | °C | oui (`entityId` de pièce du snapshot chauffage) | `lt`,`lte`,`eq`,`gte`,`gt` | 300 s |
| `water_heater` | Température du chauffe-eau | °C | non | `lt`,`lte`,`eq`,`gte`,`gt` | 900 s |
| `solar` | Production solaire | W | non | `lt`,`lte`,`eq`,`gte`,`gt` | 300 s |
| `train_delay` | Retard du prochain train | min | non | `lt`,`lte`,`eq`,`gte`,`gt` | 600 s |
| `train_cancelled` | Suppression du prochain train | — | non | `eq` seulement | 600 s |
| `water_quality` | Score de qualité de l’eau | /10 | non | `lt`,`lte`,`eq`,`gte`,`gt` | 129600 s |
| `waste` | Jours avant collecte | jours | oui (`household`,`recycling`) | `lt`,`lte`,`eq`,`gte`,`gt` | aucune |
| `fuel` | Prix du carburant | €/L | oui (`Gazole`,`SP98`,`SP95E10`) | `lt`,`lte`,`eq`,`gte`,`gt` | 10800 s |
| `camera_motion` | Détection de mouvement | — | oui (nom de caméra publié) | `eq` seulement | 120 s |

Notes de calcul (source du code, à ne pas réimplémenter de travers côté client) :

- `room` : la valeur comparée est `temperature` de la pièce dont `entityId` égale `condition.parameter`, dans le snapshot `KeyValueKey::Heating` (`NotificationSources::roomTemperature()`). Les `parameters` de `room` sont extraits à la volée du même snapshot : la liste est dynamique et peut être vide (objet `{}`) si le snapshot chauffage est absent.
- `solar` : la valeur est `production` si `available` n'est pas `false`, sinon la mesure est considérée indisponible.
- `water_quality` : la valeur est `score` uniquement si `sampleCount > 0`.
- `fuel` : les `parameters` sont les **noms** des cas de l'énumération `App\Enum\FuelType` (`Gazole`, `SP98`, `SP95E10`), pas leurs valeurs DOM (`B7`, `E5`, `E10`).
- `waste` : nombre de jours calendaires entre aujourd'hui (Europe/Paris) et la prochaine collecte, calculé en entier (`%a`).
- `train_delay` : `delay / 60` (minutes flottantes) ; `train_cancelled` : booléen `cancelled`. Les deux reposent sur le premier départ de `LocalTransportService::departures()`.
- `camera_motion` : la valeur est `true` pour une caméra dont le dernier événement a moins de 120 s, `invalid_parameter` si la caméra n'a jamais émis, `stale` au-delà. Le `subject` de la mesure est `substr(sha256(<camera>|<detectedAt>), 0, 24)` : **il change à chaque événement**, sans quoi l'edge-trigger de `NotificationRuleEvaluator` n'émettrait qu'une notification par caméra. Les événements sont poussés par le client caméra (`POST /api/camera/events`), le serveur ne voit jamais la vidéo.
- `reason` possible d'une mesure indisponible : `unavailable`, `stale`, `no_realtime`, `invalid_parameter`, `invalid_source`.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou `X-CSRF-Token` absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML), pas du JSON |

**Notes Android** : désérialiser `sources` comme `Map<String, SourceDefinition>` et non comme liste ; `operators` est une liste de chaînes à mapper sur une enum Kotlin avec repli par défaut ; `unit` et `maxAgeSeconds` sont nullables ; `parameters` peut être absent ou vide — dans ce cas `condition.parameter` doit être absent (ou `null`) dans les règles, sinon le backend répond `422` avec `{"error":"Paramètre de source inattendu."}`.

### `POST /api/push/device` — enregistrer ou mettre à jour un abonnement Web Push

Enregistre (ou remet à jour) l'abonnement Web Push de l'appareil identifié par les deux en-têtes d'identité, puis renvoie l'appareil. C'est le seul endpoint qui accepte une souscription `endpoint`/`keys`.

**Auth** : session + `X-CSRF-Token`.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `X-CSRF-Token` | en-tête | string | oui | Jeton renvoyé par `GET /api/session` (`csrfToken`), identifiant de jeton `api`. |
| `X-Push-Installation` | en-tête | string | oui | Identité d'installation : exactement 64 caractères hexadécimaux minuscules (`^[a-f0-9]{64}$`), en pratique 32 octets aléatoires en hexadécimal. |
| `X-Push-Credential` | en-tête | string | oui | Secret d'installation, même format 64 hex. Stocké haché en SHA-256 ; comparé en temps constant. |
| `name` | corps | string | oui | Nom affichable de l'appareil. Non vide après `trim`, `mb_strlen` ≤ 120, aucun caractère de contrôle (`\x00-\x1f`, `\x7f`). |
| `subscription` | corps | object | oui | Abonnement Web Push, structure exacte `PushSubscription.toJSON()` d'un navigateur. |
| `subscription.endpoint` | corps | string | oui | URL HTTPS du service de push du navigateur. ≤ 2048 octets, aucun caractère `\x00-\x20` ni `\x7f` ni `\`, schéma `https` impératif, **aucun** `user`/`pass`/`port`/`fragment`, hôte appartenant à la liste blanche ci-dessous. |
| `subscription.keys.p256dh` | corps | string | oui | Clé publique ECDH P-256 du client, base64url canonique **sans padding**, décodant exactement **65** octets (point non compressé, premier octet `0x04`). |
| `subscription.keys.auth` | corps | string | oui | Secret d'authentification, base64url canonique sans padding, décodant exactement **16** octets. |
| `activate` | corps | bool | non | `true` pour activer explicitement l'appareil. Toute autre valeur (absente, `false`, `"true"`, `1`…) n'active pas et déclenche le contrôle décrit plus bas. |

Liste blanche d'hôtes `endpoint` (contrôle `PushDeviceService::validEndpoint()`) :

| Hôte accepté | Remarque |
|---|---|
| `fcm.googleapis.com` | endpoint Web Push du service push de Chrome (FCM), pas un jeton d'enregistrement FCM. |
| `updates.push.services.mozilla.com` | Firefox. |
| `web.push.apple.com` | Safari / iOS. |
| `^[a-z0-9-]+\.push\.apple\.com$` | variantes régionales Apple. |
| `^[a-z0-9-]+\.notify\.windows\.com$` | Edge/Windows. |

Tout autre hôte est refusé (`422`), y compris un endpoint auto-hébergé ou un service push non listé.

Encodage des clés (`PushDeviceService::validKey()`) : `^[A-Za-z0-9_-]+$` (base64url), décodage strict, puis vérification que le ré-encodage base64url sans padding redonne exactement la chaîne fournie — donc **padding `=` interdit** et alphabet base64url obligatoire (`-`/`_`, pas `+`/`/`).

Stockage et déduplication (entité `PushDevice`, service `PushDeviceService::register()`) :

- `installation_id` : index unique `uniq_push_device_installation`. Une même installation déjà connue **avec la bonne credential** met à jour la ligne existante (nom, endpoint, clés, `updated_at`) au lieu d'en créer une seconde ; avec une credential fausse, `DomainException` → `403`.
- `credential_hash` = `sha256(credential)`, longueur 64.
- `endpoint_hash` = `sha256(endpoint)` : index unique `uniq_push_device_endpoint`.
- `subscription_keys_hash` = `sha256(json_encode([p256dh, auth]))` : index unique `uniq_push_device_subscription_keys`.
- `content_encoding` est **forcé** à `aes128gcm` par le service, quelle que soit la valeur envoyée.
- `active` : mis à `true` seulement si `activate === true` ; sinon l'état courant est conservé (ou l'appareil créé reste inactif). Une désactivation (`DELETE`) ne supprime pas la ligne : elle passe `active = false`.
- L'`endpoint` est réaffecté à chaque appel : une rotation d'abonnement navigateur se traduit par un simple `POST` de mise à jour.

Contrôle d'activation : si `activate` n'est pas exactement `true`, le backend exige qu'un appareil **actif** existe déjà pour le couple installation/credential, sinon `403 {"error":"Activez explicitement cet appareil."}`.

**Réponse** (`200`, pas `201`) :

```json
{
  "device": {
    "id": 12,
    "name": "Pixel 8 — Chrome",
    "active": true
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `device.id` | int | Clé primaire de `push_device` (utilisée comme `targets[]` dans les règles et rappels, et dans `PATCH`/`DELETE /api/push/devices/{id}`). |
| `device.name` | string | Nom enregistré (valeur `trim()`ée). |
| `device.active` | bool | État réel après l'appel. `false` si `activate` n'était pas `true`. |

**Erreurs** (contrôlées dans cet ordre : CSRF, puis 413, puis 400, puis 422, puis 503, puis 403, puis 409) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou `X-CSRF-Token` absent/invalide (vérifié avant tout autre contrôle) | `{"error":"Authentication required."}` |
| `413` | corps > 8192 octets | `{"error":"Abonnement trop volumineux."}` |
| `400` | JSON illisible (`json_decode` en échec, profondeur 16) | `{"error":"JSON invalide."}` |
| `422` | corps pas un objet, `name` invalide, en-têtes d'identité absents/mal formés, ou `subscription` non conforme (endpoint, hôte, clés, longueurs) | `{"error":"Identité, nom ou abonnement invalide."}` |
| `503` | `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` ou `VAPID_SUBJECT` non renseigné | `{"error":"Notifications non configurées sur le serveur."}` |
| `403` | `activate` absent/faux et aucun appareil actif pour cette identité | `{"error":"Activez explicitement cet appareil."}` |
| `403` | `installation_id` déjà enregistré mais credential incorrecte (`DomainException`) | `{"error":"Identité de cet appareil invalide."}` |
| `409` | violation d'unicité : `endpoint_hash` ou `subscription_keys_hash` déjà rattaché à un autre appareil | `{"error":"Cet abonnement appartient déjà à un autre appareil. Désabonnez ce navigateur avant de réessayer."}` |

**Notes Android** : le corps attendu est une souscription Web Push de navigateur (`PushSubscription.toJSON()`), pas un jeton FCM. Il faut donc (1) un `endpoint` fourni par un service push accepté par la liste blanche, (2) une paire de clés ECDH P-256 dont la clé publique non compressée de 65 octets est exportée en base64url sans padding, (3) un secret `auth` de 16 octets dans le même encodage. Aucun de ces trois éléments n'est produit par le SDK Firebase : ils sont produits par `PushManager.subscribe()` d'un moteur de navigateur. Générer une identité d'installation stable (2 × 32 octets aléatoires, hexadécimal minuscule) et la conserver chiffrée : la perdre oblige à créer une nouvelle ligne `push_device` et interdit la mise à jour de l'existante. Un `409` signifie que l'abonnement appartient déjà à une autre ligne : se désabonner côté client (`unsubscribe()`) puis ré-enregistrer.

### `GET /api/push/device` — appareil courant

Renvoie l'appareil correspondant aux en-têtes d'identité, ou `null` si l'identité est absente, mal formée ou inconnue.

**Auth** : session seule (lecture, pas de CSRF).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `X-Push-Installation` | en-tête | string | non | 64 hex. Absent ou invalide → réponse `200` avec `device: null` (pas d'erreur). |
| `X-Push-Credential` | en-tête | string | non | 64 hex ; doit correspondre au `sha256` stocké. |

**Réponse** (`200`) : `Cache-Control: no-store`.

```json
{
  "device": {
    "id": 12,
    "name": "Pixel 8 — Chrome",
    "active": false
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `device` | object\|null | `null` si aucune ligne `push_device` ne correspond au couple installation/credential. |
| `device.id` | int | Clé primaire. |
| `device.name` | string | Nom enregistré. |
| `device.active` | bool | `false` après un `DELETE /api/push/device` ou après un rejet `404`/`410` du service de push (désactivation automatique côté worker). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |

**Notes Android** : aucun cas `404` — une identité inconnue se traduit par `device: null`. C'est l'appel à faire au démarrage pour savoir s'il faut réafficher l'écran d'activation, et l'occasion de détecter une désactivation (`active: false`) sans erreur.

### `DELETE /api/push/device` — désactiver l'appareil courant

Passe `active = false` sur l'appareil identifié par les en-têtes et renvoie son état final. La ligne et l'abonnement sont conservés.

**Auth** : session + `X-CSRF-Token`.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF. |
| `X-Push-Installation` | en-tête | string | oui | Identité d'installation (64 hex). |
| `X-Push-Credential` | en-tête | string | oui | Secret d'installation (64 hex). |
| — | corps | — | non | Corps ignoré. |

**Réponse** (`200`) :

```json
{
  "device": {
    "id": 12,
    "name": "Pixel 8 — Chrome",
    "active": false
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `device.id` | int | Clé primaire. |
| `device.name` | string | Nom conservé. |
| `device.active` | bool | Toujours `false` après cet appel. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `404` | aucune ligne ne correspond au couple installation/credential (identité absente, mal formée ou credential erronée) | `{"error":"Appareil introuvable."}` |

**Notes Android** : la credential erronée et l'identité inconnue donnent le même `404` — ne pas interpréter ce code comme « abonnement déjà supprimé » sans relire `GET /api/push/device`. Après cet appel, plus aucune notification n'est transmise à l'appareil (`active = false` est testé par `NotificationDeliveryProcessor` avant chaque envoi), mais l'appareil reste un `targets[]` valide pour les règles et rappels existants (`activeTargets` diminue).

### `PATCH /api/push/devices/{id}` — renommer un appareil (administration)

Renomme n'importe quel appareil par son identifiant technique.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (`#[IsGranted('ROLE_ADMIN')]` sur la méthode `manage`).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Clé primaire de `push_device`, `^\d+$` (contrainte de route). |
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF. |
| `name` | corps | string | oui | Nouveau nom, mêmes règles que `POST /api/push/device` (non vide, ≤ 120 caractères, sans caractère de contrôle). Seul champ lu : les autres clés du corps sont ignorées. |

**Réponse** (`200`) :

```json
{
  "device": {
    "id": 12,
    "name": "Pixel 8 — salon",
    "active": true
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `device.id` | int | Clé primaire. |
| `device.name` | string | Nouveau nom (`trim()` appliqué). |
| `device.active` | bool | État inchangé par un renommage. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant | `{"error":"Appareil introuvable."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | `name` absent ou invalide | `{"error":"Nom invalide."}` |

**Notes Android** : `id` est un `int` de base, non devinable depuis l'identité d'installation ; la liste des appareils n'est exposée par aucun endpoint JSON (`/api/push/rules` ne renvoie que les `targets` d'une règle). Un client Android non-administrateur n'a aucune raison d'appeler cet endpoint.

### `DELETE /api/push/devices/{id}` — désactiver un appareil (administration)

Désactive un appareil arbitraire (même effet que `DELETE /api/push/device`, mais par identifiant et avec le rôle admin).

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Clé primaire de `push_device`, `^\d+$`. |
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF. |

**Réponse** (`200`) :

```json
{
  "device": {
    "id": 12,
    "name": "Pixel 8 — salon",
    "active": false
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `device.id` | int | Clé primaire. |
| `device.name` | string | Nom conservé. |
| `device.active` | bool | Toujours `false`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant | `{"error":"Appareil introuvable."}` |

**Notes Android** : même remarque que pour le renommage ; la ligne n'est jamais supprimée physiquement, donc un `GET /api/push/device` avec la bonne identité continuera de renvoyer cet appareil avec `active: false`.

### `GET /api/push/rules` — liste des règles de notification

Renvoie toutes les règles, triées par `id` décroissant, avec pour chacune la dernière mesure lue **à l'instant de la requête** sur sa source.

**Auth** : session + ROLE_ADMIN (attribut de classe `#[IsGranted('ROLE_ADMIN')]` : la lecture est réservée à l'administrateur).

**Paramètres** : aucun.

**Réponse** (`200`) : `Cache-Control: no-store`.

```json
{
  "rules": [
    {
      "id": 5,
      "name": "Salon trop froid",
      "title": "Salon froid",
      "message": "La température du salon est passée sous 17,5 °C.",
      "enabled": true,
      "source": "room",
      "condition": {
        "operator": "lt",
        "threshold": 17.5,
        "parameter": "climate.salon"
      },
      "targetAll": false,
      "targets": [12, 14],
      "activeTargets": 1,
      "repeatIntervalSeconds": 3600,
      "lastSentAt": "2026-12-09T06:41:12+00:00",
      "measurement": {
        "value": 16.8,
        "observedAt": "2026-12-09T08:22:03+00:00",
        "collectedAt": "2026-12-09T08:22:03+00:00",
        "reason": null,
        "subject": null
      }
    },
    {
      "id": 3,
      "name": "Train supprimé",
      "title": "Train supprimé",
      "message": "Le prochain train est supprimé.",
      "enabled": false,
      "source": "train_cancelled",
      "condition": {
        "operator": "eq",
        "threshold": true,
        "parameter": null
      },
      "targetAll": true,
      "targets": [],
      "activeTargets": 1,
      "repeatIntervalSeconds": null,
      "lastSentAt": null,
      "measurement": {
        "value": null,
        "observedAt": null,
        "collectedAt": null,
        "reason": "unavailable",
        "subject": null
      }
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `rules` | array | Liste complète, `ORDER BY id DESC`, sans pagination. |
| `rules[].id` | int | Clé primaire (colonne `notification_rule.id`). |
| `rules[].name` | string | Nom interne de la règle (≤ 120 octets). |
| `rules[].title` | string | Titre de la notification envoyée (≤ 120 octets). |
| `rules[].message` | string | Corps de la notification (≤ 1024 octets). |
| `rules[].enabled` | bool | Règle évaluée ou non par le worker. |
| `rules[].source` | string | Identifiant de source (voir `GET /api/push/sources`). |
| `rules[].condition` | object | Toujours `{operator, threshold, parameter}` ; `parameter` vaut `null` pour les sources non paramétrées. Sérialisé depuis la colonne JSON `condition`. |
| `rules[].targetAll` | bool | `true` : tous les appareils actifs sont ciblés ; `targets` est alors vide. |
| `rules[].targets` | int[] | Identifiants `push_device` ciblés, triés par `push_device_id`. |
| `rules[].activeTargets` | int | Cibles actuellement actives : `COUNT(*)` des `push_device` avec `active = 1` si `targetAll`, sinon `COUNT(*)` joint sur `notification_rule_target` avec `active = 1` (calcul SQL du contrôleur). |
| `rules[].repeatIntervalSeconds` | int\|null | Intervalle de répétition (60 à 2592000), `null` = pas de répétition. |
| `rules[].lastSentAt` | string\|null | Dernier envoi effectif de la règle, `DATE_ATOM` en UTC (`+00:00`), `null` si jamais envoyée. |
| `rules[].measurement` | object | Lecture live de la source via `NotificationSources::read($source, $condition['parameter'], now UTC)`. |
| `rules[].measurement.value` | number\|bool\|null | Valeur comparée au seuil ; `null` si indisponible. |
| `rules[].measurement.observedAt` | string\|null | Horodatage d'observation de la mesure (`DATE_ATOM`). |
| `rules[].measurement.collectedAt` | string\|null | Horodatage de collecte/écriture du snapshot (`DATE_ATOM`). |
| `rules[].measurement.reason` | string\|null | `null` si la mesure est exploitable, sinon `unavailable`, `stale`, `no_realtime`, `invalid_parameter`, `invalid_source`. |
| `rules[].measurement.subject` | string\|null | Identifiant d'événement : SHA-256 de la concaténation du numéro et de l'horaire théorique du premier départ, uniquement pour `train_delay` et `train_cancelled` ; `null` ailleurs. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` (lecture comprise) | page d'erreur Symfony (HTML) |

**Notes Android** : `measurement` est un aperçu non persisté, recalculé à chaque `GET` ; il n'existe aucun endpoint d'historique. `repeatIntervalSeconds` et `lastSentAt` sont nullables ; `targets` est un tableau d'`Int` alors que `condition.threshold` peut être un flottant ou un booléen JSON selon `source` — désérialiser en `JsonElement`/`Double` selon le type de source, pas en `Int`.

### `POST /api/push/rules` — créer une règle

Crée une règle de surveillance de source, avec cibles et condition.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `name` | corps | string | oui | Nom de la règle : non vide après `trim`, ≤ 120 octets, UTF-8 valide, sans caractère de contrôle (`\x00-\x1f`, `\x7f`, tabulations incluses). |
| `title` | corps | string | oui | Titre de notification, mêmes contraintes, ≤ 120 octets. |
| `message` | corps | string | oui | Corps de notification, ≤ 1024 octets ; sauts de ligne (`\n`) et tabulations autorisés, autres caractères de contrôle interdits. |
| `source` | corps | string | oui | Identifiant exact du catalogue (9 valeurs). |
| `condition` | corps | object | oui | Clés autorisées : `operator`, `threshold`, `parameter` uniquement. |
| `condition.operator` | corps | string | oui | Doit appartenir à `operators` de la source (`eq` seul pour `train_cancelled`). |
| `condition.threshold` | corps | number\|bool | oui | La clé doit être présente. Nombre fini (`int`/`float`) sauf `train_cancelled` où c'est un booléen JSON strict. |
| `condition.parameter` | corps | string | selon source | Obligatoire et appartenant à `parameters` pour `room`, `waste`, `fuel`. **Interdit** (donc `null` ou absent) pour toutes les autres sources. |
| `repeatIntervalSeconds` | corps | int\|null | non | Entre 60 et 2592000 ; absent ou `null` = pas de répétition. |
| `enabled` | corps | bool | oui | Booléen JSON strict (`true`/`false`). |
| `targetAll` | corps | bool | oui | Booléen JSON strict. |
| `targets` | corps | int[] | oui | **Liste** JSON (indices 0..n-1) de ≤ 100 identifiants `push_device` ≥ 1, doublons supprimés par le serveur. Doit contenir au moins un élément si `targetAll = false` ; ignorée (remise à `[]`) si `targetAll = true`. |

Toute clé supplémentaire dans le corps est refusée (`422 Données de la règle invalides.`). Corps > 8192 octets → `413`.

Effets de bord côté serveur : `previous_match`, `previous_subject` et `last_sent_at` sont remis à `null` à la création, lors d'un changement de `source` ou de `condition`, et lors d'une réactivation (`enabled` faux → vrai).

**Réponse** (`201`) :

```json
{
  "id": 6
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant attribué (dernier `lastInsertId()`). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 8192 octets | `{"error":"Règle trop volumineuse."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | corps valide mais pas un objet, ou objet à indices numériques (`array_is_list`) | `{"error":"Données invalides."}` |
| `422` | clé inconnue, texte absent/trop long/avec caractère de contrôle, `enabled`/`targetAll` non booléens, `targets` non liste ou > 100 éléments, `source` non chaîne | `{"error":"Données de la règle invalides."}` |
| `422` | élément de `targets` non entier ou < 1 | `{"error":"Sélection d’appareils invalide."}` |
| `422` | `targetAll = false` avec `targets` vide | `{"error":"Sélectionnez au moins un appareil."}` |
| `422` | `source` inconnue, `condition` absente/pas objet/liste, clé de condition non autorisée, `operator` hors liste, `threshold` absente | `{"error":"Condition invalide."}` |
| `422` | `threshold` du mauvais type pour la source (booléen attendu pour `train_cancelled`, nombre fini sinon) | `{"error":"Seuil invalide."}` |
| `422` | source paramétrée sans `parameter` exploitable | `{"error":"Paramètre de source invalide ou indisponible."}` |
| `422` | `parameter` fourni pour une source non paramétrée | `{"error":"Paramètre de source inattendu."}` |
| `422` | `repeatIntervalSeconds` non entier ou hors [60, 2592000] | `{"error":"Intervalle de répétition invalide."}` |
| `422` | un `targets[]` ne correspond à aucun `push_device` | `{"error":"Appareil sélectionné introuvable."}` |

**Notes Android** : `targets` doit être un vrai tableau JSON d'entiers (pas des chaînes), et `threshold` doit être sérialisé dans le bon type JSON — un `true` pour `train_cancelled`, un nombre sinon ; envoyer `"true"` produit `422 Seuil invalide.`. `targetAll = true` vide silencieusement `targets` : ne pas s'attendre à les retrouver dans un `GET` ultérieur. Un corps `{}` renvoie `422` (et non `400`) car le JSON est syntaxiquement valide.

### `PUT /api/push/rules/{id}` — remplacer une règle

Remplace intégralement la règle : mêmes champs obligatoires que la création (aucune mise à jour partielle).

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la règle, `^\d+$`. |
| tous les champs de `POST /api/push/rules` | corps | — | oui | `name`, `title`, `message`, `source`, `condition`, `enabled`, `targetAll`, `targets` obligatoires ; `repeatIntervalSeconds` facultatif. |

Les `notification_rule_target` de la règle sont supprimées puis réinsérées à partir de `targets`.

**Réponse** (`200`) :

```json
{
  "id": 6
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant de la règle mise à jour (inchangé). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant (testé avant la validation des cibles, dans la transaction) | `{"error":"Règle introuvable."}` |
| `413` | corps > 8192 octets | `{"error":"Règle trop volumineuse."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | mêmes motifs que la création (`Données invalides.`, `Données de la règle invalides.`, `Sélection d’appareils invalide.`, `Sélectionnez au moins un appareil.`, `Condition invalide.`, `Seuil invalide.`, `Paramètre de source invalide ou indisponible.`, `Paramètre de source inattendu.`, `Intervalle de répétition invalide.`, `Appareil sélectionné introuvable.`) | `{"error":"<message exact>"}` |

**Notes Android** : il n'existe pas de `PATCH` partiel hors `enabled`. Renvoyer l'objet complet lu via `GET /api/push/rules` (en retirant les champs calculés `activeTargets`, `lastSentAt`, `measurement` et `id`, qui seraient refusés comme clés inconnues → `422`).

### `PATCH /api/push/rules/{id}/enabled` — activer/désactiver une règle

Bascule le seul drapeau `enabled`, sans toucher au reste de la règle.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la règle, `^\d+$`. |
| `enabled` | corps | bool | oui | **Seule** clé autorisée du corps (`array_keys($data) === ['enabled']`), booléen JSON strict. Corps ≤ 128 octets, profondeur 4. |

Réactivation (`false` → `true`) : `previous_match`, `previous_subject` et `last_sent_at` sont remis à `null`, pour que la condition soit réévaluée comme neuve.

**Réponse** (`200`) :

```json
{
  "enabled": true
}
```

| Champ | Type | Description |
|---|---|---|
| `enabled` | bool | Écho de la valeur appliquée. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 128 octets | `{"error":"Requête trop volumineuse."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | corps différent de `{"enabled": <bool>}` exactement (clé en trop, `enabled` non booléen) | `{"error":"État invalide."}` |
| `404` | `id` inexistant (lecture `FOR UPDATE` dans une transaction, puis rollback) | `{"error":"Règle introuvable."}` |

**Notes Android** : le corps est validé de façon stricte — `{"enabled":true}` passe, `{"enabled":1}`, `{"enabled":"true"}` ou `{"enabled":true,"x":1}` renvoient `422`. Aucun autre champ n'est modifiable par cette route.

### `DELETE /api/push/rules/{id}` — supprimer une règle

Supprime la règle ; les lignes `notification_rule_target` associées sont supprimées par la clé étrangère en cascade de la base.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la règle, `^\d+$`. |

**Réponse** (`200`) :

```json
{
  "deleted": true
}
```

| Champ | Type | Description |
|---|---|---|
| `deleted` | bool | Toujours `true` quand la réponse est `200`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant (aucune ligne affectée par le `DELETE`) | `{"error":"Règle introuvable."}` |

**Notes Android** : réponse `200` avec un corps, pas `204` — ne pas attendre un corps vide. Supprimer une règle n'annule pas les occurrences déjà mises en file : les livraisons `pending` continuent d'être traitées par le worker.

### `GET /api/push/reminders` — liste des rappels planifiés

Renvoie tous les rappels (`ORDER BY id DESC`) avec leur prochaine échéance convertie dans le fuseau applicatif.

**Auth** : session + ROLE_ADMIN (attribut de classe `#[IsGranted('ROLE_ADMIN')]` sur `ReminderController` : lecture comprise).

**Paramètres** : aucun.

**Réponse** (`200`) : `Cache-Control: no-store`.

```json
{
  "reminders": [
    {
      "id": 4,
      "title": "Sortir les poubelles",
      "message": "Collecte des ordures ménagères demain matin.",
      "enabled": true,
      "targetAll": false,
      "targets": [12],
      "next": "2026-12-10T19:30",
      "cron": "30 19 * * 3",
      "recurrence": {
        "mode": "guided",
        "start": "2026-12-01T19:30",
        "end": "",
        "guided": {
          "frequency": "weekly",
          "hour": 19,
          "minute": 30,
          "weekdays": [3]
        }
      },
      "status": "sent"
    },
    {
      "id": 2,
      "title": "Rappel unique",
      "message": "Passer au garage.",
      "enabled": false,
      "targetAll": true,
      "targets": [],
      "next": null,
      "cron": null,
      "recurrence": {
        "mode": "once",
        "start": "2026-11-28T09:00",
        "end": "",
        "guided": null
      },
      "status": "sent"
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `reminders` | array | Liste complète, sans pagination. |
| `reminders[].id` | int | Clé primaire (`notification_reminder.id`). |
| `reminders[].title` | string | Titre de la notification (≤ 120 octets). |
| `reminders[].message` | string | Corps de la notification (≤ 1024 octets). |
| `reminders[].enabled` | bool | Rappel actif. Repasse à `false` automatiquement quand il n'y a plus d'échéance. |
| `reminders[].targetAll` | bool | Cible tous les appareils actifs (`targets` vide). |
| `reminders[].targets` | int[] | Identifiants `push_device`, triés. |
| `reminders[].next` | string\|null | Prochaine échéance au format local `YYYY-MM-DDTHH:MM`, dans `APP_TIMEZONE` (`ReminderSchedule::formatLocal()`), `null` si aucune échéance. |
| `reminders[].cron` | string\|null | Expression cron à 5 champs dérivée de la récurrence (`NULL` pour un rappel `once`). |
| `reminders[].recurrence` | object\|null | Objet JSON stocké à l'enregistrement : `{mode, start, end, guided}`. `guided` n'est renseigné qu'en mode `guided`. |
| `reminders[].status` | string\|null | Dernier état calculé par le worker : `sent`, `expired`, `no_targets`, `expired_no_targets`, `configuration_error`, ou `null` (jamais traité / réactivé). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` (lecture comprise) | page d'erreur Symfony (HTML) |

**Notes Android** : `next` est une date **locale sans fuseau** (`LocalDateTime`, jamais `Instant`) : elle exprime une heure murale dans `APP_TIMEZONE`. `cron` et `recurrence` sont deux représentations de la même planification (`recurrence` est la source saisie, `cron` le résultat calculé) ; `recurrence.end` peut être une chaîne vide `""` signifiant « pas de fin ».

### `POST /api/push/reminders/preview` — prévisualiser une planification

Valide une planification et renvoie la prochaine échéance calculée, sans rien enregistrer.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** : exactement les mêmes que `POST /api/push/reminders` (le contrôleur traite les deux routes avec la même méthode `save`) — `title`, `message`, `targetAll`, `targets`, `mode`, `start`, `end`, `cron`, `guided`, `enabled`, avec les mêmes contraintes.

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `title` | corps | string | oui | Non vide après `trim`, ≤ 120 octets, sans caractère de contrôle. |
| `message` | corps | string | oui | ≤ 1024 octets, sauts de ligne autorisés. |
| `targetAll` | corps | bool | oui | Booléen strict. |
| `targets` | corps | int[] | oui | ≤ 100 entiers ≥ 1 ; au moins un si `targetAll = false` ; vidé si `targetAll = true`. |
| `mode` | corps | string | oui | `once`, `guided` ou `cron`. |
| `start` | corps | string | oui | Date locale `YYYY-MM-DDTHH:MM` (heure murale dans `APP_TIMEZONE`, minute courante exigée). |
| `end` | corps | string | non | Même format, ou `""` pour « pas de fin ». |
| `cron` | corps | string | si `mode = "cron"` | Expression à 5 champs, ≤ 120 caractères, caractères `[0-9*,/\- ]` seulement, validée par `CronExpression::isValidExpression`. |
| `guided` | corps | object | si `mode = "guided"` | Voir la table des fréquences ci-dessous. |
| `enabled` | corps | bool | oui | Booléen strict. |

Fréquences `guided` acceptées (`ReminderManager::guidedCron()`), qui produisent l'expression cron :

| `frequency` | Champs requis | Contraintes | Cron produit |
|---|---|---|---|
| `interval` | `interval` | entier 1..59, doit diviser 60 | `*/N * * * *` |
| `daily` | `hour`, `minute` | 0..23, 0..59 | `M H * * *` |
| `weekly` | `hour`, `minute`, `weekdays` | `weekdays` : liste non vide de ≤ 7 entiers 0..6 | `M H * * d1,d2` |
| `monthly` | `hour`, `minute`, `day`, `interval` | `day` 1..31, `interval` 1..12 divisant 12 | `M H D */N *` |
| `yearly` | `hour`, `minute`, `day`, `month` | `day` 1..31, `month` 1..12 | `M H D MO *` |

Les clés de `guided` sont limitées à `frequency`, `interval`, `hour`, `minute`, `day`, `month`, `weekdays`.

**Réponse** (`200`) :

```json
{
  "next": "2026-12-10T19:30",
  "cron": "30 19 * * 3"
}
```

| Champ | Type | Description |
|---|---|---|
| `next` | string | Prochaine échéance locale `YYYY-MM-DDTHH:MM` (`ReminderSchedule::formatLocal()` sur la date calculée, strictement postérieure à `now`). |
| `cron` | string\|null | Expression cron retenue ; `null` pour `mode = "once"`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 8192 octets | `{"error":"Rappel trop volumineux."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | corps pas un objet, ou liste JSON | `{"error":"Données invalides."}` |
| `422` | `422` de validation (voir la liste complète sur `POST /api/push/reminders`) | `{"error":"<message exact>"}` |

**Notes Android** : endpoint sans effet de bord, à appeler à chaque frappe pour afficher la prochaine échéance ; il consomme néanmoins le jeton CSRF (requête mutante). Un rappel `once` dans le passé est refusé (`422 La date du rappel doit être future.`) même en prévisualisation.

### `POST /api/push/reminders` — créer un rappel

Crée un rappel planifié (unique, guidé ou cron).

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** : identiques à `POST /api/push/reminders/preview`.

Règles de calcul appliquées par `ReminderManager::prepare()` :

- `mode = "once"` : `start` doit être strictement future, `end` doit être absente ou `""` ; `next = start`, `cron = null`.
- `mode = "guided"` ou `"cron"` : `end`, si fournie, doit être ≥ `start` ; la première échéance est calculée à partir de `max(start - 1 s, now)` ; si aucune échéance n'existe avant `end`, la requête est refusée.
- La conversion heure murale → instant gère les transitions DST : une heure locale inexistante (passage à l'heure d'été) est refusée.

**Réponse** (`201`) :

```json
{
  "id": 7,
  "next": "2026-12-10T19:30"
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant attribué. |
| `next` | string | Prochaine échéance locale `YYYY-MM-DDTHH:MM`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 8192 octets | `{"error":"Rappel trop volumineux."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | corps pas un objet, ou liste JSON | `{"error":"Données invalides."}` |
| `422` | clé inconnue, `title`/`message` absents ou trop longs, `targetAll`/`enabled` non booléens, `targets` non liste ou > 100, `start` non chaîne, `mode` non chaîne | `{"error":"Données du rappel invalides."}` |
| `422` | élément de `targets` non entier ou < 1 | `{"error":"Sélection d’appareils invalide."}` |
| `422` | `targetAll = false` avec `targets` vide | `{"error":"Sélectionnez au moins un appareil."}` |
| `422` | `end` fourni mais non chaîne | `{"error":"Date de fin invalide."}` |
| `422` | `start`/`end` ne respecte pas le format `YYYY-MM-DDTHH:MM` | `{"error":"Date ou heure invalide."}` |
| `422` | heure locale inexistante (trou DST) | `{"error":"Cette heure locale n’existe pas."}` |
| `422` | `mode = "once"` avec `start` passé | `{"error":"La date du rappel doit être future."}` |
| `422` | `mode = "once"` avec une `end` non vide | `{"error":"Un rappel unique ne possède pas de date de fin."}` |
| `422` | `mode = "cron"` avec `cron` non chaîne | `{"error":"Expression cron invalide."}` |
| `422` | cron invalide (longueur, alphabet, nombre de champs, validité) | `{"error":"Expression cron invalide."}` |
| `422` | `end` < `start` | `{"error":"La date de fin précède le début."}` |
| `422` | aucune échéance calculable avant `end` | `{"error":"Aucune échéance avant la date de fin."}` |
| `422` | `mode` hors `once`/`guided`/`cron` | `{"error":"Type de rappel invalide."}` |
| `422` | `guided` non objet, clé non autorisée, `frequency` non chaîne | `{"error":"Récurrence guidée invalide."}` |
| `422` | valeur numérique guidée hors bornes, ou `weekdays` hors 0..6 | `{"error":"Valeur de récurrence invalide."}` |
| `422` | `interval` ne divise pas 60 (fréquence `interval`) | `{"error":"L’intervalle doit diviser 60 minutes."}` |
| `422` | `interval` ne divise pas 12 (fréquence `monthly`) | `{"error":"L’intervalle doit diviser 12 mois."}` |
| `422` | `weekdays` absent, vide, non liste ou > 7 éléments (fréquence `weekly`) | `{"error":"Sélectionnez les jours de la semaine."}` |
| `422` | `frequency` inconnue | `{"error":"Fréquence invalide."}` |
| `422` | expression cron sans échéance calculable | `{"error":"Expression cron sans échéance calculable."}` |
| `422` | un `targets[]` ne correspond à aucun `push_device` | `{"error":"Appareil sélectionné introuvable."}` |

**Notes Android** : `start`/`end` doivent être sérialisés en `LocalDateTime.toString()` tronqué à la minute (`2026-12-10T19:30`) — un `Z` ou un offset (`+01:00`) donnerait `422 Date ou heure invalide.`. Le rappel n'est pas envoyé à l'heure dite par le serveur web : un worker balaie les échéances (`next_due_at <= now`), avec un retard possible ; un rappel en retard de plus de 24 h est marqué `expired` et n'est pas émis.

### `PUT /api/push/reminders/{id}` — remplacer un rappel

Remplace intégralement un rappel : mêmes champs obligatoires que la création.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant du rappel, `^\d+$`. |
| tous les champs de `POST /api/push/reminders` | corps | — | oui | `title`, `message`, `targetAll`, `targets`, `mode`, `start`, `enabled` obligatoires ; `end`, `cron`, `guided` selon `mode`. |

Les `notification_reminder_target` sont supprimées puis réinsérées ; `status` est remis à `null` et `next_due_at` recalculé.

**Réponse** (`200`) :

```json
{
  "id": 7,
  "next": "2026-12-10T19:30"
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant du rappel mis à jour (inchangé). |
| `next` | string | Prochaine échéance recalculée, format local `YYYY-MM-DDTHH:MM`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant (testé en premier, dans la transaction) | `{"error":"Rappel introuvable."}` |
| `413` | corps > 8192 octets | `{"error":"Rappel trop volumineux."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | tous les motifs de `POST /api/push/reminders` | `{"error":"<message exact>"}` |

**Notes Android** : même remarque que pour les règles — envoyer l'objet complet reconstruit (sans `id`, `next`, `status`, qui seraient refusés comme clés inconnues) ; `recurrence` n'est **pas** un champ accepté, il faut renvoyer `mode`/`start`/`end`/`cron`/`guided`.

### `PATCH /api/push/reminders/{id}/enabled` — activer/désactiver un rappel

Bascule `enabled` et, à la réactivation, recalcule l'échéance.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant du rappel, `^\d+$`. |
| `enabled` | corps | bool | oui | Seule clé autorisée, booléen strict. Corps ≤ 128 octets, profondeur 4. |

À la réactivation (`false` → `true`) : si le rappel a un `cron` et que `next_due_at` est `null` ou passé, la prochaine échéance est recalculée ; si aucune échéance future n'existe, la requête est refusée et la transaction annulée. `status` est remis à `null` à l'activation ; il est conservé à la désactivation.

**Réponse** (`200`) :

```json
{
  "enabled": true
}
```

| Champ | Type | Description |
|---|---|---|
| `enabled` | bool | Écho de la valeur appliquée. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 128 octets | `{"error":"Requête trop volumineuse."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | corps différent de `{"enabled": <bool>}` | `{"error":"État invalide."}` |
| `404` | `id` inexistant | `{"error":"Rappel introuvable."}` |
| `422` | réactivation sans échéance future (rappel `once` passé, ou cron épuisé avant `end`) | `{"error":"Aucune échéance future : modifiez le rappel."}` |
| `422` | recalcul cron impossible | `{"error":"Expression cron invalide."}` / `{"error":"Expression cron sans échéance calculable."}` |

**Notes Android** : la réactivation peut donc échouer en `422` avec un message métier alors que le corps est valide — afficher le message tel quel, il est en français et destiné à l'utilisateur.

### `DELETE /api/push/reminders/{id}` — supprimer un rappel

Supprime le rappel et ses cibles.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (classe).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant du rappel, `^\d+$`. |

**Réponse** (`200`) :

```json
{
  "deleted": true
}
```

| Champ | Type | Description |
|---|---|---|
| `deleted` | bool | Toujours `true` quand la réponse est `200`. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou CSRF absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant | `{"error":"Rappel introuvable."}` |

**Notes Android** : `200` avec corps, pas `204`.

### `POST /api/push/send` — envoi manuel d'une notification

Met en file une notification immédiate vers **tous les autres appareils actifs** que l'appareil émetteur. Réponse `202` : l'envoi réel est asynchrone.

**Auth** : session + `X-CSRF-Token` + ROLE_ADMIN (`#[IsGranted('ROLE_ADMIN')]` sur la méthode `send`).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `X-CSRF-Token` | en-tête | string | oui | Jeton CSRF. |
| `X-Push-Installation` | en-tête | string | oui | Identité de l'appareil émetteur (64 hex). Doit correspondre à un appareil **actif**, sinon `403`. |
| `X-Push-Credential` | en-tête | string | oui | Secret de l'appareil émetteur (64 hex). |
| `title` | corps | string | oui | Non vide après `trim`, ≤ 120 octets, UTF-8 valide, aucun caractère de contrôle (tabulation et saut de ligne **inclus**). |
| `message` | corps | string | oui | Non vide après `trim`, ≤ 1024 octets, UTF-8 valide ; `\t`, `\n`, `\r` autorisés, autres caractères de contrôle refusés. |

Aucune autre clé n'est acceptée (`array_diff(array_keys($data), ['title','message'])` non vide → `422`).

Ciblage (`ManualPushTargets::resolveLocked()`) : sélection, en transaction et `FOR UPDATE`, de tous les `push_device` avec `active = 1`, puis exclusion de l'appareil émetteur. La liste des destinataires n'est jamais fournie par le client. Une occurrence (`notification_occurrence`) et une livraison `pending` par destinataire sont créées ; la clé d'occurrence est un `bin2hex(random_bytes(32))` (64 hex).

Limitation de débit (`ManualPushRateLimiter`) : fenêtre glissante de **60 secondes** dans Redis, **10 réservations maximum** par fenêtre, sur une **clé unique partagée** (`dashboard:push:manual:rate:v2`) — donc globale à tous les utilisateurs et appareils, pas par compte. Au-delà : `429`. Une réservation est libérée si la mise en file échoue.

**Réponse** (`202`) :

```json
{
  "status": "accepted"
}
```

| Champ | Type | Description |
|---|---|---|
| `status` | string | Toujours `"accepted"` : la notification est en file, pas encore transmise. |

**Erreurs** (ordre réel des contrôles : CSRF, rôle, 413, 400, 422, puis transaction : 403, 409, 503, 429) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou `X-CSRF-Token` absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_ADMIN` | page d'erreur Symfony (HTML) |
| `413` | corps > 4096 octets | `{"error":"Notification trop volumineuse."}` |
| `400` | JSON illisible | `{"error":"JSON invalide."}` |
| `422` | clé inconnue, `title`/`message` absent, vide, trop long ou contenant un caractère de contrôle | `{"error":"Titre ou message invalide."}` |
| `403` | identité d'émetteur absente, invalide, inconnue, ou appareil inactif | `{"error":"Activez cet appareil avant de transmettre une notification."}` |
| `409` | aucun autre appareil actif que l'émetteur | `{"error":"Aucun autre appareil actif."}` |
| `503` | configuration VAPID absente ou invalide (`WebPushSender::isConfigured()` faux) | `{"error":"Envoi de notifications indisponible."}` |
| `429` | quota de 10 envois par fenêtre de 60 s dépassé | `{"error":"Trop de notifications. Réessayez plus tard."}` |
| `503` | erreur interne pendant la mise en file (transaction annulée, réservation libérée) | `{"error":"Envoi de notifications indisponible."}` |

**Notes Android** : le corps accepte exactement deux clés — un `data`/`url` supplémentaire est refusé en `422`. L'appareil émetteur doit lui-même être enregistré et actif, et il ne se notifie jamais lui-même. Attention au `409` : avec un seul appareil actif au total, l'endpoint répond `409` et non `202`. `429` est un quota global : deux clients Android peuvent se le partager.

### Charge utile Web Push réellement envoyée

Chaque livraison transmet une requête Web Push signée VAPID au service de push du navigateur, construite par `WebPushSender::send()` avec la bibliothèque **`minishlink/web-push` (`^11.0`, `WebPush::sendOneNotification()`)**.

Contenu applicatif (`NotificationOccurrence`, sérialisé en JSON `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`) :

```json
{
  "title": "Salon froid",
  "message": "La température du salon est passée sous 17,5 °C.",
  "id": "9f2c4e0b8d1a6f3c5e7d9b0a2c4e6f8a1b3d5c7e9f0a2b4c6d8e0f1a3b5c7d9e",
  "url": "/tablet"
}
```

| Champ | Type | Origine |
|---|---|---|
| `title` | string | `notification_rule.title`, `notification_reminder.title` ou `title` de l'envoi manuel. |
| `message` | string | Champ homologue de la règle / du rappel / de l'envoi manuel. |
| `id` | string | Clé d'occurrence (`occurrence_key`, 64 hex) : `sha256("rule:<id>:<aléatoire>")` pour une règle, `sha256("reminder:<id>:<échéance UTC>")` pour un rappel, 32 octets aléatoires en hexadécimal pour l'envoi manuel. |
| `url` | string | Toujours `"/tablet"` : valeur par défaut de `NotificationQueue::enqueue()` ; aucun appelant (règle, rappel, envoi manuel) ne la surcharge. |

Paramètres techniques de l'envoi :

| Élément | Valeur vérifiée dans le code |
|---|---|
| Bibliothèque | `minishlink/web-push` v11, `WebPush` + `Subscription` (encodage `aes128gcm`). |
| Signature | VAPID (`VAPID_PUBLIC_KEY` 65 octets non compressés `0x04…`, `VAPID_PRIVATE_KEY` 32 octets, courbe P-256 ; cohérence des deux clés vérifiée par OpenSSL au démarrage). |
| `subject` VAPID | `VAPID_SUBJECT` : soit `mailto:<email valide>`, soit une URL `https://…` valide sans identifiants. |
| TTL | `3600` secondes (`WebPushSender::TTL`). |
| En-têtes / chiffrement | produits par la bibliothèque (chiffrement `aes128gcm`, signature `ES256`), pas exposés au client. |
| Transport | client HTTP PSR-18 dédié (`PushHttpClient`) : résolution DNS préalable, refus des IP privées, redirections interdites, timeout 10 s / 20 s, réponse plafonnée à 64 Kio. |
| `isConfigured()` | faux si l'une des trois variables VAPID est vide, si `subject` est invalide, ou si les clés ne se correspondent pas → `POST /api/push/send` répond `503` et aucun envoi n'est tenté (`WebPushSender::send()` renvoie alors `failed`). |

Traitement des réponses du service de push (`WebPushSender::send()`, consommées par `NotificationDeliveryProcessor`) :

| Statut du service de push | Résultat interne | Effet |
|---|---|---|
| `2xx` | `accepted` | Livraison terminée. |
| `404`, `410` | `expired` | Abonnement mort : `push_device.active` passe à `0` (même endpoint et mêmes clés), livraison terminée. |
| `408`, `429`, `5xx`, erreur réseau | `temporary` | Nouvelle tentative, jusqu'à 3 tentatives (`MAX_ATTEMPTS`), avec un report de `2^tentatives` minutes. |
| autre, ou appareil inactif, ou payload invalide | `failed` / `inactive` | Livraison terminée sans nouvel essai. |

L'affichage est entièrement à la charge du client : le service worker du dépôt (`public/notification-worker.js`) lit `title`, `message`, `id` (utilisé comme `tag`, donc comme clé de remplacement dans le centre de notifications) et `url` (destination au clic, avec repli sur `/tablet` si l'URL n'est pas une URL relative de même origine). Aucun champ `icon`, `badge`, `actions` ni `image` n'est transmis par le backend ; l'icône observée côté navigateur est une valeur codée en dur dans le service worker.

**Notes Android** : le JSON applicatif n'est **pas** la requête HTTP visible par le client — il est chiffré (`aes128gcm`) avec les clés d'abonnement P-256/`auth` et authentifié par un JWT VAPID `ES256` dans l'en-tête `Authorization`. Un client qui veut lire la charge utile doit implémenter le déchiffrement Web Push (RFC 8291/8188), pas seulement lire du JSON.

### Portée pour une application Android native

Ce que le backend sait faire, vérifié dans le code :

- produire et signer des notifications **Web Push** : chiffrement `aes128gcm`, JWT VAPID `ES256` (clé P-256), `TTL` 3600, via `minishlink/web-push` ;
- stocker des abonnements Web Push de navigateur (`push_device` : `endpoint`, `p256dh`, `auth`, encodage forcé `aes128gcm`, indices uniques sur `installation_id`, `endpoint_hash`, `subscription_keys_hash`) ;
- évaluer des règles (`NotificationSources` + `NotificationRuleEvaluator`) et des rappels (`ReminderManager` + `ReminderSchedule`), mettre les envois en file (`notification_occurrence` / `notification_delivery`) et réessayer jusqu'à 3 fois ;
- désactiver automatiquement un appareil dont l'abonnement renvoie `404`/`410`.

Ce que le backend ne sait pas faire :

- **aucun envoi FCM ni APNs** : aucune trace de Firebase, de `google-services`, de jeton `fcm`/`registration_id` ou d'`APNs` dans `symfony/src` ; la seule destination `fcm.googleapis.com` acceptée est l'endpoint **Web Push** de Chrome (contrôle d'hôte de `PushDeviceService::validEndpoint()`), qui exige une souscription `PushManager` et une clé `p256dh`, jamais un jeton d'enregistrement Firebase ;
- **aucun endpoint n'expose la clé publique VAPID** : elle n'est rendue que dans la page Twig `/notifications` (`data-vapid-public-key`, avec `PushDeviceController::isConfigured()` comme garde). Il n'existe aucune route JSON `/api/...vapid...` — un client natif doit récupérer cette valeur hors API (lecture de la page HTML ou configuration applicative) ;
- **aucun accusé de réception, aucun historique** : `POST /api/push/send` répond `202` avec `{"status":"accepted"}` et rien d'autre ; l'état des livraisons (`notification_delivery.status`) n'est exposé par aucun endpoint ;
- **aucune gestion de canal, priorité, sonorité ou `collapse_key`** : la charge utile se limite à `title`, `message`, `id`, `url`.

Deux voies techniques existent donc pour un client Android, et seulement deux :

1. **WebView qui s'abonne** : charger la page `/notifications` (ou toute page de même origine) dans une `WebView` avec `domStorageEnabled`, un `ServiceWorkerController` compatible et `PushManager` disponible ; c'est le moteur du navigateur embarqué qui crée l'abonnement Web Push avec la clé VAPID lue dans la page, et qui reçoit puis affiche les notifications tant que le service worker du navigateur est vivant. L'API n'est utilisée que pour l'enregistrement (`POST /api/push/device` avec l'identité d'installation et la souscription produite par `PushManager.subscribe()`) ; le cookie de session et le jeton CSRF doivent être partagés avec la `WebView`.
2. **Client Web Push natif équipé VAPID** : implémenter côté Kotlin le protocole Web Push (génération de la paire ECDH P-256, export base64url sans padding de la clé publique et du secret `auth`, `POST /api/push/device`, puis réception HTTP pendant l'exécution du processus, déchiffrement `aes128gcm` et vérification du JWT VAPID). Cela reste tributaire d'un endpoint accepté par la liste blanche du backend (Chrome/FCM, Mozilla, Apple, Windows) et d'un processus actif : sans service de push système, aucune notification n'arrive quand l'application est tuée.

Dans les deux cas, le backend n'a pas de champ « fournisseur » ou « plateforme » dans `push_device` : un abonnement FCM/APNs natif n'a aucun endroit où être stocké, et un envoi déclenché par une règle, un rappel ou `POST /api/push/send` partira exclusivement vers un endpoint Web Push validé.

## Chat IA

### Contraintes communes du domaine `/api/chat`

- **CSRF** : `ChatController` ne porte **aucun** attribut `IsCsrfTokenValid` — l'en-tête `X-CSRF-Token` n'est pas vérifié sur ces routes (le front web l'envoie quand même). Un `401` sur ce domaine signifie donc « session absente », jamais « jeton CSRF manquant ». Seul `ChatAdminController` (formulaires d'administration du chat) exige un jeton.
- **Verrou de génération par utilisateur** : un seul message assistant peut être en `pending`, `running` ou `waiting` à la fois **pour un compte donné**, toutes conversations confondues (`ChatMessageRepository::hasRunningAssistantMessage()`). Tant qu'il existe, un nouvel envoi (`/messages`, `/messages/stream`) ou une relance (`/retry`) répond `409` — y compris sur une autre conversation.
- **Portée utilisateur** : une conversation ou un message appartenant à un autre compte renvoie `404`, jamais `403`.
- **`401`** : corps `{"error":"Authentication required."}` produit par `ApiAuthenticationEntryPoint`. Le garde interne des contrôleurs renvoie `{"error":"Authentification requise."}`, mais n'est atteint que si le jeton de sécurité ne porte pas un `DashboardUser` — cas de figure non observable avec une session normale.
- **`403`** : page d'erreur Symfony (HTML), pas du JSON.
- **Horodatages** : chaînes `DATE_ATOM` (`2026-12-08T14:32:07+01:00`). Identifiants : entiers JSON.

### Cycle de vie d'un message assistant

Un envoi crée **deux** messages dans la conversation : un message `user` immédiatement `done`, et un message `assistant` vide en `pending` qui porte tout le cycle de vie. Le mode (`local`|`pro`) et le niveau (`standard`|`deep`|`research`|`assistant`) sont recopiés du corps de la requête sur les deux messages.

Statuts possibles (`App\Enum\ChatMessageStatus`, sérialisés en minuscules) :

| Statut | Sens | Transitions possibles |
|---|---|---|
| `pending` | message créé, job Messenger `GenerateChatReply` pas encore consommé | → `running` ; → `error` (filet de sécurité après 30 min) ; → `stopped` (`/stop` avant démarrage du worker) |
| `running` | génération réellement en cours dans le worker | → `done` ; → `error` ; → `waiting` (modèle local occupé/indisponible) ; → `stopped` |
| `waiting` | modèle local indisponible : relance automatique différée de **30 s** (`GenerateChatReply::RETRY_DELAY_SECONDS`), au plus **30 tentatives** (`GenerateChatReplyHandler::MAX_ATTEMPTS`), soit ≈ 15 min d'attente | → `running` (tentative suivante) ; → `stopped` ; → `error` (budget de tentatives épuisé) |
| `done` | réponse complète persistée, statut terminal | aucune |
| `error` | échec, statut terminal — mais `POST .../retry` le remet en `pending` | → `pending` (relance) |
| `stopped` | arrêt demandé par l'utilisateur ; le texte partiel déjà streamé est conservé, statut terminal | aucune |

Règles vérifiables dans le code :

- Le verrou de génération inclut `waiting` (nouveaux envois refusés pendant l'attente), mais `DELETE /api/chat/conversations/{id}` ne teste que `pending` et `running` : une conversation dont la génération est en `waiting` **peut** être supprimée.
- **`stop`** pose `stopped` en base immédiatement, sans publier d'événement. Le worker détecte l'annulation via
  `ChatGenerationCancellation` : la sonde (relecture du statut) est interrogée pendant **chaque lecture réseau du
  middleware** — au plus une fois toutes les 0,5 s, ou tous les 16 morceaux reçus — et à chaque 16ᵉ événement émis.
  L'annulation est donc prise en compte en moins d'une seconde **y compris pendant la planification ou l'évaluation**,
  qui sont des appels non streamés de plusieurs dizaines de secondes : la lecture est interrompue, ce qui ferme la
  connexion au middleware et libère l'emplacement llama.cpp. Le worker écrit ensuite le texte partiel accumulé,
  renseigne `finished_at` puis publie la trame `stopped`. Si l'arrêt tombe **avant** que le worker ne démarre
  (`pending`), le handler sort immédiatement (statut plus dans `pending`/`waiting`) : aucun événement `stopped` n'est
  jamais publié et `finished_at` reste `null`.
- **Filet de sécurité** : le cron `ChatStaleGenerationSweepMessage` (toutes les minutes) passe en `error` les messages `pending`/`running`/`waiting` sans activité depuis 30 min, avec le message `Génération interrompue (redémarrage du service). Relancez la réponse.` Aucun événement n'est publié par ce balayage ; c'est le repli base du relais SSE qui émet la trame `error` correspondante (≤ 2 s après).
- Un message `user` est toujours créé avant le message `assistant` : `GET /api/chat/conversations/{id}` renvoie les messages triés par `id` croissant.

**Valeurs de `mode` et de `level`** (les deux champs sont recopiés du corps de la requête d'envoi sur les deux messages) :

| Champ | Valeurs acceptées | Remarque |
|---|---|---|
| `mode` | `local`, `pro` | `local` = LLM local via middleware ; `pro` = API Mistral. Défaut `local`. |
| `level` | `local`, `assistant` — alias acceptés `standard`, `deep`, `research` | `App\Enum\ChatMessageLevel` : `Local='local'`, `Assistant='assistant'` (`Standard`/`Deep`/`Investigation` restent déclarés en lecture seule). Défaut `local`. Ignoré en mode `pro`. Les alias historiques sont **normalisés en `local` avant persistance** (`ChatMessageLevel::normalize()`) : l'historique en base garde son niveau d'origine, un vieux client obtient le comportement fusionné sans mise à jour. Valeur inconnue : `422` `Niveau invalide (local\|assistant ; standard, deep et research acceptés comme alias).` |

Pipelines réellement exécutés (choisis par `mode` puis `level`, `ChatStreamService::generate()`) :

| `mode` | `level` | Service |
|---|---|---|
| `pro` | quelconque | `ChatStreamService::generatePro()` (Mistral, prompt direct) |
| `local` | `local` | `ChatLocalPipelineService::runWithEvents()` (pipeline unique adaptatif : 1 à 4 tours) |
| `local` | `assistant` | `ChatToolLoopService::runWithEvents()` (outils maison) |
| `local` | `standard`, `deep`, `research` (historique) | `ChatResearchService::runWithEvents()` (rejeu/relance d'anciens messages uniquement ; plus jamais choisi par un nouveau message) |

Le mode `local` est le mode privé du Minichat : aucun appel à un fournisseur d'IA, réponse
produite par le LLM local du middleware. Il est plus lent (un à quatre tours de recherche) et
la génération continue en arrière-plan dans le worker : le client reçoit une notification à la
fin (`notice` au démarrage, voir le protocole SSE).

### Mode par défaut du Minichat, par utilisateur

Chaque compte du dashboard peut avoir un mode Minichat présélectionné, réglé
dans l'admin `/ornithorynque/chat-ia` (section « Mode Minichat par défaut »,
`POST /ornithorynque/chat-ia/default-mode`, `ROLE_ADMIN` + jeton CSRF
`admin_chat_default_mode`) :

- stockage : clé KeyValue `chat_default_modes` = `{"<userId>": "<sélection>"}`
  (`ChatDefaultModeService`), ni migration ni table dédiée ; une sélection vide
  supprime l'entrée (retour au défaut du code) ;
- sélections acceptées, identiques aux radios du sélecteur de mode :
  `local` (mode local fusionné), `local:assistant` (Assistant), `pro` ; les
  sélections historiques (`local:standard`, `local:deep`, `local:research`) sont
  lues telles quelles et ramenées à `local` (migration
  `Version20261213193000` + `ChatDefaultModeService::LEGACY_TO_SELECTION`) ;
- `GET /chat` coche la radio correspondante et publie la valeur dans
  `data-chat-default-mode` sur le formulaire ; ce défaut **prime sur le dernier
  mode mémorisé par le navigateur** (`localStorage` `minichat-mode`), qui ne
  sert plus que de repli quand aucun défaut n'est configuré
  (`ChatLogic.initialModeSelection`) ;
- effet au prochain chargement du chat, sans redémarrage de worker.

Le même réglage est disponible en console (même service, même clé KeyValue) :

```bash
php bin/console app:chat:mode tablet                # affiche le défaut courant
php bin/console app:chat:mode tablet local:assistant # Assistant par défaut pour « tablet »
php bin/console app:chat:mode tablet default         # supprime le défaut (Local, mémoire du navigateur)
```

`app:chat:mode` (`ChatDefaultModeCommand`) accepte les trois sélections ci-dessus
(plus les alias historiques, ramenés à `local`) ainsi que `default`/`none` pour
supprimer le défaut ; un utilisateur inconnu ou une sélection invalide sort en
code `2` sans rien écrire.

### Synthèse des modes de recherche : sources et plafonds

Le bloc « sources » de la synthèse (`ChatResearchService::sourceBlocks()`, public, réutilisé par le
mode `local`) est construit ainsi :

- dès qu'au moins une page a été lue en entier (extraction plein texte), les sources restées au
  stade du snippet de moteur ne sont plus envoyées que comme référence : ligne
  `[n] titre — url` suivie de `(page non consultée : référence seule, pas d'extrait disponible)` ;
- si aucune page n'a pu être extraite, les snippets sont envoyés comme avant ;
- budget de caractères du bloc par niveau, avec troncature par la fin
  (`SOURCES_BLOCK_MAX_CHARS`) : local 24 000, standard 12 000, deep 24 000, research 24 000 ; la source qui
  dépasse est coupée avec la marque ` […] `, les suivantes passent en référence seule ;
- la numérotation `[n]` et l'ordre ne changent jamais : les citations de la réponse pointent la
  bonne source affichée sous le message.

Le `max_tokens` envoyé à la synthèse est calculé par `effectiveMaxTokens($level)` partout
(snapshot admin ChatLlmProfiles, sinon défauts 4096 pour `local`, 700/3000/8000 pour les niveaux
historiques) — dans `ChatResearchService::synthesize()`/`synthesizeStream()`/`replayWithSnapshot()`
comme dans `ChatLocalPipelineService::streamSynthesis()`.

### Protocole SSE des trois flux du chat

Concerne `POST /api/chat/conversations/{id}/messages/stream`, `POST /api/chat/conversations/{id}/messages/{messageId}/retry` et `GET /api/chat/conversations/{id}/messages/{messageId}/stream`. Les trois passent par le même relais (`ChatController::relayStream()` → `ChatStreamRelay::relay()`).

**En-têtes de la réponse de flux** (code `200`) :

```text
HTTP/1.1 200 OK
Content-Type: text/event-stream; charset=utf-8
Cache-Control: no-cache, no-transform
X-Accel-Buffering: no
```

Aucun `Set-Cookie` supplémentaire, aucune en-tête `Connection` posée par l'application, aucun champ `retry:` ni `id:` n'est jamais émis. Le verrou de session est libéré (`$request->getSession()->save()`) avant l'ouverture du flux : les autres appels API du même cookie ne sont pas bloqués.

**Trame d'événement** : nom d'événement explicite (jamais d'événement `message` non nommé), `data:` sur **une seule ligne** JSON encodée avec `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, puis une ligne vide.

```text
event: token
data: {"text":"L'entretien","progress":36,"tokens_estimated":5,"eta_seconds":44}

```

**Trames d'événements possibles** (liste exhaustive — tout autre nom est une erreur de spécification) :

| Événement | `data` | Émission |
|---|---|---|
| `created` | `{"messageId":42}` | toujours la première trame d'une génération, une seule fois |
| `notice` | `{"message":"Mode local : votre question part à l'agent privé, …"}` | modes lents (`local`, `assistant`) : juste après `created`, une seule fois, **avant le premier appel au modèle** (texte fixe, sans génération) ; jamais en `pro`. Les clients l'affichent comme un accusé de réception discret, non persisté |
| `stage` | `{"stage":"planning","message":"…","progress":5,"eta_seconds":74}` | à chaque étape du pipeline |
| `links` | `{"links":[{"id":1,"title":"…","url":"…"}]}` | recherche web du niveau `local` (et d'un ancien message `standard`/`deep`/`research` relancé) ; jamais en `assistant` ni en `pro` |
| `token` | `{"text":"…","progress":41,"tokens_estimated":17,"eta_seconds":38}` | par fragment de texte généré (`eta_seconds` peut être `null`) |
| `waiting` | `{"messageId":42,"message":"Modèle indisponible, requête en attente, traitement automatique","retry_seconds":30}` | modèle local occupé ou injoignable ; jamais en mode `pro` |
| `done` | `{"messageId":42,"status":"done","content":"…","sources":[{"id":1,"title":"…","url":"…"}],"payload":[{"model":"local","messages":[…]}]}` — `payload` vaut `null` en mode `pro` ou sans appel local | terminal |
| `stopped` | `{"messageId":42,"status":"stopped","message":"Génération arrêtée.","content":"texte partiel","payload":[…]\|null}` | terminal |
| `error` | `{"messageId":42,"message":"…"}` | terminal |

Étapes (`stage`) réellement émises, avec leur `progress` figé :

| `stage` | Pipelines | `progress` émis |
|---|---|---|
| `planning` | `local` (et niveaux historiques) | `2` en `local` ; `5` sur le pipeline hérité `standard`/`deep` |
| `search` | `local` (et niveaux historiques) | `5 + 7×(tour−1)` ; `18` sur le pipeline hérité |
| `reading` | `local` (et niveaux historiques) | `7 + 7×(tour−1)` ; `25` sur le pipeline hérité |
| `assessment` | `local` uniquement | `10 + 7×(tour−1)` |
| `tools` | `assistant` | `5`, puis `10 + 5×n° d'outil` |
| `synthesis` | tous | `35` (`ChatStreamProgress::BASE_PROGRESS`) |

Le worker ajoute (ou remplace) systématiquement `eta_seconds` sur chaque trame `stage` : entier ≥ 0, plafonné à 300 s, et à 1800 s en `local` (ainsi que pour un ancien message `research` relancé) — `ChatStreamProgress::ETA_MAX_SECONDS_LOCAL`.

**Jamais émis** : l'étape `memory` pourtant citée dans le docblock de `ChatResearchService` (aucun `$emit('stage', ['stage' => 'memory'])`) ; comme **noms d'événements**, `ping`, `heartbeat`, `keepalive`, `close`, `progress`, `sources`, `meta`, `message` ; la sentinelle `[DONE]` d'OpenAI ; toute trame `data:` sans ligne `event:` ; les champs SSE `id:` et `retry:` ; et aucun code HTTP `204`/`304` sur un flux.

**Ordre d'une génération nominale** (mode `local`, niveau `local`) : `created` → `notice` → `stage(planning)` → `stage(search)` → `links` → `stage(reading)` → `stage(assessment)` → `stage(synthesis)` → `token`… → `done`. La séquence `search` → `links` → `reading` → `assessment` se répète à chaque tour (1 à 4), `links` n'apparaissant que si le tour a trouvé de nouvelles sources ; une conclusion `answer` au premier tour est acceptée (aucun tour supplémentaire imposé), et une décision `ask_user` termine par une `synthesis` de demande de précision. Sur une question dont la planification ne retient ni requête, ni requête produit, ni outil spécialisé — première question de la conversation comprise — la réponse est directe : `created` → `notice` → `stage(planning)` → `stage(synthesis)` → `token`… → `done`, sans `search`, `links`, `reading` ni `assessment`. Cette décision est journalisée par le worker (une ligne `Chat local : pipeline terminé` par génération, avec `research_decision`, les compteurs d'appels LLM, la durée et les volumes de contexte `context_total_chars`, `context_profile_chars`, `context_memory_chars` — jamais le contenu de la question ni du profil). En mode `pro` : `created` → `stage(synthesis)` → `token`… → `done`. En `assistant` : `created` → `notice` → `stage(tools)` (une ou plusieurs fois) → `stage(synthesis)` → `token`… → `done`, avec `sources` toujours vide.

**Trame de keep-alive** : ligne de commentaire, sans événement ni données, émise environ toutes les **5 s** (`ChatStreamRelay` : `heartbeatSeconds = 5`), y compris pendant l'émission de jetons :

```text
: keep-alive

```

**Cadence interne** : lecture du bus Valkey toutes les **200 ms** (`pollSeconds = 0.2`), contrôle de l'état en base toutes les **2 s** (`stateCheckSeconds = 2`). Les événements d'un message sont stockés dans une liste Valkey `chat:stream:{messageId}` avec un TTL de **600 s**.

**Durée maximale de la connexion : aucune.** Le flux tourne dans une boucle infinie avec `set_time_limit(0)` et aucun timeout applicatif. Il se termine uniquement sur : trame terminale (`done`, `error`, `stopped`), suppression de la ligne `chat_message` (le relais sort sans trame terminale), ou déconnexion du client (le relais s'arrête, la génération continue dans le worker). Il ne faut donc **pas** réutiliser l'hypothèse « coupure serveur à 300 s » des flux `GET /api/heating/stream` et `GET /api/solar/stream`. Cas particulier : un message passé en `stopped` alors qu'il était encore `pending` n'a pas de `finished_at`, le repli base refuse de le rendre terminal — le flux reste ouvert en keep-alive indéfiniment (voir les notes Android).

**Reprise du flux (rejouer le texte partiel)** : le bus est une **liste** (pas du pub/sub), lue à partir du curseur 0 à chaque connexion. Toute nouvelle connexion à `GET .../{messageId}/stream` rejoue donc *tous* les événements encore présents du message — `created`, `notice`, `stage`, `links`, puis chaque `token` — avant de suivre la suite en direct. Le texte déjà généré se reconstruit en concaténant `data.text` de chaque trame `token` reçue. Aucune trame « snapshot » ni champ de texte cumulé n'existe.

**Repli base** : si la liste Valkey a expiré (> 10 min) ou a été perdue, le relais lit `chat_message` toutes les 2 s et **synthétise** une trame terminale : `done` (`{"messageId","status":"done","content","sources","payload"}`), `error` (`{"messageId","message"}` avec la colonne `error`, ou `Erreur lors de la génération.` si vide), or `stopped` (`{"messageId","status":"stopped","message":"Génération arrêtée.","content","payload"}` seulement si `finished_at` est renseigné). Conséquence : après une reprise, un client peut recevoir les `token` du début, puis un `done` complet — sans garantie que `content` soit égal à la concaténation reçue.

### `GET /api/chat/priority-engines` — moteurs de recherche prioritaires

Renvoie la liste ordonnée des moteurs/domaines privilégiés par la recherche web du chat.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse** (`200`) :

```json
{
  "engines": ["wikipedia.org", "reddit.com"]
}
```

| Champ | Type | Description |
|---|---|---|
| `engines` | string[] | Liste stockée (`KeyValueKey::ChatPriorityEngines`), ré-indexée en tableau JSON. Si aucune valeur n'a jamais été enregistrée : `["wikipedia.org","reddit.com"]`. Peut être `[]` si l'administrateur a enregistré une liste vide. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |

**Notes Android** : lecture seule, aucune écriture n'est faite par cet appel. `engines` est toujours présent (jamais `null`), mais peut être vide.

### `PUT /api/chat/priority-engines` — régler les moteurs prioritaires

Remplace intégralement la liste des moteurs prioritaires.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `engines` | corps | string[] | oui | Tableau de **10 entrées maximum** (tableau vide accepté). Chaque entrée est passée en minuscules puis `trim()`, et doit correspondre à `^[a-z0-9_.-]{2,60}$` : nom de moteur SearXNG (`qwant`) ou domaine (`wikipedia.org`). Une entrée non-chaîne est convertie en chaîne vide et échoue donc en `422`. |

**Réponse** (`200`) :

```json
{
  "engines": ["wikipedia.org", "qwant", "lemonde.fr"]
}
```

| Champ | Type | Description |
|---|---|---|
| `engines` | string[] | Liste réellement enregistrée : minuscules, espaces retirés, **doublons supprimés** (première occurrence conservée), ordre de la requête préservé. |

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `400` | corps non vide mais JSON illisible (`json_decode`, profondeur 16) | `{"error":"JSON invalide."}` |
| `422` | `engines` absent, non-tableau, ou plus de 10 entrées | `{"error":"Champ \"engines\" requis (tableau de 10 entrées max)."}` |
| `422` | une entrée ne correspond pas à `^[a-z0-9_.-]{2,60}$` après normalisation | `{"error":"Entrée invalide (nom de moteur ou domaine, 2 à 60 caractères)."}` |

**Notes Android** : envoyer un tableau JSON, pas une chaîne. Un corps vide (requête sans body) équivaut à `{}` et déclenche le `422` « Champ engines requis ». Valider localement la longueur et le jeu de caractères pour éviter l'aller-retour. Aucune limite de rôle admin : tout compte `ROLE_VIEWER` peut modifier ce réglage global.

### `GET /api/chat/quota` — compteur d'usage du mode pro

Renvoie le cumul d'usage enregistré pour les générations en mode `pro` (API Mistral), comptabilisé par le backend.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse** (`200`) :

```json
{
  "mode": "pro",
  "requests": 184,
  "inputTokens": 412350,
  "outputTokens": 128740,
  "updatedAt": "2026-12-08T14:32:07+01:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `mode` | string | Constante littérale `"pro"` ajoutée par le contrôleur. Ce n'est pas le mode courant de l'utilisateur. |
| `requests` | int | Nombre de générations pro enregistrées (incrémenté seulement quand Mistral a renvoyé un `usage`). |
| `inputTokens` | int | Cumul des jetons de prompt. |
| `outputTokens` | int | Cumul des jetons de complétion. |
| `updatedAt` | string\|null | Date `DATE_ATOM` de la dernière écriture, `null` si le compteur n'a jamais été alimenté (les quatre autres champs valent alors `0`). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |

**Notes Android** : ce n'est **pas** un quota bloquant : aucune limite n'est appliquée côté serveur en fonction de ces valeurs, c'est un simple compteur d'affichage. `requests`, `inputTokens` et `outputTokens` peuvent dépasser `Int` : désérialiser en `Long`.

### `GET /api/chat/preferences` — mode Minichat par défaut de l'utilisateur

Renvoie le mode Minichat par défaut configuré pour l'utilisateur connecté, tel qu'affiché par la page web via Twig. Destiné aux clients natifs (minichat-cli, Android) qui n'ont pas accès au rendu HTML.

**Auth** : session seule.

**Paramètres** : aucun.

**Réponse** (`200`) :

```json
{
  "defaultMode": "local:deep",
  "configured": true,
  "modes": ["local:standard", "local:deep", "local:research", "local:assistant", "pro"],
  "labels": {
    "local:standard": "Recherche",
    "local:deep": "Réflexion",
    "local:research": "Investigation",
    "local:assistant": "Assistant",
    "pro": "Pro (Mistral, payant)"
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `defaultMode` | string | Sélection applicable à l'ouverture du Minichat : défaut configuré par l'admin, sinon `local:standard`. Toujours exploitable. |
| `configured` | bool | `true` si un défaut a été configuré pour cet utilisateur, `false` sinon (le client natif peut alors garder son dernier mode mémorisé). |
| `modes` | string[] | Sélections acceptées (`ChatDefaultModeService::SELECTIONS`). |
| `labels` | object | Libellés affichés, indexés par sélection (`ChatDefaultModeService::LABELS`). |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentification requise."}` |

### `POST /api/chat/conversations` — créer une conversation

Crée une conversation vide pour l'utilisateur connecté.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `title` | corps | string | non | Titre, `trim()`é. Absent, vide ou blanc → `"Nouvelle conversation"` (`ChatConversation::DEFAULT_TITLE`). Longueur maximale 200 caractères (`mb_strlen`) après `trim`. |

**Réponse** (`201`) :

```json
{
  "id": 57,
  "title": "Nouvelle conversation",
  "archived": false,
  "createdAt": "2026-12-08T14:32:07+01:00",
  "updatedAt": "2026-12-08T14:32:07+01:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | int | Identifiant de la conversation. |
| `title` | string | Titre enregistré (200 caractères max, tronqué par le service). |
| `archived` | bool | Toujours `false` à la création. |
| `createdAt` | string | Date de création (`DATE_ATOM`). |
| `updatedAt` | string | Date de dernière activité ; rafraîchie à chaque message ajouté. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `400` | corps non vide mais JSON illisible | `{"error":"JSON invalide."}` |
| `422` | titre de plus de 200 caractères | `{"error":"Titre trop long (200 caractères max)."}` |

**Notes Android** : effet de bord à connaître — au-delà de **10 conversations actives** (`ChatConversationService::MAX_ACTIVE_CONVERSATIONS`), le backend **archive automatiquement** la plus ancienne conversation active (jamais de suppression), sauf si une génération `pending`/`running` y est en cours. Après cet appel, recharger la liste pour voir l'archivage éventuel. Le titre peut être modifié par le backend plus tard (titre généré après le premier résumé) : ne pas le mettre en cache comme immuable.

### `GET /api/chat/conversations` — lister les conversations

Liste les conversations de l'utilisateur, actives par défaut, archivées sur demande.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `archived` | query | string | non | Seule la valeur exacte `1` renvoie les conversations archivées. Toute autre valeur (absente, `true`, `0`) renvoie les conversations actives. |

**Réponse** (`200`) :

```json
{
  "conversations": [
    {
      "id": 57,
      "title": "Entretien de la pompe à chaleur",
      "archived": false,
      "createdAt": "2026-12-08T14:32:07+01:00",
      "updatedAt": "2026-12-08T15:02:41+01:00",
      "lastMessagePreview": "L'entretien obligatoire de la pompe à chaleur a lieu tous les deux ans [1]."
    },
    {
      "id": 56,
      "title": "Nouvelle conversation",
      "archived": false,
      "createdAt": "2026-12-07T09:11:02+01:00",
      "updatedAt": "2026-12-07T09:11:02+01:00",
      "lastMessagePreview": null
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `conversations` | array | Au plus **20** éléments (`findActiveByUser`/`findArchivedByUser`), triés par `updatedAt` décroissant. Aucune pagination par curseur. |
| `conversations[].id` | int | Identifiant. |
| `conversations[].title` | string | Titre. |
| `conversations[].archived` | bool | État d'archivage. |
| `conversations[].createdAt` | string | Création (`DATE_ATOM`). |
| `conversations[].updatedAt` | string | Dernière activité (`DATE_ATOM`). |
| `conversations[].lastMessagePreview` | string\|null | 120 premiers caractères (`mb_substr`, **sans ellipsis**) du **dernier message** de la conversation, quel que soit son rôle ou son statut — un message assistant vide donne donc `""`. `null` si la conversation n'a aucun message. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |

**Notes Android** : deux listes distinctes côté client (actives / archivées) via `?archived=1`. `lastMessagePreview` peut être `null` **ou** chaîne vide : traiter les deux cas. La liste est bornée à 20 éléments sans indicateur de troncature : au-delà, les conversations les plus anciennes n'apparaissent pas dans l'onglet concerné.

### `GET /api/chat/conversations/{id}` — conversation et messages

Renvoie une conversation complète avec tous ses messages, du plus ancien au plus récent.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la conversation (route `\d+`). |

**Réponse** (`200`) :

```json
{
  "id": 57,
  "title": "Entretien de la pompe à chaleur",
  "archived": false,
  "createdAt": "2026-12-08T14:32:07+01:00",
  "updatedAt": "2026-12-08T15:02:41+01:00",
  "messages": [
    {
      "id": 4820,
      "role": "user",
      "content": "Tous les combien faut-il entretenir une pompe à chaleur ?",
      "mode": "local",
      "level": "standard",
      "sources": null,
      "payload": null,
      "status": "done",
      "error": null,
      "createdAt": "2026-12-08T15:01:58+01:00"
    },
    {
      "id": 4821,
      "role": "assistant",
      "content": "L'entretien obligatoire de la pompe à chaleur a lieu tous les deux ans [1].",
      "mode": "local",
      "level": "standard",
      "sources": [
        {
          "id": 1,
          "title": "Pompe à chaleur — entretien",
          "url": "https://www.service-public.fr/particuliers/vosdroits/F31656"
        }
      ],
      "payload": [
        {
          "model": "local",
          "messages": [
            {"role": "system", "content": "…profil et consignes…"},
            {"role": "user", "content": "Tous les combien faut-il entretenir une pompe à chaleur ?"}
          ],
          "max_tokens": 700,
          "temperature": 0.3,
          "stream": true,
          "cache_prompt": true
        }
      ],
      "status": "done",
      "error": null,
      "createdAt": "2026-12-08T15:01:58+01:00"
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `id`, `title`, `archived`, `createdAt`, `updatedAt` | — | Identiques à la forme « conversation » (voir liste). |
| `messages` | array | Tous les messages, triés par `id` croissant, sans pagination. |
| `messages[].id` | int | Identifiant du message (utilisé par `/retry`, `/stop` et `/stream`). |
| `messages[].role` | string | `user` ou `assistant` (`App\Enum\ChatMessageRole`). |
| `messages[].content` | string | Texte du message. Chaîne **vide** pour un message assistant encore `pending`/`running`, ou pour une génération qui n'a produit aucun jeton avant l'échec. |
| `messages[].mode` | string | `local` ou `pro`. |
| `messages[].level` | string | `standard`, `deep`, `research` ou `assistant`. |
| `messages[].sources` | array\|null | Sources web : `[{"id":int,"title":string,"url":string}]`. `null` pour un message `user`, pour un niveau `assistant`, ou tant qu'aucune source n'a été enregistrée. |
| `messages[].payload` | array\|null | Corps **exactement** envoyés au middleware LLM pendant la génération, dans l'ordre des appels : `[{"model":"local","messages":[{"role":"system","content":"…"},{"role":"user","content":"…"}],"max_tokens":int,"temperature":float,"stream":bool,"stream_options":{"include_usage":true},"cache_prompt":true,"level":"…"}]`. `null` pour un message `user`, en mode `pro`, pour une génération sans appel local, ou pour un message antérieur au champ. Une génération multi-tours (recherche, investigation, assistant) en contient plusieurs. |
| `messages[].status` | string | `pending`, `running`, `waiting`, `done`, `error`, `stopped`. |
| `messages[].error` | string\|null | Message d'erreur, ou le texte d'attente `Modèle indisponible, requête en attente, traitement automatique` quand le statut est `waiting`. `null` sinon. |
| `messages[].createdAt` | string | Création du message (`DATE_ATOM`). |

Champs présents en base mais **jamais sérialisés** : `summary`, `keywords` (réservés à la mémoire interne), `startedAt`, `finishedAt`, ainsi que le tableau de bord des étapes et la progression. `middleware_payload` (colonne JSON, ajoutée par `Version20261213150000`) est sérialisé sous le nom `payload`.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | `id` inexistant **ou** conversation d'un autre compte | `{"error":"Conversation introuvable."}` |

**Notes Android** : c'est l'appel de repli après une coupure de flux : statut réel, texte partiel persisté (`stopped`) ou définitif (`done`). Les valeurs `id` citées dans le texte (`[1]`, `[2]`…) renvoient à `sources[].id`, pas à l'index du tableau.

### `PATCH /api/chat/conversations/{id}/archive` — archiver ou désarchiver

Bascule l'indicateur `archived` d'une conversation.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la conversation (route `\d+`). |
| `archived` | corps | bool | oui | Doit être un booléen JSON strict (`true`/`false`). `"true"`, `1`, `null` sont refusés. |

**Réponse** (`200`) :

```json
{
  "id": 57,
  "title": "Entretien de la pompe à chaleur",
  "archived": true,
  "createdAt": "2026-12-08T14:32:07+01:00",
  "updatedAt": "2026-12-08T15:02:41+01:00"
}
```

| Champ | Type | Description |
|---|---|---|
| `id`, `title`, `createdAt`, `updatedAt` | — | Inchangés (l'archivage ne modifie pas `updatedAt`). |
| `archived` | bool | Valeur demandée. |

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `400` | corps non vide mais JSON illisible | `{"error":"JSON invalide."}` |
| `422` | `archived` absent ou non booléen | `{"error":"Champ \"archived\" requis (booléen)."}` |

**Notes Android** : le `404` est testé **avant** le décodage du corps : un identifiant inconnu donne toujours `404`, jamais `400`/`422`. Désarchiver une conversation non archivée réussit (`200`, idempotent).

### `DELETE /api/chat/conversations/{id}` — supprimer une conversation

Supprime définitivement une conversation et tous ses messages.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Identifiant de la conversation (route `\d+`). |

**Réponse** (`204`) : pas de contenu.

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `409` | un message assistant de la conversation est en `pending` ou `running` | `{"error":"Une génération est en cours dans cette conversation."}` |

**Notes Android** : le `409` ne couvre **pas** le statut `waiting` — une conversation dont la génération attend le modèle local est supprimable, ce qui annule de fait la relance automatique. Ne pas parser le corps d'un `204` (il est vide et le `Content-Type` n'est pas garanti JSON).

### `POST /api/chat/similar-conversations` — suggestions de conversations proches

Cherche, sans appel au LLM, les conversations passées dont les mots-clés recoupent un brouillon de question, pour proposer « cette question a déjà été posée ».

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `content` | corps | string | oui | Brouillon de question, 1 à 4000 caractères (`mb_strlen`). |
| `excludeConversationId` | corps | int | non | Conversation à exclure du résultat (la conversation courante). S'il est présent et non `null`, il doit être un **entier** ≥ 1 : `0`, une valeur négative, une chaîne ou un flottant (`1.0`) sont refusés. |

**Réponse** (`200`) :

```json
{
  "conversations": [
    {
      "id": 41,
      "title": "Entretien de la pompe à chaleur",
      "updatedAt": "2026-11-30T18:12:44+01:00",
      "score": 3
    },
    {
      "id": 39,
      "title": "Entretien chaudière fioul",
      "updatedAt": "2026-11-21T08:03:10+01:00",
      "score": 1
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `conversations` | array | Au plus **3** résultats, triés par `score` décroissant. Tableau vide si aucun mot significatif ou aucune correspondance. |
| `conversations[].id` | int | Identifiant de la conversation candidate. |
| `conversations[].title` | string | Titre courant de la conversation. |
| `conversations[].updatedAt` | string | Dernière activité (`DATE_ATOM`). |
| `conversations[].score` | int | Nombre de mots significatifs du brouillon présents dans les mots-clés du message assistant (comparaison normalisée : minuscules, accents pliés, pluriel naïf). Dédoublonné par conversation, meilleur score conservé. |

Règles de sélection (vérifiables) : mots de moins de 4 caractères et mots vides ignorés ; seules les conversations **non archivées** sont candidates ; il faut au moins un message assistant `done` porteur de `keywords` **et** d'un `summary` ; le bonus de récence de la mémoire n'est **pas** appliqué ici (score brut).

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `400` | corps non vide mais JSON illisible | `{"error":"JSON invalide."}` |
| `422` | `content` absent, vide ou de plus de 4000 caractères | `{"error":"Le contenu doit faire entre 1 et 4000 caractères."}` |
| `422` | `excludeConversationId` présent mais non entier positif | `{"error":"Champ \"excludeConversationId\" invalide (entier positif)."}` |

**Notes Android** : endpoint de frappe (débouncer côté client, par exemple 500 ms après la dernière touche). Un tableau vide est la réponse normale ; ne pas afficher d'erreur. Le score n'est pas un pourcentage.

### `POST /api/chat/conversations/{id}/messages` — envoyer un message sans flux

Crée le message utilisateur et le message assistant en attente, puis rend la main immédiatement (`202`) : la génération se fait dans un worker Messenger, indépendamment de la connexion.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Conversation cible (route `\d+`). |
| `content` | corps | string | oui | Question, 1 à 4000 caractères (`mb_strlen`). |
| `mode` | corps | string | non | `local` (défaut) ou `pro`. |
| `level` | corps | string | non | `standard` (défaut), `deep`, `research` ou `assistant`. Sans effet en mode `pro`. |
| `X-Push-Installation` | en-tête | string | non | Identité d'installation : exactement 64 hexadécimaux minuscules (`^[a-f0-9]{64}$`). Si elle correspond à un appareil **actif**, cet appareil reçoit une notification push en fin de génération (`Réponse prête.` en cas de succès). En-tête absent/mal formé/inconnu : aucune notification, aucune erreur. |

**Réponse** (`202`) :

```json
{
  "messageId": 4821,
  "status": "pending"
}
```

| Champ | Type | Description |
|---|---|---|
| `messageId` | int | Identifiant du message **assistant** créé (pas du message utilisateur). À utiliser pour `GET .../{messageId}/stream`, `/retry` et `/stop`. |
| `status` | string | Toujours `pending` à la réponse. |

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `400` | corps non vide mais JSON illisible | `{"error":"JSON invalide."}` |
| `422` | `content` de 0 caractère ou de plus de 4000 | `{"error":"Le contenu doit faire entre 1 et 4000 caractères."}` |
| `422` | `mode` hors `local`/`pro` | `{"error":"Mode invalide (local\|pro)."}` |
| `422` | `level` hors énumération | `{"error":"Niveau invalide (standard\|research\|assistant)."}` |
| `409` | un message assistant du compte est déjà `pending`, `running` ou `waiting` (toutes conversations) | `{"error":"Une réponse est déjà en cours de génération."}` |

**Notes Android** : aucun flux n'est renvoyé ici ; suivre l'avancement par `GET /api/chat/conversations/{id}` (sondage) ou en s'attachant à `GET .../{messageId}/stream`. Le `409` est un verrou **par compte** : après un envoi, l'application doit désactiver le bouton d'envoi tant que le message n'a pas atteint un statut terminal, y compris depuis un autre appareil. Un `mode: "pro"` n'entre jamais dans l'état `waiting`.

### `POST /api/chat/conversations/{id}/messages/stream` — envoyer un message en SSE

Variante streamée de l'envoi : mêmes validations et mêmes effets, mais la réponse est un flux `text/event-stream` qui relaie en direct les événements du worker. Quitter la page n'interrompt pas la génération.

**Auth** : session seule.

**Paramètres** : identiques à `POST /api/chat/conversations/{id}/messages` (`content`, `mode`, `level`, en-tête `X-Push-Installation`), plus `id` dans le chemin.

**Réponse** (`200`) : flux décrit en tête de section. Transcription abrégée (les trames `token` intermédiaires sont omises) d'une génération `local`/`standard` :

```text
event: created
data: {"messageId":4821}

event: stage
data: {"stage":"planning","message":"Planification des requêtes de recherche…","progress":5,"eta_seconds":74}

event: stage
data: {"stage":"search","message":"Recherche web (2 requête(s))…","progress":18,"eta_seconds":61}

event: links
data: {"links":[{"id":1,"title":"Pompe à chaleur — entretien","url":"https://www.service-public.fr/particuliers/vosdroits/F31656"}]}

event: stage
data: {"stage":"reading","message":"Lecture des pages trouvées…","progress":25,"eta_seconds":48}

event: stage
data: {"stage":"synthesis","message":"Analyse des sources et génération de la réponse…","progress":35,"eta_seconds":31}

event: token
data: {"text":"L'entretien","progress":36,"tokens_estimated":5,"eta_seconds":44}

event: token
data: {"text":" de la pompe à chaleur","progress":43,"tokens_estimated":40,"eta_seconds":31}

: keep-alive

event: token
data: {"text":" est obligatoire tous les deux ans [1].","progress":51,"tokens_estimated":80,"eta_seconds":19}

event: done
data: {"messageId":4821,"status":"done","content":"L'entretien de la pompe à chaleur est obligatoire tous les deux ans [1].","sources":[{"id":1,"title":"Pompe à chaleur — entretien","url":"https://www.service-public.fr/particuliers/vosdroits/F31656"}]}

```

| Événement | Contenu utile |
|---|---|
| `created` | `messageId` du message assistant : c'est l'identifiant à mémoriser pour `/stop`, `/retry` et la reprise. |
| `stage` | `stage`, `message` (libellé français prêt à afficher), `progress` (de 2 à 95), `eta_seconds`. |
| `links` | `links[]` : sources déjà consultées, à afficher avant la fin. |
| `token` | `text` à concaténer, plus `progress`, `tokens_estimated`, `eta_seconds` (nullable). |
| `waiting` | `message` + `retry_seconds` (30) : le modèle local est indisponible, la génération reprendra seule. |
| `done` | `content` intégral et `sources` définitives : remplacer le texte accumulé. |
| `stopped` | `content` partiel conservé, suite à un `/stop`. |
| `error` | `message` : échec définitif, le message passe en `error`. |

**Erreurs** (avant l'ouverture du flux, réponses JSON et non SSE) : mêmes conditions et mêmes corps que `POST /api/chat/conversations/{id}/messages`, avec les codes `401`, `403`, `404`, `400`, `422`, `409`.

**Notes Android** : la connexion peut être un `POST` avec corps JSON ; `okhttp-sse` accepte une `Request` non-GET (`EventSources.createFactory(client).newEventSource(request, listener)`), ajouter `Accept: text/event-stream`. Régler le `readTimeout` au-delà du keep-alive de 5 s (30 s suffisent), et **ne pas** compter sur une fermeture serveur : fermer soi-même l'`EventSource` sur `done`/`error`/`stopped`. La session doit rester valide pendant toute la génération (le verrou de session est libéré côté serveur, un autre appel API du même cookie ne bloque pas). Si l'application se déconnecte, la génération continue et le texte sera disponible via `GET /api/chat/conversations/{id}`.

### `POST /api/chat/conversations/{id}/messages/{messageId}/retry` — relancer une génération en erreur

Réinitialise un message assistant en `error` et relance sa génération, puis relaie le flux SSE.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Conversation (route `\d+`). |
| `messageId` | chemin | int | oui | Message **assistant** en `error` (route `\d+`). |
| `X-Push-Installation` | en-tête | string | non | Même sémantique que sur l'envoi : notification push de fin de génération. |

**Réponse** (`200`) : flux SSE identique à l'envoi. Extrait d'une relance en `local`/`standard` :

```text
event: created
data: {"messageId":4821}

event: stage
data: {"stage":"synthesis","message":"Réponse directe à partir de la conversation…","progress":35,"eta_seconds":22}

event: token
data: {"text":"Deux","progress":36,"tokens_estimated":4,"eta_seconds":18}

event: done
data: {"messageId":4821,"status":"done","content":"Deux fois par an.","sources":[]}

```

Comportement exact : `content`, `error`, `sources`, `started_at` et `finished_at` sont remis à zéro/vide, `status` repasse à `pending`, puis le job `GenerateChatReply` est redispatché. La question d'origine et le couple `mode`/`level` du message sont conservés : c'est le contenu du message utilisateur précédent qui est régénéré, aucun nouveau message n'est créé.

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `404` | `messageId` inconnu, d'une autre conversation, ou message `user` | `{"error":"Message introuvable."}` |
| `409` | statut du message différent de `error` | `{"error":"Seul un message en erreur peut être relancé."}` |
| `409` | le message n'est pas le **dernier** de la conversation | `{"error":"Seul le dernier message de la conversation peut être relancé."}` |
| `409` | un message assistant du compte est déjà `pending`, `running` ou `waiting` | `{"error":"Une réponse est déjà en cours de génération."}` |

**Notes Android** : relancer un message `stopped` est impossible (`409`) — il faut renvoyer la question. Après un `error`, le pipeline répond toujours à **la dernière** question de la conversation, d'où la restriction au dernier message.

### `POST /api/chat/conversations/{id}/messages/{messageId}/stop` — arrêter une génération

Demande l'arrêt d'une génération en cours. Réponse JSON immédiate, sans flux.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Conversation (route `\d+`). |
| `messageId` | chemin | int | oui | Message assistant en `pending`, `running` ou `waiting` (route `\d+`). |

**Réponse** (`200`) :

```json
{
  "status": "stopped"
}
```

| Champ | Type | Description |
|---|---|---|
| `status` | string | Toujours `"stopped"` : valeur posée immédiatement en base (le `content` partiel et `finished_at` sont écrits plus tard par le worker, à son prochain point d'émission). |

Séquence exacte : le statut passe à `stopped` en base **sans publier d'événement** ; le worker détecte l'annulation (lecture en base toutes les 16 émissions), persiste le texte partiel accumulé, renseigne `finished_at` et publie la trame `stopped` (`{"messageId","status":"stopped","message":"Génération arrêtée.","content":"…"}`) que reçoit le flux SSE attaché. Aucune notification push n'est envoyée pour un arrêt.

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `404` | `messageId` inconnu, d'une autre conversation, ou message `user` | `{"error":"Message introuvable."}` |
| `409` | statut déjà terminal (`done`, `error`, `stopped`) | `{"error":"La génération est déjà terminée."}` |

**Notes Android** : appel idempotent côté intention mais **pas** côté code : un second `/stop` renvoie `409` (le statut n'est plus dans `pending`/`running`/`waiting`). Le verrou de génération est libéré par le worker, pas par cet appel : un envoi immédiat peut encore recevoir `409` pendant quelques centaines de millisecondes. Ne pas fermer le flux SSE après le `200` : c'est la trame `stopped` qui porte le texte partiel définitif. Cas limite à couvrir côté client : si l'arrêt intervient avant le démarrage du worker, aucune trame `stopped` n'est publiée et un flux déjà ouvert reste en keep-alive — prévoir un délai maximum d'attente puis relire `GET /api/chat/conversations/{id}`.

### `GET /api/chat/conversations/{id}/messages/{messageId}/stream` — reprendre un flux en cours

Ré-attache un flux SSE à une génération **déjà lancée** (retour sur l'écran, rechargement, reprise réseau). Ne déclenche aucune génération.

**Auth** : session seule.

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `id` | chemin | int | oui | Conversation (route `\d+`). |
| `messageId` | chemin | int | oui | Message assistant en `pending`, `running` ou `waiting` (route `\d+`). |

**Réponse** (`200`) : flux SSE. Le bus étant une liste relue depuis le curseur 0, les événements déjà émis sont **rejoués** avant la suite en direct :

```text
event: created
data: {"messageId":4821}

event: stage
data: {"stage":"planning","message":"Planification des requêtes de recherche…","progress":5,"eta_seconds":74}

event: stage
data: {"stage":"search","message":"Recherche web (2 requête(s))…","progress":18,"eta_seconds":61}

event: links
data: {"links":[{"id":1,"title":"Pompe à chaleur — entretien","url":"https://www.service-public.fr/particuliers/vosdroits/F31656"}]}

event: token
data: {"text":"L'entretien","progress":36,"tokens_estimated":5,"eta_seconds":44}

event: token
data: {"text":" de la pompe à chaleur","progress":43,"tokens_estimated":40,"eta_seconds":31}

: keep-alive

event: token
data: {"text":" est obligatoire tous les deux ans [1].","progress":51,"tokens_estimated":80,"eta_seconds":19}

event: done
data: {"messageId":4821,"status":"done","content":"L'entretien de la pompe à chaleur est obligatoire tous les deux ans [1].","sources":[{"id":1,"title":"Pompe à chaleur — entretien","url":"https://www.service-public.fr/particuliers/vosdroits/F31656"}]}

```

| Élément | Description |
|---|---|
| Rejeu | `created`, `stage`, `links` et tous les `token` encore présents (TTL Valkey 600 s), dans l'ordre d'origine. Reconstruire le texte en concaténant `token.text` ; remplacer par `done.content` à la fin. |
| Repli base | Si les événements ont expiré ou sont perdus, une trame terminale est synthétisée depuis `chat_message` en ≤ 2 s : `done`, `error` (message de la colonne `error`) ou `stopped` (uniquement si `finished_at` est renseigné). |
| Message supprimé | Le relais s'arrête sans trame terminale : le flux se termine sans `done`/`error`/`stopped`. |

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `404` | conversation inexistante ou d'un autre compte | `{"error":"Conversation introuvable."}` |
| `404` | `messageId` inconnu, d'une autre conversation, ou message `user` | `{"error":"Message introuvable."}` |
| `409` | statut `done`, `error` ou `stopped` | `{"error":"Aucune génération en cours pour ce message."}` |

**Notes Android** : endpoint `GET`, donc utilisable directement avec un `EventSource` OkHttp sans corps. Un `409` signifie « déjà terminé » : basculer sur `GET /api/chat/conversations/{id}` pour l'état complet, ne pas réessayer en boucle. Prévoir un plafond d'attente côté client : un message bloqué en `pending` (worker mort avant le balayage des 30 min, ou arrêt prématuré sans `finished_at`) laisse le flux ouvert indéfiniment en keep-alive. Le rejeu peut produire un `done` complet sans que `content` corresponde à la concaténation des `token` reçus.

### `POST /api/chat/office/chat/completions` — complétions IA pour Euro-Office (alias `POST /api/chat/office/completions`)

Endpoint compatible OpenAI `chat/completions`, **non streamé**, destiné au plugin IA du serveur de documents Euro-Office (machine à machine). Hors session : authentification par jeton Bearer statique. Les deux chemins sont acceptés et strictement équivalents (`#[Route('/chat/completions')]` et `#[Route('/completions')]` sur le préfixe `/api/chat/office`).

**Auth** : publique (Bearer). En-tête `Authorization: Bearer <OFFICE_AI_TOKEN>`, comparé en temps constant. Ni session, ni CSRF, ni `ROLE_VIEWER` (route en `PUBLIC_ACCESS`).

**Paramètres** :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `Authorization` | en-tête | string | oui | `Bearer <jeton>`, insensible à la casse sur le mot-clé ; le jeton doit être exactement `OFFICE_AI_TOKEN`. |
| `messages` | corps | array | oui | Tableau non vide de messages OpenAI. Rôles conservés : `system`, `user`, `assistant`, `tool` ; tout autre rôle est ramené à `user`. Les entrées non-objet sont ignorées. |
| `messages[].content` | corps | string\|array | non | Chaîne, ou tableau de parties : seules les chaînes et les parties `{"type":"text","text":"…"}` sont conservées (jointes par `\n`), le multimédia est ignoré. Absent ou non textuel → chaîne vide. |
| `messages[].tool_calls` | corps | array | non | Transmis intacts pour un message `assistant` (boucle d'agent native). |
| `messages[].tool_call_id` | corps | string | non | Transmis tel quel pour un message `tool`. |
| `max_tokens` | corps | int | non | Borné à `[256, 4000]`, défaut `1500`. En mode pro, une marge de raisonnement de 8000 jetons est ajoutée au-dessus de cette valeur avant l'appel Mistral. |
| `temperature` | corps | float | non | Borné à `[0.0, 1.0]`, défaut `0.2`. |
| `model` | corps | string | non | Chaîne non vide, simplement **réémise** dans la réponse ; absent ou blanc → `"minichat"`. N'a aucun effet sur le modèle réellement appelé. |

Paramètres **ignorés** : `stream` (toujours une réponse JSON complète, jamais de SSE), `tools`, `tool_choice`, `top_p`, `n`, `stop`, `response_format`, `user`. Les valeurs non numériques de `max_tokens`/`temperature` retombent sur les valeurs par défaut.

**Réponse** (`200`) :

```json
{
  "id": "chatcmpl-minichat-9f1c4ab77d2e5b60",
  "object": "chat.completion",
  "created": 1765201927,
  "model": "minichat",
  "choices": [
    {
      "index": 0,
      "message": {
        "role": "assistant",
        "content": "Le paragraphe 3 annonce un délai de 15 jours pour la livraison."
      },
      "finish_reason": "stop"
    }
  ],
  "usage": {
    "prompt_tokens": 1234,
    "completion_tokens": 210
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `id` | string | `chatcmpl-minichat-` suivi de 16 hexadécimaux aléatoires. |
| `object` | string | Toujours `"chat.completion"`. |
| `created` | int | Epoch **secondes**. |
| `model` | string | Valeur `model` reçue, ou `"minichat"`. |
| `choices[0].index` | int | Toujours `0`. |
| `choices[0].message.role` | string | Toujours `"assistant"`. |
| `choices[0].message.content` | string | Texte généré. Peut être vide, ou contenir un message d'indisponibilité (voir plus bas). |
| `choices[0].message.tool_calls` | array | Présent **uniquement** si le backend pro a renvoyé des `tool_calls`. Absent sinon (pas de `null` explicite). |
| `choices[0].finish_reason` | string | `"tool_calls"` si `tool_calls` est présent, sinon `"stop"`. |
| `usage.prompt_tokens` / `usage.completion_tokens` | int | Réels en mode pro ; **`0`/`0`** en mode local (le middleware ne renvoie pas d'usage). |

Backend utilisé : valeur chaude `KeyValueKey::OfficeAiBackend` (`local` ou `pro`), sinon la variable d'environnement `OFFICE_AI_BACKEND` (défaut `local`). Un backend occupé ou indisponible **n'est jamais une erreur HTTP** : la réponse reste `200` avec un texte explicatif dans `content` — `Le Minichat local est occupé par une autre génération — réessaie dans un instant.`, `Le backend « local » du Minichat est indisponible (le mode pro peut être activé à chaud dans l'admin « Chat IA »). Détail : …` ou `Le backend « pro » du Minichat est indisponible. Détail : …`.

**Erreurs** (contrôlées dans cet ordre) :

| Code | Condition | Corps |
|---|---|---|
| `503` | `OFFICE_AI_TOKEN` vide (fonctionnalité non configurée) | `{"error":"Office AI completions are not configured."}` |
| `401` | en-tête `Authorization` absent, pas au format `Bearer <jeton>`, ou jeton différent | `{"error":"A valid Bearer token is required."}` — en-tête de réponse `WWW-Authenticate: Bearer` |
| `400` | corps vide ou non-objet JSON (`json_decode` ne renvoie pas un tableau) | `{"error":{"message":"Invalid JSON body."}}` |
| `400` | `messages` absent, vide, ou aucune entrée exploitable | `{"error":{"message":"Le champ « messages » est requis et ne peut pas être vide."}}` |

**Notes Android** : une application native n'a pas à appeler cet endpoint (il est réservé au serveur de documents). Si elle le fait pour diagnostic : forme d'erreur **différente** du reste de l'API (`error` est un objet `{message}` et non une chaîne) ; aucun en-tête de session ne doit être envoyé. Le proxy du document server tolère jusqu'à 10 min pour une requête pro (budget de raisonnement), donc prévoir un `readTimeout` très large si un client Android l'appelle directement.

## Caméra — ingestion des événements de mouvement

### `POST /api/camera/events` — événement de détection poussé par le client caméra

Endpoint utilisé par un client natif qui analyse **localement** les frames de sa propre caméra. Le serveur ne reçoit que le résultat de la détection : ni image, ni flux.

**Auth** : session + `X-CSRF-Token` + `ROLE_VIEWER` (`#[IsGranted('ROLE_VIEWER')]` + `#[IsCsrfTokenValid('api', tokenKey: 'X-CSRF-Token')]`, exactement comme `POST /api/camera/token`).

**Paramètres** (corps JSON, trois clés — toute clé supplémentaire est refusée) :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `camera` | corps | string | oui | Nom publié sur `/camera-ws`, non vide, ≤ 60 caractères. Identité stable de la caméra. |
| `detectedAt` | corps | string | oui | Horodatage ISO 8601 (`DATE_ATOM`). Refusé s'il dépasse l'heure serveur de plus de 300 s. |
| `confidence` | corps | float | oui | Entre `0` et `1` inclus. |

**Réponse** (`204`) : corps vide.

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | session absente ou `X-CSRF-Token` absent/invalide | `{"error":"Authentication required."}` |
| `403` | session valide sans `ROLE_VIEWER` | page d'erreur Symfony (HTML) |
| `400` | corps vide, non-objet ou JSON illisible | `{"error":"Malformed JSON body."}` |
| `422` | clé inconnue, `camera` vide ou > 60, `detectedAt` invalide ou trop futur, `confidence` hors [0, 1] | `{"error":"..."}` |
| `429` | plus de 10 événements en 60 s pour cette caméra | `{"error":"Rate limit exceeded."}` |

**Traitement** : limite de débit par caméra (`CameraEventRateLimiter`, fenêtre glissante Valkey de 60 s, clé `dashboard:camera:events:<sha1(camera)>:rate:v1`, 10 réservations), puis écriture de `KeyValueKey::CameraMotion` = map `{"<caméra>": {"detectedAt": "<ATOM>", "confidence": <float>}}`, bornée aux **20 caméras les plus récentes** (tri décroissant sur `detectedAt`). Le cache Valkey de la clé est invalidé par `KeyValueRepository::setValue()`, donc la source `camera_motion` voit l'événement immédiatement (le **balayage des règles**, lui, reste à la minute).

**Effet de bord côté règles** : une caméra n'est sélectionnable dans une règle qu'après son premier événement, parce que `NotificationRuleManager::prepare()` valide `condition.parameter` contre `definitions()['camera_motion']['parameters']`. Le front des règles n'a pas besoin d'être modifié : `assets/rule-status.js` rend `type`, `unit`, `operators` et `parameters` génériquement.

### Configuration TURN (coturn)

`POST /api/camera/token` renvoie un champ additif `iceServers` dès que ces variables sont renseignées :

| Variable | Rôle | Défaut |
|---|---|---|
| `CAMERA_TURN_URLS` | Liste d'URLs séparées par des virgules (`turn:hôte:3478?transport=udp,turn:hôte:3478?transport=tcp`) | vide = pas de TURN |
| `CAMERA_TURN_SECRET` | Secret partagé, identique à `--static-auth-secret` de coturn | vide = pas de TURN |
| `CAMERA_TURN_TTL` | Durée de validité des credentials éphémères, en secondes | `3600` |
| `CAMERA_TURN_REALM` | Realm coturn (défini dans `Docker/turn/.env.turn`, projet séparé sur le serveur public — voir `PRODUCTION_DEPLOYMENT.md`) | `dashboard` |
| `PUBLIC_IP` | IP publique du relais (`--external-ip`, `Docker/turn/.env.turn`) | obligatoire en production |

Les credentials suivent l'API REST TURN de coturn : `username = "<expiration unix>:<rôle>"`, `credential = base64(HMAC-SHA1(secret, username))`. Le champ reste absent tant que le secret est vide, ce qui préserve le comportement actuel des clients web.
