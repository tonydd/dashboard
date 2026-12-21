# Webservice caméra — jeton HTTP et serveur de signalisation WebSocket

Documentation destinée à un client non navigateur (application Android) qui veut
**publier** la caméra d'un appareil ou **regarder** la caméra d'un autre appareil.

Le service est en deux parties :

| Partie | Rôle | Implémentation |
|---|---|---|
| `POST /api/camera/token` | délivre un jeton court (300 s) autorisant une connexion WebSocket | `symfony/src/Controller/CameraController.php:41`, `symfony/src/Service/CameraTokenService.php` |
| WebSocket `/camera-ws` | relaie uniquement la signalisation SDP/ICE ; **la vidéo ne passe jamais par le serveur** | `symfony/src/Command/CameraSignalingCommand.php` (`app:camera:ws`) |

Le média circule en peer-to-peer (WebRTC), chiffré de bout en bout. Le serveur
n'est qu'un relais d'offres, de réponses et de candidats ICE, plus un annuaire
des caméras disponibles.

## 1. Obtenir un jeton de signalisation

### `POST /api/camera/token`

**Auth** : session (`ROLE_VIEWER`, donc n'importe quel compte du dashboard) +
en-tête `X-CSRF-Token` fourni par `GET /api/session`.

**Paramètres** (corps JSON) :

| Nom | Emplacement | Type | Obligatoire | Description |
|---|---|---|---|---|
| `role` | body | `string` | oui | `"publisher"` (appareil qui partage sa caméra) ou `"viewer"` (appareil qui regarde) |

**Réponse `200`** :

```json
{
  "token": "eyJyb2xlIjoidmlld2VyIiwiZXhwIjoxNzY1NDI4MTQwfQ==.3f9c1c0b8a5d4f6e9a2b7c1d0e4f8a6b3c5d7e9f1a2b4c6d8e0f2a4b6c8d0e2f",
  "expiresAt": 1765428140,
  "iceServers": [
    {
      "urls": ["turn:turn.exemple.fr:3478?transport=udp", "turn:turn.exemple.fr:3478?transport=tcp"],
      "username": "1765428140:viewer",
      "credential": "0mQ0m8x1yqZ0mK0y1s3T4pQ9kR0="
    }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `token` | `string` | `<base64(JSON)>.<HMAC-SHA256 hexadécimal>` ; JSON = `{"role":"...","exp":<unix>}`, signé avec le secret applicatif. À envoyer tel quel dans la query string (voir encodage plus bas). |
| `expiresAt` | `int` | Expiration du jeton, timestamp Unix **secondes** (TTL 300 s). |
| `iceServers` | `array`\|absent | Serveurs ICE à passer tels quels à `RTCPeerConnection` (ou `PeerConnection.RTCConfiguration`). Absent tant que `CAMERA_TURN_URLS` / `CAMERA_TURN_SECRET` ne sont pas configurés côté serveur : le client doit alors se rabattre sur ses STUN publics. |

**Erreurs** :

| Code | Condition | Corps |
|---|---|---|
| `401` | pas de session | `{"error":"Authentication required."}` |
| `403` | en-tête `X-CSRF-Token` absent ou invalide | page d'erreur Symfony (403) |
| `400` | corps vide ou JSON invalide | `{"error":"A JSON object with a role value is required."}` |
| `422` | `role` absent ou différent de `publisher`/`viewer` | `{"error":"role must be 'publisher' or 'viewer'."}` |

Remarques Android :

- Le jeton n'est **pas** un cookie : la connexion WebSocket est authentifiée par
  ce jeton uniquement. La session HTTP n'est donc nécessaire qu'au moment de
  l'émission.
- La partie base64 est l'encodage standard : elle peut contenir `+`, `/` et `=`.
  Il faut la passer par un encodage `application/x-www-form-urlencoded` (ou
  `Uri.encode`) dans la query string, sinon la signature est tronquée et le
  serveur refuse la connexion.
- Demander un nouveau jeton à chaque (re)connexion : 300 s de validité seulement.
- `iceServers` contient au plus une entrée TURN (coturn) et se place **derrière** les STUN du
  client : le pair-to-pair direct reste prioritaire et TURN ne sert que de secours (relais
  consommateur de bande passante). Les credentials sont éphémères (`username` =
  `<expiration unix>:<rôle>`, `credential` = `base64(HMAC-SHA1(secret, username))`) et suivent la
  TTL `CAMERA_TURN_TTL` (3600 s par défaut) : les régénérer à chaque nouvelle connexion.
- Le champ est **additif** : absent tant que le serveur n'a pas de coturn, il laisse les deux
  clients (`symfony/assets/camera.js` côté web, application Android) sur leurs STUN publics.
  Quand il est présent, `camera.js` le passe tel quel à chaque `RTCPeerConnection` ; les
  credentials étant éphémères, ils sont relus en même temps que le jeton, donc à chaque
  (re)connexion. Aucune `iceTransportPolicy` n'est imposée : le pair-à-pair direct reste
  prioritaire et TURN ne sert que de secours.

## 2. Se connecter au serveur de signalisation

| Environnement | URL |
|---|---|
| Dev local (Docker, `webcam-ws` publié sur 8081) | `ws://localhost:8081` |
| Production | `wss://<hôte public>/camera-ws` (Caddy-front proxifie vers `webcam-ws:8080`) |
| Valeur par défaut côté front | `%env(CAMERA_WS_URL)%`, gabarit `ws://{host}:8081` où `{host}` est remplacé par le nom d'hôte courant (`templates/base.html.twig:6`) |

La requête d'ouverture est un `GET` standard (chemin ignoré) :

```text
GET /?token=<jeton urlencodé>&name=Cuisine HTTP/1.1
Host: <hôte>
Upgrade: websocket
Connection: Upgrade
Sec-WebSocket-Key: <clé aléatoire base64 16 octets>
Sec-WebSocket-Version: 13
```

Paramètres de query :

| Nom | Rôle | Obligatoire | Description |
|---|---|---|---|
| `token` | les deux | oui | Jeton émis au §1. |
| `name` | `publisher` uniquement | non | Nom d'affichage de la caméra. Espaces de début/fin retirés, caractères de contrôle supprimés, tronqué à 60 caractères. Vide ⇒ l'identifiant `camera-N` sert de nom. |

Réponses de refus (pas d'upgrade, corps vide) :

| Statut | Condition |
|---|---|
| `400 Bad Request` | en-têtes `Upgrade: websocket` / `Connection: Upgrade` / `Sec-WebSocket-Key` manquants ou incorrects |
| `403 Forbidden` | jeton absent, signature invalide ou expiré |

Tous les messages applicatifs sont des **frames texte JSON** (aucun binaire).
Les frames entrantes doivent être masquées (RFC 6455 §5.1), sinon le serveur
ferme la connexion. Les messages fragmentés sont acceptés ; à l'inverse un
message applicatif ne doit pas dépasser **32 768 octets**, et le total en
mémoire par connexion **131 072 octets**.

Le serveur envoie un frame **ping** toutes les 30 s et ferme toute connexion
muette depuis **120 s**. Les bibliothèques WebSocket usuelles répondent au ping
automatiquement ; sinon, rester sous 120 s d'inactivité.

## 3. Protocole de signalisation

Les deux rôles partagent la connexion, mais les messages et la circulation
diffèrent.

### 3.1 Annuaire des caméras (message `cameras`)

```json
{
  "type": "cameras",
  "list": [
    { "id": "camera-1", "name": "Cuisine", "cameraOn": true },
    { "id": "camera-4", "name": "Garage", "cameraOn": false }
  ]
}
```

| Champ | Type | Description |
|---|---|---|
| `list` | `array` | caméras actuellement **connectées** au serveur (une caméra déconnectée disparaît de la liste) |
| `list[].id` | `string` | identifiant de session `camera-N`, propre au processus serveur : **non stable** après redémarrage |
| `list[].name` | `string` | nom d'affichage déclaré par le publisher |
| `list[].cameraOn` | `bool` | la caméra partage-t-elle réellement un flux à cet instant |

Le serveur envoie `cameras` :

- immédiatement après le handshake d'un `viewer` ;
- à tous les `viewer` à chaque enregistrement/départ de publisher, et à chaque
  changement de `cameraOn` ;
- en réponse à une demande `{"type":"cameras"}` (healthcheck).

Le front web interroge le serveur toutes les **5 s** (`HEALTHCHECK_INTERVAL_MS`),
ce qui permet de rattraper un redémarrage du serveur (les bindings sont alors
perdus, la sélection survit côté client).

### 3.2 Messages `publisher → serveur`

| Message | Effet |
|---|---|
| `{"type":"ping"}` | garde-fou applicatif : détection d'une WebSocket silencieusement coupée. Le serveur répond `{"type":"pong"}` au même client et ne touche à rien d'autre. |
| `{"type":"status","cameraOn":true}` | annonce l'état du partage. `true` ⇒ le serveur renvoie `viewer-joined` au publisher pour chaque viewer déjà lié (re-négociation) ; `false` ⇒ les viewers liés reçoivent `publisher-stopped`. Puis diffusion de `cameras`. |
| `{"type":"stop"}` | équivalent à `{"type":"status","cameraOn":false}` |
| `{"type":"offer","to":"viewer-3","sdp":"v=0..."}` | offre SDP destinée à un viewer lié. Relayée seulement si ce viewer est lié à ce publisher. |
| `{"type":"ice","to":"viewer-3","candidate":{...}}` | candidat ICE pour un viewer lié. `candidate` est transmis tel quel (côté web : `RTCIceCandidate.toJSON()`). |

Tout autre `type` est ignoré.

### 3.3 Messages `viewer → serveur`

| Message | Effet |
|---|---|
| `{"type":"ping"}` | garde-fou applicatif : détection d'une WebSocket silencieusement coupée. Le serveur répond `{"type":"pong"}` au même client et ne touche à rien d'autre. |
| `{"type":"watch","to":"camera-1"}` | demande la liaison à un publisher. Le serveur envoie `viewer-joined` au publisher, `watching` au viewer, et `viewer-left` au publisher précédemment lié. Idempotent : si le viewer regarde déjà cette caméra, rien ne se passe. Identifiant inconnu ⇒ ignoré silencieusement. |
| `{"type":"cameras"}` | renvoie immédiatement un message `cameras` |
| `{"type":"answer","sdp":"v=0..."}` | réponse SDP, transmise **au publisher lié** sous la forme `{"type":"answer","viewerId":"viewer-3","sdp":"..."}` |
| `{"type":"ice","candidate":{...}}` | candidat ICE, transmis au publisher lié sous la forme `{"type":"ice","viewerId":"viewer-3","candidate":{...}}` |

Sans liaison active (`watch` non accepté), `answer` et `ice` sont perdus.

### 3.4 Messages `serveur → publisher`

| Message | Description |
|---|---|
| `{"type":"pong"}` | réponse à un `ping` applicatif du client, envoyée au même client. |
| `{"type":"registered","id":"camera-1","viewers":["viewer-3"]}` | enregistrement réussi. `viewers` liste les viewers encore liés (utile après un rechargement ou un redémarrage du serveur). |
| `{"type":"viewer-joined","viewerId":"viewer-3"}` | un viewer demande le flux : émettre une offre vers lui (`offer`). |
| `{"type":"viewer-left","viewerId":"viewer-3"}` | le viewer a fermé sa connexion ou changé de caméra : libérer le pair associé. |
| `{"type":"answer","viewerId":"viewer-3","sdp":"v=0..."}` | réponse SDP du viewer |
| `{"type":"ice","viewerId":"viewer-3","candidate":{...}}` | candidat ICE du viewer |
| `{"type":"evicted"}` | une autre connexion a pris le même `name` ; suivie de la fermeture de la connexion avec le code **4002**. Le client ne doit pas se reconnecter sous le même nom. |

### 3.5 Messages `serveur → viewer`

| Message | Description |
|---|---|
| `{"type":"cameras","list":[...]}` | annuaire (cf. §3.1) |
| `{"type":"watching","to":"camera-1"}` | acquittement de la liaison. Tant qu'il n'est pas reçu, le `watch` doit être considéré comme en attente (le front le rejoue au healthcheck ; une fois acquitté, il ne le rejoue plus, pour ne pas casser la négociation en cours). |
| `{"type":"pong"}` | réponse à un `ping` applicatif du client, envoyée au même client. |
| `{"type":"offer","sdp":"v=0..."}` | offre SDP du publisher : créer un `RTCPeerConnection`, `setRemoteDescription`, `createAnswer`, envoyer `answer` |
| `{"type":"ice","candidate":{...}}` | candidat ICE du publisher |
| `{"type":"publisher-left"}` | le publisher s'est déconnecté : libérer le pair, la caméra réapparaîtra dans `cameras` à son retour |
| `{"type":"publisher-stopped"}` | le publisher a coupé le partage mais reste connecté |

Le type `error` est toléré côté client web mais **n'est jamais émis** par le
serveur actuel.

## 4. Séquences

### Publication (publisher)

```text
App                                 Serveur de signalisation
 │  POST /api/camera/token {role:publisher}      │
 │─────────────────────────────────────────────▶ │
 │  {token, expiresAt}                           │
 │◀───────────────────────────────────────────── │
 │  WS GET /?token=…&name=Cuisine                │
 │─────────────────────────────────────────────▶ │
 │  {"type":"registered","id":"camera-1",…}      │
 │◀───────────────────────────────────────────── │
 │  {"type":"status","cameraOn":true}            │
 │─────────────────────────────────────────────▶ │
 │  {"type":"viewer-joined","viewerId":"viewer-3"}│
 │◀───────────────────────────────────────────── │
 │  {"type":"offer","to":"viewer-3","sdp":…}     │
 │─────────────────────────────────────────────▶ │
 │  {"type":"answer","viewerId":"viewer-3",…}    │
 │◀───────────────────────────────────────────── │
 │  {"type":"ice", …}  ⇄  bidirectionnel         │
 │  ══════ flux vidéo WebRTC peer-to-peer ══════ │
```

### Consultation (viewer)

```text
App                                 Serveur de signalisation
 │  POST /api/camera/token {role:viewer}         │
 │  WS GET /?token=…                             │
 │  {"type":"cameras","list":[…]}                │
 │◀───────────────────────────────────────────── │
 │  {"type":"watch","to":"camera-1"}             │
 │─────────────────────────────────────────────▶ │
 │  {"type":"watching","to":"camera-1"}          │
 │◀───────────────────────────────────────────── │
 │  {"type":"offer","sdp":…}                     │
 │◀───────────────────────────────────────────── │
 │  {"type":"answer","sdp":…}                    │
 │─────────────────────────────────────────────▶ │
 │  {"type":"ice", …}  ⇄                          │
 │  ══════ flux vidéo WebRTC peer-to-peer ══════ │
 │  toutes les 5 s : {"type":"cameras"}          │
```

## 5. Cycle de vie et cas limites

- **Rechargement / reconnexion sous le même nom** : un nouveau publisher avec un
  `name` déjà pris évince l'ancien (`evicted`, fermeture 4002) et les viewers
  liés sont rebasculés sur la nouvelle session, qui reçoit un `watching` avec le
  nouvel identifiant.
- **Redémarrage du serveur** : tous les identifiants changent (`camera-N`,
  `viewer-N` repartent de 1). Un client doit se reconnecter et réémettre
  `status` / `watch` ; ne jamais persister un identifiant de caméra.
- **Lien WebSocket silencieusement coupé** : les frames de ping du protocole
  WebSocket sont répondues automatiquement par les bibliothèques usuelles mais
  restent invisibles depuis JavaScript ; un client peut donc envoyer à tout
  moment un `ping` **applicatif**, auquel le serveur répond `pong` (rien d'autre :
  aucun effet sur le rôle ni de diffusion). Traiter l'absence de `pong` comme un
  lien mort : recommandé, un `ping` toutes les ~15 s avec un délai d'attente de
  ~10 s, puis reconnexion.
- **Publisher déconnecté** (fermeture ou inactivité > 120 s) : les viewers liés
  reçoivent `publisher-left`, la caméra sort de `cameras`.
- **Fermeture** : code `1000` en fonctionnement normal, `4002` en cas d'éviction.
- **Pas de TURN** : le front web n'utilise que deux serveurs STUN publics
  (`stun.l.google.com:19302`, `stun1.l.google.com:19302`) et `audio: false`,
  vidéo `1280x720` idéale (`facingMode` `user` par défaut, `environment` pour un
  nœud caméra). Une app Android doit prévoir la même configuration ICE ; sur un
  réseau mobile restrictif (NAT symétrique), sans TURN la connexion échouera.
- **Supervision** : `GET /api/status` expose `cameraWs` =
  `{"target":"webcam-ws:8080","reachable":true}` (simple test TCP).

## 6. Exemple Kotlin (OkHttp)

```kotlin
// 1. Jeton (session + CSRF déjà obtenus via OkHttp CookieJar)
val body = """{"role":"viewer"}""".toRequestBody("application/json".toMediaType())
val tokenRequest = Request.Builder()
    .url("$baseUrl/api/camera/token")
    .header("X-CSRF-Token", csrfToken)
    .post(body)
    .build()
val token = JSONObject(client.newCall(tokenRequest).execute().body!!.string()).getString("token")

// 2. Connexion de signalisation — le jeton doit être urlencoé
val url = "$wsUrl?token=" + URLEncoder.encode(token, "UTF-8")
val listener = object : WebSocketListener() {
    override fun onMessage(ws: WebSocket, text: String) {
        when (JSONObject(text).getString("type")) {
            "cameras" -> { /* remplir la liste des caméras */ }
            "watching" -> { /* liaison acquittée */ }
            "offer" -> { /* négociation WebRTC, puis ws.send(answer) */ }
            "ice" -> { /* pc.addIceCandidate(...) */ }
            "publisher-left", "publisher-stopped" -> { /* libérer le pair */ }
        }
    }
}
val socket = client.newWebSocket(Request.Builder().url(url).build(), listener)

// healthcheck toutes les 5 s
socket.send("""{"type":"cameras"}""")
socket.send("""{"type":"watch","to":"camera-1"}""")
```

Côté média, deux options :

1. **WebRTC natif** (`io.github.webrtc-sdk:android` / `org.webrtc:google-webrtc`) :
   `PeerConnectionFactory`, `VideoCapturer` pour le publisher, `SurfaceViewRenderer`
   pour le viewer. Les SDP et candidats ICE circulent exactement comme ci-dessus.
2. **WebView** chargeant la page `/camera` ou `/camera-node` du dashboard : plus
   simple, mais on retombe sur un client web (pas de contrôle natif de la caméra).

## 7. Rapporter un mouvement détecté

`POST /api/camera/events` — utilisé par une application native qui détecte le mouvement dans les
frames qu'elle capture. Le serveur ne voit jamais la vidéo : il ne reçoit qu'un événement
`{caméra, horodatage, confiance}`.

**Auth** : session (`ROLE_VIEWER`) + en-tête `X-CSRF-Token` fourni par `GET /api/session`, comme
`POST /api/camera/token`.

**Corps JSON** (clés `camera`, `detectedAt`, `confidence`, `snapshot` ; toute autre clé est refusée) :

| Nom | Type | Obligatoire | Description |
|---|---|---|---|
| `camera` | `string` | oui | Nom publié sur `/camera-ws` (≤ 60 caractères, non vide). **C'est la clé d'identité stable** : jamais un identifiant `camera-N`, qui change à chaque redémarrage du serveur de signalisation. |
| `detectedAt` | `string` | oui | Horodatage ISO 8601 de la détection (`DATE_ATOM` / `Instant.toString()` côté Kotlin). Refusé s'il dépasse le présent de plus de 300 s. |
| `confidence` | `float` | oui | Entre `0` et `1` inclus. |
| `snapshot` | `string` | non | Cliché JPEG encodé en base64. Doit commencer par `FF D8 FF` et peser ≤ 400 Ko décodé ; le client réduit à 640 px de large (30 à 80 Ko). |

**Réponse** :

- **avec `snapshot`** : `201 Created` et `{"id": 123, "snapshot": true}`. L'`id` est celui de
  l'incident : il sert à téléverser le clip de ce même incident (voir 7.1) ;
- **sans `snapshot`** : `204 No Content`, corps vide. Le comportement d'origine est conservé pour les
  clients qui ne savent pas encore envoyer de cliché ; sans `id`, aucun clip ne peut être rattaché.

Chaque appel crée une ligne `camera_event` (voir 7.3) même sans cliché : l'historique reste complet.

**Erreurs** :

| Code | Condition |
|---|---|
| `401` | pas de session, ou `X-CSRF-Token` absent/invalide |
| `403` | session valide sans `ROLE_VIEWER` |
| `400` | corps vide ou JSON illisible |
| `422` | clé inconnue, `camera` vide ou > 60, `detectedAt` invalide ou trop futur, `confidence` hors [0, 1], `snapshot` non base64 / non JPEG / > 400 Ko |
| `429` | plus de 10 événements en 60 s **pour cette caméra** (fenêtre glissante Valkey, clé `dashboard:camera:events:<sha1(camera)>:rate:v1`) |

L'événement est stocké dans la clé `camera_motion` (map bornée aux 20 caméras les plus récentes) et
exposé comme source de règle de notification `camera_motion` (voir `docs/API_BACKEND.md`).
Conséquences pratiques pour le client :

- une caméra n'apparaît dans `parameters` de la source qu'**après son premier événement** ;
- chaque `POST` déclenche lui-même le balayage des notifications
  (`NotificationSweepMessage` dispatché sur le bus `async`, plus une relance différée de 3 s pour que
  la passe « livraison » voie les lignes créées par la passe « règles ») : le Web Push part en
  1 à 3 s. Le cron minute reste le filet de sécurité si le dispatch échoue ;
- un `429` est une réponse normale en cas de mouvement continu : ne pas réessayer.

## 7.1 Téléverser le clip de l'incident

`PUT /api/camera/events/{id}/clip` — le client enregistre localement un MP4 autour de la détection
(0,5 s avant, puis jusqu'à `Y` secondes après le dernier mouvement) et l'envoie une fois le fichier
fermé.

**Auth** : session (`ROLE_VIEWER`) + `X-CSRF-Token`.

**En-têtes** : `Content-Type: video/mp4`, `X-Clip-Duration-Ms` (durée réelle du fichier, facultatif).

**Corps** : le fichier MP4 brut, sans multipart. Le serveur l'écrit **en flux** sur le volume média :
un clip de 8 Mo ne passe jamais entièrement en mémoire, et `post_max_size` ne s'applique pas à un
`PUT`.

**Réponses** :

| Code | Condition |
|---|---|
| `204` | clip enregistré et rattaché à l'événement |
| `404` | `id` inconnu |
| `413` | corps > 32 Mo |
| `415` | corps qui n'est pas un MP4 (signature `ftyp` absente) — le fichier partiel est supprimé |
| `507` | filesystem du volume média occupé à ≥ 95 % (`CAMERA_MEDIA_FULL_PERCENT`) — rien n'est écrit |
| `401` / `403` | pas de session, CSRF absent ou invalide, session sans `ROLE_VIEWER` |

Le client ne réessaie pas : un clip perdu vaut mieux qu'une file d'uploads qui sature le lien montant.

Une fois le `204` renvoyé, le serveur place la conversion du MP4 en WebM dans la file `async`
(Symfony Messenger) : un worker lance `ffmpeg` hors requête, écrit `-clip.webm` puis supprime le MP4.
Le `204` ne dépend donc pas de la durée du transcodage, et un échec de conversion laisse le MP4 en
place pour la tentative suivante (3 essais) ou pour le bouton « Relancer la conversion » de l'écran
d'administration.

## 7.2 Lire les médias

| Route | Réponse |
|---|---|
| `GET /api/camera/events/{id}/snapshot.jpg` | `image/jpeg` du cliché |
| `GET /api/camera/events/{id}/clip.webm` | `video/webm` compressé, réponses `Range` |
| `GET /api/camera/events/{id}/clip.mp4` | `video/mp4` d'origine, uniquement tant que la conversion n'a pas eu lieu |

Auth : session `ROLE_VIEWER` ; pas de CSRF sur un `GET`. Les réponses sont `private` (une heure de
cache navigateur), le cookie de session étant la seule clé d'accès. Une vidéo libérée par le budget
d'espace ou par la rotation du quota répond `404` : le cliché et les métadonnées de l'incident
restent disponibles, la vidéo n'existe plus (voir §7.3).

La page web `GET /camera/events` liste les 50 derniers incidents (filtre `?camera=<nom>`) avec les
vignettes et un lecteur vidéo ; elle est liée depuis `/camera` et le panneau « Historique ». Elle
joue le WebM quand il existe et retombe sur le MP4 sinon.

L'écran d'administration `GET /ornithorynque/camera-events` (`ROLE_ADMIN`) liste les incidents par
pages de 24, filtre `?camera=<nom>`, chaque vignette menant à
`GET /ornithorynque/camera-events/{id}` : cliché, lecteur vidéo, métadonnées (confiance, durée,
poids d'origine, poids WebM, gain) et relance de la conversion.

## 7.3 Stockage et rétention

- Table MySQL `camera_event` : `camera`, `detected_at`, `confidence`, `snapshot_path`, `clip_path`,
  `clip_duration_ms`, `clip_bytes`, `webm_path`, `webm_bytes`, **`snapshot_bytes`** (poids du JPEG,
  utilisée avec `clip_bytes` et `webm_bytes` pour le calcul du budget), `created_at`.
- Fichiers sur le volume `CAMERA_MEDIA_PATH` (production : volume nommé `camera_media` monté sur
  `/srv/camera-media`, y compris pour les workers `messenger` et `scheduler`), rangés en
  `Y/m/d/<id>-snapshot.jpg`, `-clip.mp4` (transitoire) et `-clip.webm`. Les chemins stockés sont
  relatifs au volume, donc un volume déplacé ou restauré ne demande aucune mise à jour de la base.
- Conversion : WebM VP9 360p, `-crf 40`, sans audio — un clip de 10 s tombe autour de
  100–300 Ko au lieu de ~1,2 Mo. Le MP4 n'est pas conservé : l'original reste sur l'appareil.
  `ffmpeg` est installé dans l'image PHP ; `CAMERA_FFMPEG_BINARY` et `CAMERA_FFPROBE_BINARY`
  permettent de pointer d'autres binaires.
- La timeline du WebM est reconstruite, jamais reprise du MP4 : les clips des nœuds annoncent une
  durée de quelques millisecondes (et un `elst` qui masque presque toutes les images), ce qui donnait
  un WebM de 0,2 s illisible et non recherchable dans le navigateur. La conversion ignore donc
  l'edit list (`-ignore_editlist 1`), compte les images avec `ffprobe` et réimpose un rythme constant
  (`setpts=N/(fps*TB)`, `-r fps`, `-fps_mode cfr`), `fps` étant `images / durée annoncée` borné à
  5–30 i/s. Le rythme réel de lecture est ainsi conservé.

La rétention ne se fait plus par âge ni par nombre d'événements, mais par **budget d'espace** et
**quota vidéo par caméra**.

- **Budget global d'espace** : `SUM(snapshot_bytes) + SUM(webm_bytes)` doit rester sous
  `CAMERA_MEDIA_MAX_BYTES` (défaut 17 179 869 184 octets, soit 16 GiB). Au-delà, les vidéos les plus
  anciennes sont libérées d'abord (fichier WebM ou MP4 supprimé, `webm_path`/`clip_path` remis à
  `NULL` — la ligne et le cliché sont conservés), puis les événements entiers du plus ancien au plus
  récent si toutes les vidéos ont déjà été libérées. La purge s'arrête à 95 % du budget pour éviter
  de repartir à chaque envoi. Il n'y a **aucun plancher d'âge** : un clip peut disparaître le jour
  même sous forte pression, et la libération d'un WebM est **définitive** (le MP4 d'origine n'est pas
  conservé serveur, il reste sur l'appareil). Les MP4 en attente de conversion ne comptent pas dans
  le budget et ne déclenchent aucune éviction : un dépassement temporaire est accepté, la tâche
  horaire rattrape. La purge tourne à chaque création d'événement, après chaque conversion réussie,
  et dans la tâche planifiée horaire (voir plus bas).
- **Quota vidéo par caméra** : au plus `CAMERA_VIDEOS_PER_CAMERA_PER_DAY` (200) vidéos par caméra sur
  une fenêtre glissante de 24 h. À l'arrivée d'une vidéo de plus, la vidéo la plus ancienne de la
  même caméra dans la fenêtre est libérée (rotation) ; la ligne et le cliché restent, et l'écran
  d'administration affiche « Vidéo libérée (budget disque) ».
- **Garde-fou d'écriture** : si le filesystem du volume est occupé à ≥
  `CAMERA_MEDIA_FULL_PERCENT` (95 %), l'upload de clip reçoit un **`507`** et rien n'est écrit.
- **Tâche planifiée horaire** (cron `40 * * * *` du `ScheduleProvider`, service `scheduler`) :
  balayage des fichiers orphelins (média sans ligne `camera_event`, ou chemin qui ne correspond
  plus — marge de `CAMERA_MEDIA_SWEEP_GRACE_HOURS` (6 h) pour ne pas toucher une conversion en
  cours), remplissage des tailles `NULL` des événements antérieurs à la colonne `snapshot_bytes`,
  mesure exacte du volume, puis purge de sécurité du budget.
- **Commande manuelle** : `php bin/console app:camera:prune-media [--dry-run] [--grace-hours=6]`.
  Un échec de purge est journalisé sans faire échouer l'événement.

Mise en service (déploiement de l'API, relais TURN, installation et recette de
l'application Android) : voir [CAMERA_APP_ROLLOUT.md](CAMERA_APP_ROLLOUT.md).

## 8. Note d'implémentation — front web (révision R6)

Comportement vérifié dans `symfony/assets/camera.js` (et `dashboard.js`) ; le
contrat de signalisation des §§2–3 est **inchangé** :

- `/tablet` et `/slideshow` partagent **un même document** (stage
  `.dashboard-stage`) : la bascule entre les deux vues ne recharge pas la page.
- L'événement `dashboard:viewwillchange` déclenche `reconcileView`, qui
  réconcilie le partage manuel (bascule `/tablet`, persisté dans la clé
  `camera-sharing-enabled`), le partage headless du diaporama et les nœuds
  caméra via `activateSharing({persist:false})` / `stopSharing({persist:false})`.
- Les changements de vue automatiques **n'écrasent pas** la clé
  `camera-sharing-enabled` (appels en `persist:false`).
- Un `/slideshow` direct auto-parte en headless sans choix manuel persisté,
  indépendamment de la disponibilité de l'image du diaporama.
- Retour à `/tablet` avec partage manuel OFF : si le flux restant est
  headless-only, `stopSharing({persist:false})` l'arrête, y compris si
  `getUserMedia` est encore en cours.
- Pas d'éviction liée au rechargement entre ces vues : la bascule se fait dans
  le même document, sans nouvelle connexion sous un nom déjà pris.
