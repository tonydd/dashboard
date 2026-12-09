# Mise en service de l'application caméra Android — guide d'exploitation

Guide pas-à-pas pour déployer la brique caméra (backend + relais TURN) et valider l'application
Android `watchdog` sur appareils réels.

| Champ | Valeur |
|---|---|
| Rédigé le | 2026-12-09 |
| Application | dépôt `watchdog` (Kotlin, minSdk 26, targetSdk 36) |
| Backend | ce dépôt, branche `feat/camera-motion-events` |
| Contrats de référence | [CAMERA_WEBSERVICE.md](CAMERA_WEBSERVICE.md), [API_BACKEND.md](API_BACKEND.md) |
| Infrastructure | [PRODUCTION_DEPLOYMENT.md](PRODUCTION_DEPLOYMENT.md), [ARCHITECTURE.md](ARCHITECTURE.md) |

## Vue d'ensemble

| Phase | Où | Bloquant pour |
|---|---|---|
| 1. Committer et pousser la branche | poste de dev | tout le reste |
| 2. Déployer l'API | serveur public | app (login, jeton, événements) |
| 3. Vérifier l'endpoint d'ingestion | poste de dev | règles de notification |
| 4. Déployer coturn + ouvrir 3 règles | serveur public | flux en 4G/NAT strict seulement |
| 5. Brancher Symfony sur TURN | `.env` chiffré | idem |
| 6-7. Installer et configurer l'app | téléphones | validation |
| 8. Valider à deux appareils | téléphones | recette |
| 9. Créer la règle de notification | navigateur | Web Push mouvement |

Les phases 1 à 3 sont le socle : sans elles l'app ne se connecte pas. Les phases 4-5 sont
**optionnelles au démarrage** — sans TURN, l'app fonctionne en STUN public, comme le client web.

Aucune migration de base n'est nécessaire : la source `camera_motion` réutilise la table `key_value`
et `KeyValueKey::CameraMotion` n'est qu'une valeur d'énumération.

---

## 1. Committer et pousser la branche backend

```bash
cd ~/Workspace/dashboard
git switch feat/camera-motion-events
git status --short
git diff
git add symfony/src symfony/tests symfony/config docs Docker/turn compose.prod.yml
git status --short          # vérifier que .vibe/, .github/skills/ et ARCHITECTURE.md restent dehors
git commit -m "Camera : ingestion des événements de mouvement et credentials TURN"
git push -u origin feat/camera-motion-events
```

`docs/ARCHITECTURE.md` contient une modification personnelle non commitée : la laisser hors de ce
commit (ou la committer séparément).

Contenu attendu du commit : 3 contrôleurs/services nouveaux (`CameraEventController`,
`CameraEventRateLimiter`, `TurnCredentialService`), 2 fichiers de tests, la source `camera_motion`
dans `NotificationSources`, le champ `iceServers` dans `CameraController`, `Docker/turn/`, et les
trois docs.

## 2. Déployer l'API sur le serveur public

```bash
ssh deploy@217.154.14.130
cd ~/dashboard                                  # adapter au chemin réel du checkout serveur
git fetch origin && git switch feat/camera-motion-events
./scripts/deploy-prod.sh feat/camera-motion-events
```

Le script clone la branche, reconstruit `php / scheduler / messenger / webcam-ws`, applique les
migrations (`camera_event`, puis `webm_path` / `webm_bytes`) et redémarre les services.

Contrôle :

```bash
docker compose -p dashboard-prod ps
curl -s https://<domaine>/api/session | head -c 120   # 200 + csrfToken
```

## 3. Vérifier l'endpoint d'ingestion

```bash
J=/tmp/cj; rm -f "$J"
curl -s -c "$J" https://<domaine>/api/session > /tmp/sess
CSRF=$(python3 -c 'import json;print(json.load(open("/tmp/sess"))["csrfToken"])')
curl -s -b "$J" -c "$J" -X POST https://<domaine>/api/login \
  -H 'Content-Type: application/json' \
  -d '{"username":"<toi>","password":"<mdp>","trustDevice":true,"deviceName":"curl"}'
curl -s -o /dev/null -w '%{http_code}\n' -b "$J" -X POST https://<domaine>/api/camera/events \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{"camera":"Cam-Test","detectedAt":"'"$(date -u +%Y-%m-%dT%H:%M:%SZ)"'","confidence":0.5}'
# attendu : 204
curl -s -b "$J" https://<domaine>/api/push/sources | python3 -m json.tool | grep -A4 camera_motion
# attendu : source "camera_motion" avec le paramètre Cam-Test
```

Contrôle de non-régression dans le navigateur : `/camera`, `/camera-node` et `/notifications`
doivent se comporter comme avant. Le champ `token` de `/api/camera/token` est inchangé ;
`iceServers` reste absent tant que la phase 5 n'est pas faite.

## 3.1 Vérifier le volume des clichés et des clips

Le déploiement crée automatiquement le volume nommé `camera_media` (monté sur
`/srv/camera-media` pour `php` et pour `messenger`) et `scripts/deploy-prod.sh` applique les migrations
`camera_event`. À contrôler une fois :

```bash
cd /srv/dashboard   # répertoire de clone utilisé par le déploiement
docker compose -f compose.prod.yml exec php sh -lc \
  'ls -ld /srv/camera-media && php bin/console doctrine:migrations:status --env=prod | tail -5'
# attendu : répertoire www-data:www-data et migrations Version20261209120000 / Version20261209160000 appliquées
# l'image php embarque ffmpeg : la conversion WebM en dépend
docker compose -f compose.prod.yml exec php ffmpeg -version | head -1
```

Un cliché de test, puis sa relecture :

```bash
curl -s -b "$J" -X POST https://<domaine>/api/camera/events \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{"camera":"Cam-Test","detectedAt":"'"$(date -u +%Y-%m-%dT%H:%M:%SZ)"'","confidence":0.5,"snapshot":"'"$(base64 -w0 snap.jpg)"'"}'
# attendu : 201 {"id":1,"snapshot":true}
curl -s -o /dev/null -w '%{http_code}\n' -b "$J" https://<domaine>/api/camera/events/1/snapshot.jpg
# attendu : 200
```

Puis ouvrir `/camera/events` dans le navigateur : l'incident doit apparaître avec sa vignette, et le
lecteur doit lire le clip dès que l'application a téléversé son MP4 (204 côté API). Quelques secondes
plus tard, le worker de conversion remplace le MP4 par un WebM : le journal du service `messenger`
doit rester silencieux, et `/ornithorynque/camera-events` doit afficher la pastille « WebM ».

```bash
docker compose -f compose.prod.yml logs --since=10m messenger | tail -20
docker compose -f compose.prod.yml exec php sh -lc 'ls -R /srv/camera-media | tail -10'
# attendu : <id>-snapshot.jpg et <id>-clip.webm, sans <id>-clip.mp4 résiduel
```

## 4. Déployer coturn et ouvrir les ports

Le relais tourne **sur le serveur public**, dans son propre projet Compose (jamais dans
`compose.prod.yml`, jamais derrière Caddy, jamais sur le serveur home : l'autossh ne transporte que
du TCP alors que TURN relaie de l'UDP).

```bash
# sur le serveur public
mkdir -p ~/turn
scp -r <poste>:~/Workspace/dashboard/Docker/turn/* ~/turn/
cd ~/turn
cp .env.turn.example .env.turn && chmod 600 .env.turn
# renseigner PUBLIC_IP=217.154.14.130 et CAMERA_TURN_SECRET="$(openssl rand -hex 32)"
docker compose --env-file .env.turn -f compose.yml up -d
docker compose --env-file .env.turn -f compose.yml logs -f
```

Pare-feu — **trois règles** (les plages sont acceptées côté IONOS comme dans `ufw`) :

| Règle | Protocole | Ports |
|---|---|---|
| TURN | UDP | `3478` |
| TURN repli | TCP | `3478` |
| Relais | UDP | `49160-49199` |

Vérification du relais, avec un credential calculé exactement comme Symfony le fait :

```bash
U="$(date -d '+1 hour' +%s):test"
P="$(printf '%s' "$U" | openssl dgst -sha1 -hmac "$CAMERA_TURN_SECRET" -binary | base64)"
turnutils_uclient -v -u "$U" -w "$P" -p 3478 217.154.14.130
```

Attendu : allocation acceptée et adresse de relais attribuée. Un `401` signifie que le secret de
`.env.turn` diffère de celui de l'environnement Symfony.

## 5. Brancher Symfony sur TURN

Dans le `.env` Symfony de l'archive GPG (jamais dans `.env.compose.prod`), puis redémarrer `php` :

```dotenv
CAMERA_TURN_URLS=turn:217.154.14.130:3478?transport=udp,turn:217.154.14.130:3478?transport=tcp
CAMERA_TURN_SECRET=<le même secret que .env.turn>
CAMERA_TURN_TTL=3600
```

```bash
curl -s -b "$J" -X POST https://<domaine>/api/camera/token \
  -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" -d '{"role":"viewer"}' \
  | python3 -m json.tool
# attendu : token + expiresAt (entier) + iceServers[{urls, username, credential}]
```

## 6. Installer l'application

APK de debug : `watchdog/app/build/outputs/apk/debug/app-debug.apk`
(`applicationId` `com.anthony.watchdog.debug`, 61,8 Mo, bibliothèques WebRTC incluses).

```bash
adb install -r app/build/outputs/apk/debug/app-debug.apk
# ou copier le fichier sur le téléphone (USB, Nextcloud)
```

### Téléchargement public

Apache sert aussi l'APK en statique depuis le volume `apk_media` (route `/apk`, sans passage par
PHP) :

```text
https://<domaine>/apk/watchdog-debug.apk
```

Le binaire n'est pas versionné : le volume est le seul exemplaire servi, et `/apk/...` répond `404`
tant qu'il est vide. Publication depuis le poste de développement :

```bash
ssh deploy@217.154.14.130 \
  "docker run --rm -i --entrypoint sh -v dashboard-prod_apk_media:/srv/apk caddy:2-alpine \
     -c 'cat > /srv/apk/watchdog-debug.apk'" \
  < app/build/outputs/apk/debug/app-debug.apk
```

Le volume survit aux redéploiements : une nouvelle publication n'est nécessaire qu'après un
changement de l'application. Vérifier ensuite la taille annoncée et le type servi :

```bash
curl -sI https://<domaine>/apk/watchdog-debug.apk | grep -iE 'HTTP/|content-length|content-type'
# attendu : 200, 61821003, application/vnd.android.package-archive
```

Le build de release n'est pas signé pour l'instant : c'est un `keystore` à créer plus tard (voir
§ 11). Pour produire à nouveau l'APK :

```bash
cd ~/Workspace/watchdog
JAVA_HOME=<jdk17-ou-21> ANDROID_HOME=<sdk-36> ./gradlew :app:assembleDebug
```

## 7. Configurer l'application

Sur chaque téléphone :

1. **Réglages** → adresse du serveur (`https://<domaine>`, l'origine qui sert aussi `/camera-ws`) →
   identifiant + mot de passe → *Se connecter*. Attendu : « Connecté. Appareil de confiance
   enregistré (10 ans) ». Le mot de passe n'est pas conservé, seul le cookie l'est (chiffré).
2. Nom publié : `Cam-Cuisine` par exemple. Laissé vide, il est généré (`Cam-xxxx`) **et persisté** :
   c'est l'identité utilisée par les règles de notification.
3. Caméra avant/arrière selon le support.
4. Détection de mouvement : activer si voulu (seuils par défaut 3 % et 8 s).
5. **Nœud caméra** → *Démarrer*, puis accepter la permission caméra et, sur Android 13+, les
   notifications.

## 8. Valider à deux appareils

Idéalement un **Android 8** pour le nœud (cible minimale) et un appareil récent pour le viewer.

| # | Test | Résultat attendu |
|---|---|---|
| 1 | Le nœud publie, le viewer regarde | flux affiché en < 10 s |
| 2 | `/camera` web depuis un PC | la caméra apparaît `●` et s'affiche |
| 3 | Écran éteint 30 min sur le nœud | flux toujours disponible, notification persistante visible |
| 4 | Mode avion 30 s sur le nœud | reconnexion automatique ≤ 10 s, jeton neuf à chaque tentative |
| 5 | Redémarrage du serveur de signalisation | reprise sans action, aucun identifiant conservé |
| 6 | Deuxième téléphone avec le **même nom** | l'ancien affiche « Nom repris par un autre appareil » et s'arrête |
| 7 | `kill -9` de l'app du nœud | la caméra disparaît de la liste du viewer en ≤ 130 s |
| 8 | Agiter la main | notification locale immédiate |
| 9 | Scène statique 10 min / allumer une lampe | aucun événement |
| 10 | Deux appareils en 4G (NAT strict) | le flux passe, relayé par TURN |

Logs utiles côté téléphone :

```bash
adb logcat -s SignalingClient PublisherSession ViewerSession MotionProcessor NodeController MotionReporter
```

## 9. Créer la règle de notification

La caméra n'est sélectionnable dans une règle **qu'après son premier événement** (la validation
s'appuie sur `definitions()['camera_motion']['parameters']`). Donc : provoquer un mouvement, puis
`/notifications` → nouvelle règle → source « Détection de mouvement » → caméra → opérateur `eq` →
seuil `true`.

Le balayage des règles tourne chaque minute : le Web Push arrive en **≤ ~2 min**. C'est une alerte
« il s'est passé quelque chose », pas un déclencheur temps réel — la notification locale du
téléphone caméra reste la seule alerte immédiate.

## 10. Dépannage

| Symptôme | Cause probable | Action |
|---|---|---|
| « Session expirée » en boucle | cookie d'appareil révoqué | se reconnecter ; vérifier l'appareil dans l'admin des appareils de confiance |
| Reconnexion sans fin | `403` sur `/api/camera/token` (CSRF) ou réseau | vérifier l'heure du téléphone et l'URL (origine qui sert `/camera-ws`) |
| Flux noir côté viewer | piste non reçue, ICE incomplet | logs `ViewerSession`, tester d'abord sans TURN |
| Fonctionne en LAN, échoue en 4G | aucun relais | 3 règles pare-feu ouvertes, `CAMERA_TURN_SECRET` identique des deux côtés, `--external-ip` correct |
| Aucune détection | permission caméra, ou garde-fou de coût | écran Nœud : « Détection : suspendue (appareil lent) » |
| `429` sur `/api/camera/events` | mouvement continu > 10/min | comportement normal, l'app abandonne silencieusement |
| Le nœud repart seul après reboot ? | impossible depuis Android 14 | rouvrir l'app (pas de `BootReceiver`, par conception) |

## 11. Suite (non bloquant)

- `git init` dans `watchdog` + premier commit, puis CI : `assembleDebug`, `testDebugUnitTest`, `lintDebug`.
- Signature release (`keystore.properties` hors dépôt) pour distribuer sans câble.
- Historique brut des mouvements (`camera_motion_event`) si des statistiques sont souhaitées
  au-delà des 20 dernières caméras.
- `turns:` sur 5349 (certificat + sous-domaine `turn.<domaine>`) si des réseaux bloquent l'UDP.

## Annexe — repères

| Élément | Valeur |
|---|---|
| Endpoint d'ingestion | `POST /api/camera/events` (`ROLE_VIEWER` + `X-CSRF-Token`) → `204`, `400`, `422`, `429` |
| Clé de stockage | `key_value.camera_motion`, map bornée à 20 caméras |
| Limite de débit | 10 événements / 60 s **par caméra**, clé `dashboard:camera:events:<sha1>:rate:v1` |
| Source de règle | `camera_motion` (booléen, `eq`, fraîcheur 120 s, `subject` unique par événement) |
| Jeton de signalisation | `POST /api/camera/token` → `token`, `expiresAt` (entier), `iceServers` (si TURN configuré) |
| Signalisation | `wss://<domaine>/camera-ws` (relais SDP/ICE uniquement, durée serveur : ping 30 s, silence 120 s) |
| TURN | `Docker/turn/`, UDP 3478 + TCP 3478 + UDP 49160-49199, credentials HMAC-SHA1 éphémères |
| App — modules | `signaling/`, `webrtc/`, `motion/`, `service/`, `viewer/`, `api/`, `auth/`, `core/`, `ui/` |
