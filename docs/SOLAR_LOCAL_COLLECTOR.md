# Collecte solaire locale (micro-onduleur Tuya SP800)

Remplacement progressif du polling API Tuya Cloud par une collecte 100 % locale.

## Architecture

```text
Micro-onduleur 192.168.1.24 (Tuya local 3.5, TCP 6668)
   | TinyTuya (poll 2 s)
   v
Collecteur Python — serveur local 192.168.1.59 (~/docker/solar-collector)
   |-- MQTT local (Mosquitto, ~/docker/mosquitto) : home/solar/inverter/state
   |     + MQTT Discovery -> Home Assistant (11 capteurs solar_inverter_*)
   |-- HTTPS POST https://<domaine>/api/solar/measurements (Bearer SOLAR_PUSH_TOKEN)
   v
Dashboard Symfony (serveur distant) : SolarController::recordMeasurement
   -> SolarService::recordProduction() -> solar_stat + key_value
```

- MQTT reste l'interface locale (Home Assistant) ; Symfony est alimenté par
  le push HTTP authentifié (pas d'accès réseau entrant nécessaire côté local).
- Le chemin historique API Tuya Cloud (`SolarService::update`, message
  `SolarMessage`) est conservé comme repli : il est désactivé en production
  avec `SOLAR_CLOUD_ENABLED=false`.

## Configuration Symfony (distant)

| Variable | Rôle |
|---|---|
| `SOLAR_PUSH_TOKEN` | Token Bearer exigé par `POST /api/solar/measurements` (vide = endpoint désactivé, 503) |
| `SOLAR_CLOUD_ENABLED` | `false` pour couper le polling cloud (défaut `true`, comportement historique) |

Unités : `solar_stat.production` est en **watts** (puissance AC, DP `out_power`).
La migration `Version20261201140000` convertit les anciennes lignes brutes du
cloud (÷100). Le front lit directement les watts.

Le collecteur signale immédiatement les transitions de disponibilité et
envoie les mesures si `ac_power` change ou toutes les 60 s. Une lecture
valide de 0 W reste une mesure ; sans réponse ou sans puissance AC valide,
l'onduleur est indisponible, sans inventer de zéro. Home Assistant reçoit
`offline` sur le topic MQTT de disponibilité et le dashboard affiche
« Indisponible ». Les lectures reprennent périodiquement et le retour est
signalé. Le dashboard reçoit les mesures courantes même hors de la fenêtre
solaire, mais l'historique `solar_stat` reste limité à cette fenêtre.
Les anciens payloads sans `available` gardent leur comportement historique.

## Diffusion vers le front (SSE)

Le widget solaire de la page tablette ne poll plus `/api/solar` : il
s'abonne au flux server-sent events `GET /api/solar/stream` (même firewall
ROLE_VIEWER que les autres endpoints de lecture). Le serveur lit la valeur
stockée dans `key_value` toutes les 2 s (`App\Service\SolarStream`) et pousse
un événement `solar` à chaque changement ; une ligne de commentaire
keep-alive est envoyée après 60 s sans changement (la durée max entre deux
push du collecteur). La connexion est recyclée au bout de 5 min (l'`EventSource` du navigateur
reconnecte tout seul). En dev, le serveur built-in PHP a besoin de
`PHP_CLI_SERVER_WORKERS` (défini dans `compose.yml`) pour ne pas bloquer les
autres requêtes pendant le flux.

## Exploitation

- Collecteur : voir `~/docker/solar-collector/README.md` sur le serveur local.
- Broker : `~/docker/mosquitto` (LAN-only, auth `collector` / `homeassistant` /
  `symfony` avec ACL ; le compte `symfony` a un accès en lecture seule sur
  `home/solar/#` si une consommation MQTT directe est un jour souhaitée).
- Le mot de passe MQTT `symfony` est dans
  `~/docker/mosquitto/secrets/symfony_mqtt_password` (0600) sur le serveur local.

## Tests réalisés (1er décembre 2026)

- Lecture locale TinyTuya 3.5 : validée (1 lecture, puis 30+ sans erreur).
- Cadence 2 s : 122 lectures/4 min, 0 erreur, 0 dépassement, ~330 ms/requête.
- Service Docker : redémarrage propre, availability MQTT online/offline (LWT).
- Mosquitto : auth obligatoire (anonyme refusé), ACL write/read vérifiées.
- Home Assistant : intégration MQTT (broker `192.168.1.59:1883`), 11 entités
  créées par discovery et alimentées en direct.
- Endpoint Symfony : 401 sans token, 400 payload invalide, 202 + ligne en base
  avec token (test dev), suite PHPUnit verte (97 tests).
