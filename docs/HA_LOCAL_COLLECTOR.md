# Collecteur Home Assistant local (ha-collector)

Généralisation du pattern solaire (voir [SOLAR_LOCAL_COLLECTOR.md](SOLAR_LOCAL_COLLECTOR.md))
aux données Home Assistant : passerelle Schneider Wiser, thermostats
connectés, actionneurs de chauffage — puis toute future intégration HA.

## Architecture

```text
Home Assistant 192.168.1.59:8123 (intégration Schneider Wiser, etc.)
   | REST /api/states (long-lived token, poll 30 s)
   v
ha-collector — serveur local 192.168.1.59 (~/docker/ha-collector)
   | HTTPS POST https://dendrijver.duckdns.org/api/home/states
   |   (Bearer HOME_PUSH_TOKEN, envoi sur changement ou toutes les 60 s)
   v
Dashboard Symfony (serveur public)
   -> HomeController::recordStates
      -> HeatingService::recordStates()
         -> key_value 'home'    : snapshot brut des entités (usage futur)
         -> key_value 'heating' : synthèse chauffage (widget tablette)
   -> SSE GET /api/heating/stream -> widget Chauffage de /tablet
```

- Aucun port du serveur home n'est exposé : le collecteur initie la seule
  connexion sortante, comme le solar-collector.
- Home Assistant est la couche d'abstraction : une nouvelle intégration HA
  apparaît dans `/api/states` et suffit ; il n'y a ni nouveau collecteur ni
  nouvel endpoint à créer. Les domaines poussés se règlent avec `DOMAINS`
  côté collecteur, les domaines synthétisés côté Symfony dans
  `HeatingService::HEATING_DOMAINS`.

## Configuration Symfony (distant)

| Variable | Rôle |
|---|---|
| `HOME_PUSH_TOKEN` | Token Bearer exigé par `POST /api/home/states` (vide = endpoint désactivé, 503) |

Aucune migration : les données vivent dans `key_value` (clés `home` et
`heating`), conformément à la convention du dépôt. Le payload accepté est
`{"states": [<états HA tels que renvoyés par /api/states, champs trimmed>]}` ;
chaque état doit porter un `entity_id` (avec domaine), un `state` et optionnellement
des `attributes` (500 états maximum par push).

## Widget tablette / SSE

Le widget Chauffage de `/tablet` (une ligne par entité `climate.` : pièce,
température mesurée → consigne, « En chauffe » quand `hvac_action=heating`)
est rendu côté serveur au chargement puis mis à jour par le flux
server-sent events `GET /api/heating/stream` (même firewall ROLE_VIEWER que
les autres endpoints de lecture, événement `heating`, keep-alive 60 s,
recyclage de connexion 5 min). Dès qu'un actionneur est en chauffe
(`hvac_action=heating`), le widget porte le bord animé d'alerte
(`data-state="alert"`, comme le widget chauffe-eau). Le code partagé avec le
flux solaire vit dans `App\Service\AbstractKeyValueStream`.

## Installation du collecteur (serveur home)

```sh
# sur DELL-SERVER-HOME
mkdir -p ~/docker/ha-collector/secrets
# copier collector.py, Dockerfile, compose.yml depuis le dépôt
cp ha-collector.env.example secrets/ha-collector.env   # puis éditer, chmod 600
docker compose up -d --build
docker compose logs -f ha-collector
```

Le token Home Assistant se crée dans HA : Profil utilisateur → Sécurité →
Jetons d'accès de longue durée. Le `HOME_PUSH_TOKEN` doit être identique à la
variable Symfony de production (voir `scripts/add-prod-env.sh`,
`docs/PRODUCTION_DEPLOYMENT.md`).

## Ajouter une future intégration HA

1. Vérifier dans HA que les entités apparaissent (ex. `sensor.*`).
2. Côté collecteur : `DOMAINS=climate,sensor,binary_sensor` dans
   `secrets/ha-collector.env`, `docker compose up -d` (le snapshot brut `home`
   les stocke immédiatement).
3. Côté Symfony si une synthèse/widget est voulue : étendre
   `HeatingService` (ou un nouveau service dédié) avec le domaine, puis un
   événement SSE supplémentaire via `AbstractKeyValueStream` si nécessaire.

## Tests

- PHPUnit : `HomeControllerTest` (401/503/400/202, lecture `/api/heating`),
  `HeatingServiceTest` (snapshot + synthèse), `HeatingStreamControllerTest`
  (SSE), `ReadApiControllerTest` étendu.
- E2E Playwright : `e2e/tests/heating.spec.js` (rejet sans token, push 202,
  mise à jour du widget par SSE, contenu de l'événement `heating`).
