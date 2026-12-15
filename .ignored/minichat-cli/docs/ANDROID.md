# Cible Android — d'un binaire Rust à un APK

Question posée : **un binaire Rust peut-il être compilé dans un APK ?** Oui, mais pas sous forme de
binaire exécutable : sous forme de bibliothèque native appelée par l'application. C'est le montage
implémenté dans ce dépôt : le cœur `minichat-core` produit `libminichat_core.so`, et l'application
Kotlin de `android/` l'appelle par JNI.

## Les trois montages possibles

| Montage | Ce qui est livré | Exécution | Verdict |
|---|---|---|---|
| Binaire CLI autonome | `minichat` compilé pour `aarch64-linux-android` | Dans **Termux**, hors APK | Le plus court chemin : même code que le desktop, aucun APK |
| APK + cœur Rust | `libminichat_core.so` (cargo-ndk) chargé par `System.loadLibrary` + UI Kotlin/Compose | L'UI appelle le cœur par JNI | **Montage implémenté** : c'est le contenu de `android/` |
| APK 100 % Rust | Binaire Rust rendu par `android-activity` + `egui`/`slint`, `NativeActivity` | Boucle d'événements Rust | Pas de Kotlin, mais ce n'est plus un CLI |

## Faut-il une application tierce ?

| Ton besoin | Ce qu'il faut installer |
|---|---|
| Utiliser le minichat en ligne de commande sur le téléphone | **Termux**, terminal Linux générique pour Android ; il ne connaît pas le minichat, il fournit seulement un shell où déposer le binaire |
| Une application autonome, avec une icône, sans terminal | Rien de tiers : c'est **notre** APK (cœur Rust en `.so` + interface Kotlin), voir « Construire et installer » |
| Seulement tester le binaire sans rien installer | `adb shell` depuis un poste de développement (`adb push` puis exécution à distance) ; aucun paquet Android requis, mais un PC est nécessaire |

Autrement dit : le CLI seul n'est pas installable « en un clic » sur Android, il lui faut un terminal.
Si tu veux une icône, un écran de chat et rien d'autre, c'est le montage APK.

### Pourquoi pas un ELF exécutable dans l'APK

Depuis Android 10 (API 29), une application ciblant l'API 29 ou plus ne peut plus exécuter un
binaire écrit dans son stockage privé : le chargeur refuse les fichiers d'un répertoire inscriptible
par l'app. Un fichier d'assets extrait dans le répertoire de données de l'application arrive
précisément dans ce cas (les bibliothèques natives d'un APK, elles, sont chargées depuis l'APK ou
depuis le répertoire `nativeLibraryDir`, non inscriptible). Termux contourne la limite parce que sa
cible SDK reste antérieure à la restriction ; un APK moderne ne le peut pas. D'où la règle : dans un
APK, le code Rust est une **bibliothèque** (`.so`) chargée en mémoire, jamais un programme lancé.

## Architecture

Le cœur Rust est partagé : `crates/minichat-core` compile en `lib` (utilisée par la CLI desktop)
**et** en `cdylib` (`libminichat_core.so`, chargée par l'application Android). Deux couches ont été
ajoutées pour la cible Android, sans rien changer au reste du cœur :

```
crates/minichat-core/src/
├── ffi.rs            surface C stable (interface binaire du .so)
└── jni_bridge.rs     pont JNI (cargo feature « jni »), délègue à ffi.rs
        ↓
android/app/src/main/java/com/anthony/minichat/
├── core/             NativeBridge (déclarations external), Wire (enveloppes,
│                     Outcome/StreamOutcome), MinichatClient + StreamSession,
│                     SessionStore (chiffrement AES-GCM via le Keystore Android),
│                     AppContainer, MinichatApp
├── data/             modèles sérialisables et trames de flux (StreamFrame)
└── ui/               LoginScreen, ConversationsScreen, ChatScreen,
                      MinichatViewModel, Theme, MainActivity
```

- `ffi.rs` expose des fonctions `extern "C"` qui ne manipulent que des pointeurs et des chaînes
  JSON ; toute la logique de la passerelle reste testable en Rust pur, sans machine virtuelle Java.
- `jni_bridge.rs` est compilé seulement quand la caractéristique cargo `jni` est active. Il exporte
  les 24 symboles `Java_com_anthony_minichat_core_NativeBridge_<méthode>`, qui convertissent les
  chaînes Java puis délèguent à `ffi.rs`. **Contrat figé** : renommer le paquet Kotlin
  `com.anthony.minichat.core`, la classe `NativeBridge` ou l'une de ses méthodes casse la liaison.

L'application reprend les conventions du client Kotlin du même backend, le dépôt
`/home/anthony/Workspace/watchdog` (AGP 8.13.2, Kotlin 2.3.21, Compose BOM 2025.11.00, Material 3,
kotlinx-serialization, minSdk 26, compileSdk/targetSdk 36, JDK 17, namespace
`com.anthony.minichat`), y compris le modèle de stockage chiffré des cookies.

## Contrat de la passerelle

Chaque fonction de la surface C renvoie une chaîne JSON allouée par Rust, à libérer avec
`minichat_free_string` :

- succès : `{"ok":true,"data":…}` ;
- échec : `{"ok":false,"error":{"kind":"…","code":…,"message":"…"}}` — `kind` vaut `transport`,
  `status`, `json`, `io`, `invalid` ou `incomplete_stream` (avec `code` HTTP pour `status`).

Un pointeur nul en retour signale seulement l'impossibilité de créer une ressource (client ou
flux) ; les arguments refusés sont sinon décrits par l'enveloppe d'erreur.

Fonctions principales : `minichat_client_new` / `minichat_client_free`, `minichat_login`,
`minichat_session`, `minichat_logout`, `minichat_cookies` / `minichat_set_cookies`,
`minichat_conversations`, `minichat_create_conversation`, `minichat_conversation`,
`minichat_delete_conversation`, `minichat_archive_conversation`, `minichat_quota`,
`minichat_priority_engines`, `minichat_set_priority_engines` (10 entrées maximum, normalisées
comme le serveur), `minichat_similar_conversations`, `minichat_stop_message`,
`minichat_set_push_installation` (valeur refusée par une enveloppe `invalid` sans requête réseau si
elle n'est pas 64 hexadécimaux minuscules), `minichat_chat_preferences` (lit
`GET /api/chat/preferences` : préférences du profil, dont le `defaultMode`), puis les fonctions de
flux ci-dessous.

L'identité d'installation push enregistrée sur le client est reportée sur le client reconstruit
utilisé par les threads de flux : elle part sur les envois (`messages/stream`, `retry`), jamais sur
le ré-attachement.

### Flux SSE

Le flux ne tient pas dans un aller-retour :

- `minichat_send_stream` / `minichat_retry_stream` / `minichat_attach_stream` ouvrent un **thread**
  côté Rust qui lit les trames et les dépose dans une file. Le client est reconstruit à partir de
  l'URL et des cookies (plus de l'identité push), pour que `minichat_stop_message` reste possible
  pendant la génération.
- `minichat_stream_next` retire la trame suivante (bloquant). `{"ok":true,"data":null}` signifie
  « fin de flux » ; une panne en cours de génération arrive comme une trame `kind: "failure"`.
- `minichat_stream_free` libère le flux et arrête la lecture à la trame suivante.

| Trame (`kind`) | Contenu |
|---|---|
| `created` | identifiant du message assistant créé |
| `stage` | étape de traitement en cours |
| `links` | sources (`links`, ordre conservé) |
| `token` | fragment de texte, progression, estimation de jetons, ETA |
| `waiting` | message d'attente, éventuel délai de réessai |
| `done` | réponse complète + `sources` (trame terminale) |
| `error` / `stopped` | échec ou arrêt demandé (trames terminales) |
| `unknown` | événement SSE non reconnu, transmis tel quel |
| `failure` | panne en cours de flux (`error` typé), suivie de la fin du flux |

Les trames sont décodées en JSON camelCase (décodeur SSE partagé avec le cœur).

## Génération en arrière-plan et notifications

Le flux SSE de génération n'appartient plus au `viewModelScope` (qui meurt avec l'activité) mais à
un **service de premier plan** `GenerationService` (`android/app/src/main/java/com/anthony/minichat/
core/GenerationService.kt`) :

- dès l'envoi (ou la relance, ou le ré-attachement) d'un message, le ViewModel démarre le service via
  `ContextCompat.startForegroundService` ; le service passe immédiatement en premier plan
  (`startForeground`, type `dataSync`, API 29+ ; type omis sur API 26-28) avec une notification
  permanente sur le canal « generation » (« Générations en cours », importance basse) : titre de la
  conversation, étape courante et ETA quand le serveur les fournit ;
- le service ouvre le flux via le client JNI existant (`sendStream` / `retryStream` / `attachStream`,
  lecture par `streamNext`, libération par `streamFree`) — **aucun nouveau symbole JNI n'a été
  ajouté** ; la surface C et le harnais `scripts/check-jni.sh` (34 vérifications) sont inchangés ;
- chaque trame est publiée dans `GenerationBus` (`StateFlow` d'état vivant + flux de résultats
  terminaux) que le ViewModel observe : l'interface n'est plus qu'un miroir du service, et la
  génération survit à la mise en arrière-plan de l'activité ;
- à la fin (réponse prête, arrêt demandé ou erreur), le service poste une **notification finale**
  (« Réponse prête » / « Échec de la génération ») dont le contenu ouvre la conversation (extra
  `openConversationId` traité par `MainActivity`, y compris via `onNewIntent` puisque l'activité est
  `singleTask`), puis se retire (`stopForeground` + `stopSelf`). `onStartCommand` renvoie
  `START_NOT_STICKY` : une génération tuée par le système n'est jamais rejouée à l'insu de
  l'utilisateur. Le plafond des 6 h du type `dataSync` (Android 15) est sans objet : une génération
  dure au plus quelques dizaines de minutes.

**Permission de notification (Android 13+)** : `POST_NOTIFICATIONS` est déclarée dans le manifeste
et demandée une seule fois à l'entrée de l'écran de chat (`ChatScreen`). En cas de refus, la
génération continue de fonctionner normalement — seule la notification manque ; un bandeau discret
propose d'ouvrir les réglages de notification de l'application. Sur Android 12 et antérieur, la
permission n'existe pas et la notification est affichée sans demande.

## Écran de chat et fonctionnalités récentes

L'application reprend, côté mobile, les fonctions du minichat web :

- **Panneau « Sources prioritaires »** : liste des moteurs de recherche prioritaires
  (`priorityEngines`), modifiable et enregistrée via `setPriorityEngines` ;
- **Suggestions de conversations proches** : pendant la frappe dans le brouillon, un appel
  `similarConversations` (debounce de 400 ms) propose les conversations proches, ouvrables d'un
  geste ;
- **Ré-attachement au flux** : à l'ouverture d'une conversation dont le message assistant est en
  génération, `attachStream` reprend le suivi sans déclencher de nouvelle requête ; si un arrêt est
  demandé avant la trame « created », le flux est seulement détaché (la génération continue côté
  serveur, aucun appel `stop`) ;
- **Interrogation de secours** : pendant la génération, la conversation est interrogée
  périodiquement toutes les 3 s au cas où le flux serait tombé ;
- **Préréglages** : sélecteur des trois préréglages (`local`, `assistant`, `pro`) — un picto à
  gauche du champ, celui du préréglage courant, avec les tracés du web (loupe, casque, éclair) ; il
  ouvre un menu déroulant qui liste les trois préréglages avec leur picto, leur description
  (« Priorité vie privée · plus lent », « Données réelles de la maison · peut créer des alertes »,
  « Mistral · payant ») et une coche sur le préréglage courant ; dernier choix mémorisé
  (`AppSettings.lastPreset()`) ; les anciens noms mémorisés (`recherche`, `reflexion`,
  `investigation`, `local:deep`…) sont relus comme `local` ;
- **Mode par défaut du profil** : au démarrage, si aucun mode n'a été choisi sur l'appareil
  (`AppSettings.lastPreset()` null), l'application lit `GET /api/chat/preferences` via la fonction
  JNI `chatPreferences` et applique `defaultMode` ; un choix local explicite garde la priorité ;
- **Copie** : chaque message (utilisateur et assistant) a une action « Copier » dans sa ligne
  d'infos, qui copie le texte brut (pas le rendu markdown) via le presse-papiers Android ;
- **Payload middleware** : si une réponse porte un payload (champ `payload` des trames
  `done`/`stopped` et du JSON `GET conversation` ; détails dans le contrat HTTP-SSE du dépôt
  `dashboard`), un libellé « payload » (ou « payload (n appels) ») s'affiche dans la ligne d'infos
  et ouvre un dialogue avec le JSON indenté, sélectionnable et défilable ;
- **Sources repliées** : la liste des sources est remplacée par une ligne « Sources (n) » repliée
  par défaut, dépliable au clic ; les pastilles existantes sont conservées une fois dépliée ;
- **Suivi de génération monoligne** : le journal d'étapes (une ligne par étape) a cédé la place à
  une seule ligne dynamique — étape courante, progression, ETA, tronquée — la barre de progression
  restant en place ;
- **Rendu markdown** : rendu maison sans dépendance (titres, gras, code, liens cliquables,
  séparateurs) ; les tableaux GFM sont désormais rendus en grille (en-tête, cellules, alignements
  par colonne, défilement horizontal si trop large) au lieu du repli monospace ;
- **Dates relatives en français** (« à l'instant », « il y a 5 min »…) pour les messages et
  conversations ;
- **Erreur 409** : un message dédié signale qu'une génération est déjà en cours dans la
  conversation.

### Plein écran et insets

`targetSdk 36` impose le plein écran (contenu sous les encoches et sous la barre de navigation).
Sans traitement, la fenêtre était décalée vers le haut (barre de titre hors écran, contenu sous
l'encoche) ; une première correction faisait s'écraser le contenu à zéro quand le clavier
s'ouvrait, les insets étant comptés deux fois. Le montage retenu :

- `MainActivity` appelle `enableEdgeToEdge()` ;
- `AndroidManifest.xml` ajoute `android:windowSoftInputMode="adjustResize"` ;
- l'écran de chat utilise un `Scaffold` avec `contentWindowInsets = WindowInsets(0, 0, 0, 0)` ;
  la top bar réserve elle-même l'encoche et la barre d'état, et le composeur réserve
  `navigationBarsPadding()` + `imePadding()`.

L'identité d'installation push (64 hexadécimaux minuscules) est générée une fois par
`SecureRandom` puis conservée dans `SharedPreferences` (`AppSettings`) : elle survit à la
déconnexion, car elle identifie l'installation de l'application, jamais l'utilisateur. Elle est
posée sur le client par `setPushInstallation` avant chaque envoi.

## Construire et installer

Rien n'est à installer sur la machine hôte : `docker/android-build.Dockerfile` contient tout (JDK 17,
SDK Android API 36, build-tools 36.0.0, NDK 27.2.12479018, cibles Rust Android et `cargo-ndk`).

```bash
docker build -f docker/android-build.Dockerfile -t minichat-android-build docker
docker run --rm \
  -v "$PWD":/w \
  -v minichat-gradle-home:/opt/gradle-home \
  -v minichat-debug-keystore:/root/.android \
  -v minichat-cargo-registry:/usr/local/cargo/registry \
  -w /w/android minichat-android-build ./gradlew :app:assembleDebug
adb install -r android/app/build/outputs/apk/debug/app-debug.apk
```

Le volume `minichat-debug-keystore` conserve la clé de debug : sans lui, chaque build en conteneur en
génère une nouvelle et `adb install -r` échoue (`INSTALL_FAILED_UPDATE_INCOMPATIBLE`), il faut alors
désinstaller l'application avant de réinstaller.

La tâche Gradle `cargoNdkBuild` (branchée avant `preBuild`) construit la bibliothèque :

```
cargo ndk -t arm64-v8a -t armeabi-v7a -t x86_64 -o android/app/src/main/jniLibs build --release -p minichat-core --features minichat-core/jni
```

`android/app/src/main/jniLibs` (les `.so` produits) est ignoré par git. Pour ne compiler que
l'interface, `-Pminichat.skipNative=true` désactive la tâche.

Sans `keystore.properties` (jamais commité), la variante `release` est simplement non signée.

Le champ « URL du serveur » est pré-rempli avec `https://dendrijver.duckdns.org` ; le thème Compose
suit le mode clair ou sombre du système, et le fond de fenêtre natif (`values` / `values-night`) est
aligné dessus pour éviter tout texte sombre sur fond sombre.

## Politique réseau et stockage de session

- Cleartext HTTP limité aux domaines locaux (`localhost`, `127.0.0.1`, `10.0.2.2`, `10.0.3.2`) via
  `network_security_config.xml` — pratique pour un serveur de développement. Le trafic réel part en
  HTTPS : c'est le cœur Rust (`ureq` + rustls) qui applique TLS.
- La session (URL, identifiant, cookies) est stockée dans un `SessionStore` chiffré AES-GCM dont la
  clé est générée et conservée dans le Keystore Android (jamais dans l'APK) ; **le mot de passe
  n'est jamais conservé**. L'écriture est atomique (fichier temporaire) et la sauvegarde/
  restauration système est exclue par `data_extraction_rules.xml`.

## Vérification

Aucune toolchain Rust ni SDK Android n'est installé sur la machine de développement : les builds se
font dans des conteneurs (`rust:1` pour le cœur, `minichat-android-build` pour l'application).
Résultats réels :

- **`cargo test --workspace`** (dans `rust:1`) : **58 tests verts** — 30 unitaires, 16 tests
  d'intégration client HTTP (`crates/minichat-core/tests/client_http.rs`) et 12 tests d'intégration
  de la surface C (`crates/minichat-core/tests/ffi_abi.rs`), code de sortie 0.

  ```bash
  docker run --rm -v "$PWD":/w -w /w rust:1 cargo test --workspace
  ```

- **`bash scripts/check-jni.sh`** : construit `libminichat_core.so` (caractéristique `jni`) dans
  `rust:1`, compile le harnais Java `android/jni-harness` et l'exécute sur une JVM de bureau contre
  la bibliothèque native, avec un faux serveur HTTP local. **34 vérifications JNI vertes** (liaison
  des 24 symboles, conversion UTF-8, enveloppes JSON, flux complet jusqu'à `data:null`), code de
  sortie 0.

  ```bash
  bash scripts/check-jni.sh
  ```

- **`./gradlew :app:assembleDebug`** dans l'image `minichat-android-build` : `app-debug.apk` (21 Mo,
  signé avec la clé de debug) et `app-release-unsigned.apk` (17,7 Mo) produits ; `testDebugUnitTest`
  sans source ; `lintVitalRelease` sans erreur. L'APK embarque `libminichat_core.so` pour
  arm64-v8a (3,6 Mo), armeabi-v7a (2,4 Mo) et x86_64 (3,7 Mo).
- **Sur appareil** (Huawei ELE-L29, Android 10, API 29, arm64-v8a) : installation réussie, l'écran de
  connexion s'affiche correctement, et une connexion vers une adresse injoignable remonte
  `Connexion impossible : erreur de transport : … Connection refused (os error 111)`, message produit
  par le cœur Rust. Le pont JNI fonctionne donc **dans ART**, pas seulement sur JVM de bureau.

## Limites connues

- Le mode sombre n'a pas pu être constaté à l'écran : l'appareil de test (EMUI) ignore
  `adb shell cmd uimode night yes`. Le schéma Compose suit `isSystemInDarkTheme()` et `values-night`
  fournit le fond natif correspondant, mais seul le rendu clair a été vérifié visuellement.
- Sur l'appareil, seuls l'écran de connexion et un aller-retour JNI en erreur ont été exercés : le
  parcours complet (connexion réelle, conversation, envoi, flux SSE, reprise, notifications push)
  reste à dérouler avec un compte valide.
- Aucun émulateur (x86_64) n'a été lancé ; seul le `.so` x86_64 est vérifié, par le harnais JVM de
  bureau.
- **Tuer le processus annule la notification finale** : si l'application est fermée par le
  gestionnaire de tâches (balayage) ou par un gestionnaire d'énergie agressif (constructeurs OEM),
  le service de premier plan meurt avec le processus et la notification de fin n'est jamais postée ;
  la réponse terminée est simplement retrouvée dans la conversation au prochain lancement de
  l'application.

## Montage Termux (alternative sans APK)

Termux est une application Android libre qui fournit un environnement POSIX (bash, `coreutils`,
gestionnaire `pkg`) dans le stockage privé de l'application, avec un accès réseau ordinaire. Elle se
distribue par F-Droid et par les versions GitHub du projet, plus par le Play Store. Rien n'y est
spécifique au minichat : on y dépose un binaire ELF compilé pour `aarch64-linux-android` et on
l'exécute comme sur un poste Linux.

Pour un usage « CLI sur téléphone » sans APK, le binaire desktop suffit :

```bash
rustup target add aarch64-linux-android
cargo install cargo-ndk                     # sur la machine de build, pas sur le téléphone
cargo build --release --target aarch64-linux-android
adb push target/aarch64-linux-android/release/minichat /data/local/tmp/
# puis dans Termux : cp /data/local/tmp/minichat ~/bin/ && chmod +x ~/bin/minichat
```

Le répertoire `/data/local/tmp` n'est pas listable par Termux, mais un fichier dont le chemin est
connu peut y être lu et copié.

Le binaire n'utilise que TCP/TLS sortants : aucun service Android ni permission particulière n'est
nécessaire. `MINICHAT_CONFIG_DIR` permet de ranger la session dans le stockage Termux.
