# minichat-cli — client Rust du minichat du tableau de bord

Client en ligne de commande du minichat exposé par le projet `dashboard` (Symfony). Le backend
fournit une API REST `/api/chat` protégée par une session PHP et diffusée en SSE ; ce dépôt en donne
un cœur réutilisable (`minichat-core`) et un binaire multiplateforme (`minichat`).

| Champ | Valeur |
|---|---|
| Contrat de référence | `dashboard/docs/API_BACKEND.md` (§ Authentification l. 25, § « Chat IA » l. 3561) |
| Cible desktop | Linux, macOS, Windows (binaire Rust, `ureq` + rustls, aucune dépendance native) |
| Cible Android | voir [`docs/ANDROID.md`](docs/ANDROID.md) |
| État | cœur du chat complet : conversations, messages, flux SSE, moteurs prioritaires, suggestions, identité d'installation push |

## Structure

| Chemin | Rôle |
|---|---|
| `crates/minichat-core` | client HTTP, jar de cookies, modèles, décodeur SSE, session persistée |
| `crates/minichat-cli` | binaire `minichat` (clap) : commandes, affichage du flux |
| `crates/minichat-gui` | interface graphique de bureau (egui/eframe) sur le même cœur, sans FFI ; voir [`docs/DESKTOP.md`](docs/DESKTOP.md) |
| `android/` | application Android (Kotlin/Compose) consommant le cœur via JNI |
| `scripts/check-jni.sh` | harnais JNI sans Gradle : vérifie le pont Rust↔Kotlin sur JVM de bureau |

`minichat-core` ne dépend d'aucune API de plateforme : il compile pour un binaire desktop comme pour
une bibliothèque embarquée côté Android. Sa surface C (`ffi.rs`) exporte 24 symboles, dont les
nouveaux `minichat_priority_engines`, `minichat_set_priority_engines`, `minichat_similar_conversations`,
`minichat_set_push_installation`, `minichat_attach_stream` et `minichat_chat_preferences`.

## Compilation

```bash
cargo build --release      # binaires dans target/release/minichat et target/release/minichat-gui
cargo build --release -p minichat-gui    # seulement l'interface graphique de bureau
cargo test --workspace     # cœur, CLI, HTTP simulé, surface C et interface graphique (headless)
```

Les tests d'intégration (`crates/minichat-core/tests/client_http.rs`) lancent un faux serveur HTTP
sur `127.0.0.1:0` et vérifient le comportement réel du client : corps de connexion, propagation des
cookies, paramètres de requête, remontée d'une erreur 409, déroulé d'un flux SSE jusqu'à sa trame
terminale, en-tête CSRF du logout.

## Utilisation

```bash
# Connexion (mot de passe demandé sans écho, ou lu dans MINICHAT_PASSWORD / --password-stdin)
minichat --url https://dashboard.example login --username anthony

# Conversation et messages
minichat ls                    # conversations actives (--archived pour les archives, --json)
minichat new --title "Courses"
minichat show 7                # --json pour la sortie brute ; --payload : corps JSON du middleware
minichat send 7 --mode pro --level research "Résume le devis de la semaine dernière"
minichat copy 7                # copie le dernier message assistant (OSC 52) ; --print sur stdout

# Contrôle d'une génération
minichat stop 7 42
minichat retry 7 42 --push-installation ab12…ef
minichat attach 7 42          # ré-attache le flux d'une génération lancée, sans rien déclencher
minichat watch 7              # interrogation périodique (3 s) jusqu'à la fin de la génération
minichat archive 7             # --undo pour désarchiver
minichat rm 7
minichat quota

# Préférences et suggestions
minichat engines                              # moteurs de recherche prioritaires
minichat engines set brave.fr wikipedia.org   # --json pour la sortie brute
minichat similar "Notes sur le devis" --exclude 7
minichat session               # état de la session enregistrée
minichat logout
```

`--url` est une option globale : elle s'applique à toutes les sous-commandes et écrase l'URL
enregistrée dans la session. Sans `--url` ni session enregistrée, l'URL par défaut est
`https://dendrijver.duckdns.org`.

Options de `login` :

| Option | Effet |
|---|---|
| `--username <NOM>` | nom du compte ; demandé sur l'entrée standard si absent |
| `--password-stdin` | lit le mot de passe sur l'entrée standard au lieu de l'inviter |
| `--device-name <NOM>` | nom de l'appareil de confiance enregistré côté serveur |
| `--no-trust-device` | ne pas demander d'appareil de confiance : la session expirera sans renouvellement |

`send` accepte `--mode local|pro` et `--level standard|deep|research|assistant`, ou à la place un
`--preset` (les 3 préréglages du composeur web : `local`, `assistant`, `pro` ; les anciens noms
`recherche`, `reflexion`, `investigation` restent acceptés comme alias de `local`) — exclusif de `--mode`/`--level`. Sans aucun de ces trois drapeaux, le mode par
défaut du profil est utilisé : le client lit `GET /api/chat/preferences` et applique `defaultMode`,
avec échec silencieux (retour au défaut `local`/`standard`) si l'appel échoue.
Le contenu du message est un argument positionnel (4000 caractères maximum, vérifié par le binaire).
`send` et `retry` diffusent la réponse au fil du flux : les jetons s'affichent sur stdout, les étapes
et messages d'attente sur stderr. Les options `--payload` de `show` et de `send` affichent en plus
les corps JSON envoyés au middleware LLM (champ `payload` des trames `done`/`stopped` et du JSON
`GET conversation`).

Autres sous-commandes récentes :

| Commande | Effet |
|---|---|
| `engines` / `engines set <MOTEUR…>` | lit ou enregistre les moteurs prioritaires (10 maximum, normalisés comme le serveur : minuscules, doublons supprimés) |
| `similar <CONTENU…>` | conversations proches d'un texte ; `--exclude <ID>` retire la conversation courante du résultat |
| `attach <ID> <MESSAGE_ID>` | ré-attachement au flux SSE d'une génération déjà lancée : rejoue le flux sans rien déclencher, sans en-tête push |
| `watch <ID>` | interroge la conversation toutes les `--interval <SECONDES>` secondes (défaut 3) jusqu'à la fin de la génération, puis affiche le message assistant final |
| `copy <ID>` | copie un message dans le presse-papiers du terminal via OSC 52 ; sans `--message-id <ID>`, le dernier message assistant fait foi (`--last` le demande explicitement) ; `--print` écrit le contenu sur stdout au lieu du presse-papiers (utile en tube) |

L'option globale `--push-installation <ID>` (repli : variable `MINICHAT_PUSH_INSTALLATION`) pose
l'en-tête `X-Push-Installation` sur `send` et `retry` ; l'identifiant attendu est une chaîne de
64 hexadécimaux minuscules. Le ré-attachement (`attach`) ne porte jamais cet en-tête.

## Authentification

Le backend n'émet pas de jeton porteur. `POST /api/login` renvoie un cookie de session PHP et,
si `trustDevice` est demandé (défaut de ce client), un cookie `dashboard_trusted_device` valable
10 ans qui ré-authentifie sans mot de passe. Les deux cookies sont stockés dans
`~/.config/minichat/session.json` (permissions 0600 sous Unix ; aucune restriction sous les autres
plateformes) et renvoyés à chaque requête.

Le répertoire de configuration est résolu dans cet ordre : `MINICHAT_CONFIG_DIR`, puis
`XDG_CONFIG_HOME/minichat`, puis `~/.config/minichat`, puis `.minichat` dans le répertoire courant
si `HOME` n'est pas défini.

| Variable | Effet |
|---|---|
| `MINICHAT_PASSWORD` | mot de passe utilisé par `login` sans invite |
| `MINICHAT_CONFIG_DIR` | remplace le répertoire de configuration (voir l'ordre de résolution ci-dessus) |
| `MINICHAT_PUSH_INSTALLATION` | identité d'installation push utilisée par `send` et `retry` en l'absence de `--push-installation` |

Le jeton CSRF n'est exigé que par `POST /api/logout` : le client le récupère via `GET /api/session`
juste avant. Aucune autre route `/api/chat` ne le vérifie.

## Couverture du contrat

Implémenté : `POST /api/login`, `GET /api/session`, `POST /api/logout`, `GET|POST /api/chat/conversations`,
`GET|DELETE /api/chat/conversations/{id}`, `PATCH .../archive`, `POST .../messages`,
`POST .../messages/stream`, `.../retry`, `.../stop`, `GET .../messages/{messageId}/stream`
(ré-attachement à un flux existant), `GET|PUT /api/chat/priority-engines`,
`POST /api/chat/similar-conversations`, `GET /api/chat/quota`, `GET /api/chat/preferences` (mode par
défaut du profil, consommé par la GUI, l'application Android et `send` sans drapeau de préréglage)
— soit la totalité des routes du chat
décrites par le contrat, y compris l'en-tête `X-Push-Installation` sur les envois.

Hors périmètre volontaire (pas de routes clientes à couvrir) :

- le jeu de l'attente du minichat web (exclu du contrat client) ;
- la vue d'administration Symfony du backend (pages serveur, pas une API cliente) ;
- l'endpoint machine-à-machine `/api/chat/office/*`, consommé par le plugin Euro-Office.

## Notes d'implémentation

- Le flux SSE se termine par une trame `done`, `error` ou `stopped`, ou par la fermeture de la
  connexion ; il n'y a pas de `[DONE]`. Le décodage ignore les commentaires `: keep-alive`.
- Un flux fermé sans trame terminale (message suivi supprimé, génération perdue) devient une erreur
  explicite plutôt qu'une sortie silencieuse.
- Une génération peut rester silencieuse (arrêt demandé avant démarrage du worker) : le flux coupe
  après 120 s sans octet (`STREAM_IDLE_TIMEOUT`).
- La trame `created` affiche l'identifiant du message assistant sur stderr, avec la commande `stop`
  correspondante : `minichat stop 7 42`.
- `Message` expose des aides d'état (`is_generation_active`, `is_terminal`, `status_label`,
  `status_label_or`) et `ConversationDetail::running_assistant` repère le message assistant en
  génération — c'est le socle de `watch`. Le modèle `Preset` correspond aux trois préréglages du
  composeur web (niveau local fusionné ; les anciens noms restent des alias) (`parts()`/`from_parts()` les convertissent en couple `Mode`/`Level`).
- Les erreurs applicatives (`{"error": "…"}`) sont remontées telles quelles par le binaire.
- L'écriture se fait sans panique si le tube de sortie est fermé (`minichat ls | head -1`).

## Application Android

Le dépôt contient une application Android (`android/`) qui embarque le même cœur Rust : la crate
`minichat-core` est aussi compilée en `cdylib` (`libminichat_core.so`) par la tâche Gradle
`cargoNdkBuild` (arm64-v8a, armeabi-v7a, x86_64) et appelée par la coquille Kotlin/Compose via un
pont JNI (`jni_bridge.rs`, activé par la caractéristique cargo `jni`). La session y est stockée de
façon chiffrée (AES-GCM, clé dans le Keystore Android — jamais de mot de passe conservé).

Voir [`docs/ANDROID.md`](docs/ANDROID.md) pour l'architecture, le contrat de la passerelle, la
construction et les limites actuelles. La construction ne demande rien sur la machine hôte : l'image
`docker/android-build.Dockerfile` fournit JDK 17, SDK API 36, NDK et `cargo-ndk`.

```bash
docker build -f docker/android-build.Dockerfile -t minichat-android-build docker
docker run --rm -v "$PWD":/w -v minichat-gradle-home:/opt/gradle-home \
  -v minichat-debug-keystore:/root/.android -v minichat-cargo-registry:/usr/local/cargo/registry \
  -w /w/android minichat-android-build ./gradlew :app:assembleDebug
adb install -r android/app/build/outputs/apk/debug/app-debug.apk
```

L'APK debug (`android/app/build/outputs/apk/debug/app-debug.apk`, ~21 Mo, arm64-v8a, armeabi-v7a et
x86_64) est signé avec la clé de debug et s'installe directement. Le champ « URL du serveur » est
pré-rempli avec `https://dendrijver.duckdns.org`.

## Interface graphique de bureau

Le dépôt contient aussi une application de bureau (`crates/minichat-gui`) qui réutilise le même
cœur `minichat-core`, appelé directement en Rust sans FFI — contrairement au montage Android par
JNI, aucune frontière n'est nécessaire sur le bureau. L'interface egui/eframe reprend les écrans du
minichat web : connexion avec appareil de confiance, volet des conversations avec recherche locale,
navigation Conversations/Historique et pastille « en cours », conversation avec markdown sûr et
sources repliables, panneau d'inspection (sources prioritaires, état de la recherche), composeur
avec les trois préréglages (niveau local fusionné) et le compteur n/4000, suivi du flux SSE sur une seule ligne avec
progression lissée et ETA, copie des messages, payload du middleware, sources repliées, arrêt,
ré-attachement à une génération en cours, conversations similaires, sources prioritaires et quota.
La session (`session.json`) est partagée avec le CLI ; les préférences vont dans `gui-settings.json`,
à côté, sans aucun secret. Aucune toolchain Rust n'étant installée sur la machine de développement,
la construction passe par Docker :

```bash
docker run --rm -v "$PWD":/w -w /w rust:1 cargo build --release -p minichat-gui
```

Le binaire est `target/release/minichat-gui` ; la fenêtre exige un serveur graphique (X11/Wayland)
côté hôte, absent du conteneur, tandis que les tests (`cargo test --workspace`) tournent sans écran.

Téléchargements publiés (servis par le tableau de bord, comme les APK du projet watchdog) :

| Plateforme | Fichier |
|---|---|
| Linux x86-64 (glibc 2.30+, X11 ou Wayland) | [`minichat-gui-linux-x86_64.tar.gz`](https://dendrijver.duckdns.org/apk/minichat/minichat-gui-linux-x86_64.tar.gz) |
| Windows 10/11 x86_64 | [`minichat-gui-windows-x86_64.zip`](https://dendrijver.duckdns.org/apk/minichat/minichat-gui-windows-x86_64.zip) |
| Android 8.0+ (signé, `com.anthony.minichat`) | [`minichat-release.apk`](https://dendrijver.duckdns.org/apk/minichat/minichat-release.apk) |

Voir [`docs/DESKTOP.md`](docs/DESKTOP.md) pour l'architecture, la correspondance fonctionnelle avec
le web, la construction Linux (`rust:1-bullseye`) et Windows
(`docker/windows-build.Dockerfile`), la signature de l'APK et les limites actuelles.

## Vérification

Aucune toolchain Rust n'est installée sur la machine de développement : la compilation et les tests
se lancent dans un conteneur Docker :

```bash
docker run --rm -v "$PWD":/w -w /w rust:1 sh -c 'cargo build --workspace && cargo test --workspace'
```

Derniers résultats réels : `cargo test --workspace` dans `rust:1` → **100 tests verts** (30
unitaires du cœur, 16 tests d'intégration client HTTP `client_http.rs`, 12 tests d'intégration de la
surface C `tests/ffi_abi.rs`, 14 unitaires de l'interface graphique, 10 tests headless
`crates/minichat-gui/tests/headless.rs` et 18 tests de rendu de la refonte
`crates/minichat-gui/tests/refonte_ui.rs`), code de sortie 0 ; `bash scripts/check-jni.sh` → construit
`libminichat_core.so`, compile le harnais Java `android/jni-harness` et exécute **34 vérifications
JNI vertes** sur une JVM de bureau (liaison des 24 symboles, conversion UTF-8, enveloppes JSON,
flux complet jusqu'à `data:null`), code de sortie 0. Côté Android, l'APK se construit dans l'image
Docker dédiée, `lintVitalRelease` passe, et l'application installée sur un Huawei ELE-L29 (Android
10, arm64-v8a) affiche l'écran de connexion ; un appel JNI réel (connexion vers une adresse
injoignable) y remonte l'erreur de transport du cœur Rust — le pont JNI fonctionne donc dans ART et
pas seulement sur JVM de bureau.
