# Interface graphique de bureau — d'un binaire Rust à une fenêtre egui

Question posée : **peut-on offrir une fenêtre de bureau au minichat sans dupliquer le client ?**
Oui : la crate `crates/minichat-gui` ajoute une couche d'affichage [egui]/[eframe] par-dessus le
même cœur `minichat-core` que le CLI, appelé directement en Rust, sans FFI
(`crates/minichat-gui/src/main.rs:1-6`). La crate produit à la fois une bibliothèque
(`minichat_gui`, `crates/minichat-gui/Cargo.toml:26-28`) et le binaire `minichat-gui`
(`crates/minichat-gui/Cargo.toml:30-32`) ; elle est membre du workspace (`Cargo.toml:2`).

## Le montage retenu

Sur le bureau, contrairement à Android, il n'y a aucune contrainte d'empaquetage qui impose de
passer par une bibliothèque native et un pont : le même exécutable peut embarquer le cœur et
l'interface. Le choix d'egui/eframe (dépendance `eframe = "0.32"`, `Cargo.toml:17`) garde tout en
Rust pur, sans dépendance native côté système.

| Montage desktop | Ce qui est livré | Frontière | Verdict |
|---|---|---|---|
| Binaire CLI | `minichat` (clap), sortie texte | Aucune : appel direct | Existant ; pas d'interface graphique |
| GUI egui/eframe | Binaire `minichat-gui`, fenêtre egui | Aucune : `minichat-core` appelé en Rust direct | **Montage implémenté** : un seul exécutable, zéro FFI, session partagée avec le CLI |
| Webview / Tauri | Binaire Rust + interface web dans une webview système | Pont IPC entre l'UI web et le cœur | Écarte le cœur du rendu, ajoute une couche HTML/JS et une toolchain front ; sans bénéfice ici |

Le contraste avec le montage Android est net : là, le système interdit d'exécuter un binaire et
impose un `.so` appelé par JNI par une coquille Kotlin (voir
[`docs/ANDROID.md`](ANDROID.md)) ; ici, aucun pont n'est nécessaire, la seule addition au cœur est
« une couche d'affichage egui et un fil de travail qui absorbe les appels bloquants »
(`crates/minichat-gui/src/main.rs:3-4`).

## Architecture

Le cœur est **bloquant** (`ureq`) : un appel peut durer toute la durée d'une génération. L'interface
ne l'appelle donc jamais directement (`crates/minichat-gui/src/backend.rs:1-8`) :

| Composant | Rôle | Référence |
|---|---|---|
| `backend.rs` | Fil de travail `minichat-gui-api` qui possède le `Client` de session, exécute les `Cmd` une par une et renvoie des `Evt` par canal `mpsc` ; la trame graphique les draine à chaque image (`drain`) | `backend.rs:181-188`, `backend.rs:230-238` |
| Flux SSE | Un fil par flux (`minichat-gui-stream-N`), avec un client bâti sur la **même jar de cookies** (`Client::with_jar`), pour qu'un `stop`, un chargement de quota ou un changement de conversation restent possibles pendant la génération | `backend.rs:570-615` |
| Annulation | Drapeau `Arc<AtomicBool>` par génération ; avant la trame `created`, l'arrêt ferme seulement la lecture (`CancelStream`), la génération se poursuit côté serveur | `backend.rs:583-584`, `backend.rs:683-689`, `backend.rs:71` |
| `state.rs` | État complet de l'application, **indépendant d'egui** : les écrans ne font que le dessiner, les intentions de l'opérateur sont des `Action` ; les transitions sont testables sans fenêtre | `state.rs:1-3`, `state.rs:38-66` |
| `app.rs` | Boucle egui : drain des événements, application des `Action`, disposition adaptative à trois colonnes (`WIDE_THRESHOLD` à 880 points, `INSPECTOR_THRESHOLD` à 1180 points) | `app.rs:17-19`, `app.rs:67-71`, `app.rs:80-122` |
| `theme.rs` | Jetons visuels (couleurs, espacements, rayons, largeurs de lecture) et application au style egui via `theme::apply`, appelée **une fois par contexte** depuis `GuiApp::ui` | `theme.rs:17-61`, `theme.rs:70` |
| `ui/` | Écrans purs : `login.rs`, `conversations.rs`, `chat.rs`, `inspector.rs`, éléments partagés `common.rs` | `crates/minichat-gui/src/ui/` |
| `format.rs` | Dates relatives, horodatage, progression, quota, compteur du composeur, extraction de domaine (`host_of`), libellés de mode et de niveau | `format.rs:140`, `format.rs:165`, `format.rs:173` |
| `markdown.rs` | Rendu markdown des réponses, aligné sur `chatLogic.js` du web | `markdown.rs:1-7` |
| `settings.rs` | Préférences persistées (`gui-settings.json`), sans aucun secret | `settings.rs:20-27` |

La passerelle inerte `Backend::inert()` absorbe les commandes sans réseau ni disque et sert aux
tests headless (`backend.rs:199-217`).

## Disposition adaptative

La fenêtre s'organise selon sa largeur disponible (`app.rs:80-122`) :

| Largeur | Disposition |
|---|---|
| ≥ 1180 pt | **Trois colonnes** : volet de navigation à gauche (240–340 pt, redimensionnable, dessin borné à 290 pt), conversation au centre, panneau d'inspection à droite (260–340 pt, redimensionnable) |
| 880–1180 pt | **Deux colonnes** : navigation + conversation ; le panneau d'inspection, s'il est ouvert, devient une fenêtre superposée ancrée en haut à droite (`ui::inspector::draw_overlay`, `app.rs:118-122`) |
| < 880 pt | **Disposition empilée** : un écran par vue, avec bouton « < » de retour aux conversations dans l'en-tête du fil (`ui/chat.rs:64-70`) |

Les seuils sont des constantes : `WIDE_THRESHOLD = 880.0` (`app.rs:17`) et
`INSPECTOR_THRESHOLD = 1180.0` (`app.rs:19`). Le panneau d'inspection est ouvert par défaut pour la
troisième colonne (`state.rs:199`) ; sa bascule est l'intention `Action::ToggleInspector`
(`state.rs:61`) et son ouverture sur une section donnée, `Action::ShowInspector(InspectorTab)`
(`state.rs:63`). En dessous de 1180 pt, le tiroir superposé n'apparaît qu'après une demande
explicite, jamais au lancement : `AppState::inspector_requested` (`state.rs:202`) n'est armé que par
ces deux intentions.

### Volet de navigation (`ui/conversations.rs`)

- Marque « Minichat » et déconnexion en tête (`ui/conversations.rs:60-72`).
- Bouton principal « + Nouvelle conversation » (`ui/conversations.rs:29`).
- Champ « Rechercher une conversation… » : le filtrage est **local** (`state.rs:283-295`), il ne
  déclenche aucune commande réseau (`ui/conversations.rs:41`).
- Navigation Conversations / Historique / Sources prioritaires (`ui/conversations.rs:79-96`) ;
  « Sources prioritaires » ouvre le panneau d'inspection sur l'onglet Sources.
- Liste : intitulé de section « RÉCENT » ou « ARCHIVÉES » (mise en majuscules par
  `theme::section_label`, `theme.rs:193-198`, texte à `ui/conversations.rs:48-53`) ; lignes sans
  bordure, fond `ACCENT_SOFT` et trait d'accent `ACCENT` de 3 pt à gauche si sélectionnée
  (`ui/conversations.rs:159`, `ui/conversations.rs:214-221`), titre et aperçu tronqués, date
  relative, pastille « en cours » (`ui/conversations.rs:202`). Les actions Archiver/Supprimer ne
  sont visibles que dans le menu « … » de chaque ligne (`ui/conversations.rs:175-199`).
- Pied : quota réel et domaine du serveur (`format::host_of`) avec actualisation
  (`ui/conversations.rs:245-269`).

### Panneau d'inspection (`ui/inspector.rs`)

Remplace l'ancien volet repliable « Sources prioritaires ». Deux onglets
(`state.rs:26-33`, `ui/inspector.rs:47-62`) :

- **Sources** : liste des sources prioritaires (10 maximum, compteur « n/10 »), chaque entrée
  affichée par son domaine (`format::host_of`), retrait par bouton « × », champ d'ajout.
- **Recherche** : mode de génération et état de la recherche en cours.

Le même contenu est dessiné dans la colonne de droite (`draw`) ou dans la fenêtre superposée
(`draw_overlay`, ancrée en haut à droite, fermable, `ui/inspector.rs:17-30`).

### Fil de conversation (`ui/chat.rs`)

- En-tête : titre tronqué, pastille Local/Pro issue du préréglage (`ui/chat.rs:73-83`),
  sélecteur de mode, bouton Archiver, menu « … » pour l'archivage et la suppression, bascule « » /
  « « » du panneau d'inspection (`ui/chat.rs:49-56`, `ui/chat.rs:86-103`).
- Messages de l'opérateur : bulle teintée alignée à droite, 560 pt maximum
  (`theme::USER_BUBBLE_WIDTH`, `theme.rs:61`, `ui/chat.rs:234-258`).
- Réponses assistées : pleine largeur bornée à 860 pt (`theme::READING_WIDTH`, `theme.rs:59`),
  métadonnées discrètes « Minichat · moteur · heure · statut » (`ui/chat.rs:291-317`).
- Sources : ligne « Sources (n) » repliée par défaut, dépliable au clic, l'état de dépliage étant
  mémorisé par message (`HashSet` dans `AppState`, `ui/chat.rs:378-379`) ; une fois dépliée, chaque
  source occupe une ligne : numéro, titre tronqué, domaine et lien externe « ↗ »
  (`ui/common.rs:126-160`), à la place de l'ancienne liste de liens bleus.
- Copie : bouton discret sur chaque message (utilisateur et assistant) et sur la réponse en cours
  de génération (`ui/chat.rs:374`, `ui/chat.rs:458`) ; il copie le texte brut et signale l'action
  par le bandeau « Copié » de la notice existante.
- Payload middleware : libellé « payload » ou « payload (n) » dans la ligne meta, s'il est
  renseigné (`ui/chat.rs:321-339`) ; il ouvre une fenêtre egui redimensionnable avec le JSON
  indenté, sélectionnable, et un bouton « Copier » (`app.rs:428`, `app.rs:450`).
- Génération en cours : phase lisible (`Streaming::phase_label`, `state.rs:135-143`), suivi
  monoligne (une seule ligne dynamique : étape courante, progression, ETA, tronquée — le journal
  d'étapes a disparu), progression lissée, texte reçu, bouton « Arrêter » (`ui/chat.rs:318-360`,
  `ui/common.rs:161-166`).
- Composeur encadré, avec sélecteur de mode ; envoi désactivé si le brouillon est vide ou si une
  génération est en cours ; Entrée envoie, Maj+Entrée insère un saut de ligne (convention
  inchangée) ; le compteur de caractères n'apparaît qu'au-delà de 90 % de la limite de 4000
  (`ui/chat.rs:400-403`, `format.rs:13`).
- Anti double-envoi : `Action::Send` est ignoré pendant qu'une génération est en cours sur la
  conversation ouverte (`app.rs:249-254`).
- Défilement : le fil ne suit la fin du flux (`follow_bottom`, `state.rs:203`) que si l'opérateur
  y était déjà — relire plus haut ne provoque pas de saut (`ui/chat.rs:194`, `ui/chat.rs:218-221`).

### Rendu markdown

Le souffle vertical entre blocs est géré par une fonction privée `espacement()` appliquée via
`TextFormat::line_height` sur un paragraphe vide (`markdown.rs:172`, `markdown.rs:215-223`) ; les
séparateurs de règle sont rendus en tirets cadratins (`markdown.rs:307`). Les tableaux GFM sont
rendus en `egui::Grid` : en-tête, cellules et alignements par colonne déduits de la ligne de
séparateur (`markdown.rs:41`, `markdown.rs:453`). Le contenu produit reste inchangé par rapport à
l'ancien rendu.

## Contrainte de glyphes

Les polices embarquées par egui 0.32.3 ne couvrent pas tous les symboles usuels : `＋ ⏻ ✕ ▾ ▼ ✓ ○ ●
⟩ ⟨ ←` manquent et se rendent en carré de remplacement. Les libellés de l'interface n'utilisent
donc que des caractères vérifiés présents : `+ × » « ✔ … ↗ • ·`. **Ne pas réintroduire les
caractères non couverts** dans les libellés (constaté par une sonde de rendu).

## Correspondance avec le minichat web

| Fonctionnalité web | État dans l'application de bureau |
|---|---|
| Connexion (URL, identifiant, mot de passe) | Implémentée, champs identiques au web (`ui/login.rs:23`, `ui/login.rs:31`, `ui/login.rs:39`) ; validation à la touche Entrée (`ui/login.rs:45`) |
| Appareil de confiance et son nom | Case « Faire confiance à cet appareil » et champ « Nom de l'appareil » affiché si cochée (`ui/login.rs:48`, `ui/login.rs:56-60`) |
| Liste : navigation Conversations / Historique | Volet de navigation à trois entrées, dont Historique (`ui/conversations.rs:79-96`) ; section « ARCHIVÉES » quand les archives sont affichées (`ui/conversations.rs:48-53`) |
| Liste : aperçu, date relative, pastille « en cours » | Aperçu tronqué du dernier message (`ui/conversations.rs:228-231`), date relative (`ui/conversations.rs:207-209`, formatée par `format.rs:50`), pastille « en cours » (`ui/conversations.rs:202`) |
| Recherche locale dans la liste | Champ « Rechercher une conversation… », filtrage local par titre et aperçu, sans appel réseau (`ui/conversations.rs:41`, `state.rs:283-295`) |
| Création, archivage, suppression avec confirmation | Création (bouton « + Nouvelle conversation ») ; archivage et suppression uniquement dans les menus « … » (`ui/conversations.rs:175-199`) ; suppression derrière une fenêtre de confirmation (`ui/common.rs:56`) |
| Conversation : bulles, horodatage, statuts | Bulle utilisateur à droite (`ui/chat.rs:234-258`), métadonnées de la réponse avec heure et statut (`ui/chat.rs:291-317`) |
| Markdown sûr | Rendu texte pur, aucune balise interprétée, donc aucune injection ; titres, listes, blocs de code, gras/italique/code, tableaux GFM, séparateurs (`markdown.rs:1-7`, `markdown.rs:391`) |
| Sources cliquables | Ligne « Sources (n) » repliée par défaut (état mémorisé par message), une ligne par source avec lien externe une fois dépliée (`ui/chat.rs:378-379`, `ui/common.rs:126-160`) |
| Bouton Réessayer | Affiché sur les messages en erreur (`ui/chat.rs:283-288`) |
| Composeur : trois préréglages avec descriptions | Les trois préréglages du web dans son ordre (`Local`, `Assistant`, `Pro` — `state.rs:10-11`), sélecteur avec description en info-bulle, dans l'en-tête et le composeur (`ui/chat.rs:149-172`). Les anciens préréglages `recherche`/`reflexion`/`investigation` enregistrés dans `gui-settings.json` sont relus et ramenés à `Local` |
| Compteur n/4000 | `format::counter_label`, format « 42/4000 », affiché seulement au-delà de 90 % de la limite (`format.rs:13`, `format.rs:182`, `ui/chat.rs:400-403`) |
| Entrée pour envoyer, Maj+Entrée pour un saut de ligne | Entrée seule envoie (le saut de ligne inséré est retiré), Maj/Ctrl/Cmd+Entrée insère ; envoi bloqué pendant une génération (`app.rs:249-254`) |
| Flux SSE : suivi des étapes | Ligne unique dynamique (étape courante, progression, ETA, tronquée) à la place du journal d'étapes (`ui/common.rs:161-166`) |
| Progression lissée et monotone, ETA | `smoothed_progress` garantit une barre monotone et lissée ; libellé « 42 % · reste ~8 s » avec ETA ou temps écoulé (`format.rs:92-111`, `ui/common.rs:162-200`) |
| Texte en direct | Jetons accumulés dans `Streaming.text` et affichés dans la bulle de génération (`state.rs:65-79`, `ui/chat.rs:318-360`) |
| Messages d'attente (Waiting) | Message d'attente d'une relance automatique avec délai annoncé, en couleur d'avertissement (`state.rs:112-116`, `ui/common.rs:162-200`) |
| Arrêt d'une génération | Bouton « Arrêter » dans la bulle de génération (`ui/chat.rs:336-341`) et dans le composeur (`ui/chat.rs:407-412`) |
| Ré-attachement à une génération en cours | À l'ouverture d'une conversation dont le message assistant est en génération, le flux existant est rejoué via `Cmd::Attach`, sans rien déclencher (`app.rs:452-467`) |
| Conversations similaires | Recherche après 400 ms de pause de saisie, comme le web, avec fenêtre de suggestions (`app.rs:22`, `app.rs:126-155`) |
| Sources prioritaires | Onglet « Sources » du panneau d'inspection : liste, retrait par « × », ajout, 10 maximum avec compteur (`ui/inspector.rs:83-157`) |
| Quota | Quota réel dans le pied du volet avec bouton « Actualiser » (`ui/conversations.rs:245-269`) |
| Disposition adaptative | Trois colonnes au-delà de 1180 pt, deux au-delà de 880 pt, empilée sinon, inspecteur en fenêtre superposée entre les deux (`app.rs:17-19`, `app.rs:80-122`) |

## Hors périmètre volontaire

| Écart | Justification |
|---|---|
| Jeu de l'attente du web | Exclu du contrat client, comme pour le CLI (voir la section « Couverture du contrat » du `README.md`) |
| Notification push locale | L'en-tête `X-Push-Installation` n'est posé que si la variable `MINICHAT_PUSH_INSTALLATION` est définie et bien formée (64 hexadécimaux) ; aucun service de poussée (FCM/APNs) n'est utilisé : la notification de fin de génération est levée par l'application elle-même (voir la section suivante) |
| Révocation des appareils de confiance | Page serveur du backend, pas une API cliente |
| Thème sombre | Le minichat web n'en a pas ; le thème clair est fixé au démarrage (`main.rs:25-26`) |
| Polling de secours (`watch` du CLI) | Le ré-attachement SSE au retour sur une conversation en génération le remplace (`app.rs:452-467`) |
| Recherche de conversations côté serveur | Le champ du volet filtre localement la liste déjà chargée ; il n'existe pas de recherche distante |
| Renommage d'une conversation | Aucun contrôle de renommage dans l'interface |

## Niveau `local`, fermeture en tâche de fond et notification

Le tableau de bord a fusionné ses trois niveaux locaux (`standard`, `deep`, `research`) en un seul
niveau **`local`** (priorité vie privée, plus lent) : le composeur propose désormais **trois
préréglages** — `Local`, `Assistant`, `Pro` — et le corps de la requête envoie `level: "local"`
(`crates/minichat-core/src/models.rs`, `Preset::parts()`). Les anciennes valeurs restent acceptées à
la lecture (fichier de préférences, réponse du serveur, CLI) et sont ramenées à `local`.

Une génération `local` peut durer plusieurs minutes : **fermer la fenêtre ne quitte pas
l'application** (`app.rs`, `eframe::App::on_close_event`). La fenêtre est seulement cachée
(`ViewportCommand::Visible(false)`) et le processus continue en tâche de fond, fil de flux SSE
compris — la génération n'est jamais perdue. L'intégration au plateau (zone de notification) utilise `ksni` (protocole StatusNotifierItem sur
D-Bus, en Rust pur via zbus — aucune dépendance C, `crates/minichat-gui/src/tray.rs`) :

- clic sur l'icône du plateau → menu ; **« Ouvrir Minichat »** rouvre la fenêtre (et l'événement de
  clic rouvre la fenêtre concernée), **« Quitter »** termine réellement le processus ;
- quand une génération atteint son état final (`done` ou `error`) pendant que la fenêtre est
  cachée, une notification du système est levée par `notify-rust`
  (`crates/minichat-gui/src/notify.rs`, D-Bus sur Linux) ; son clic rouvre la fenêtre.

La notification n'est levée que si la fenêtre est cachée au moment de la fin : un opérateur déjà
devant la fenêtre n'est pas dérangé. Si le plateau est indisponible (par exemple Wayland sans
StatusNotifier), l'application tourne quand même en tâche de fond et la notification reste
fonctionnelle ; seule l'icône du plateau manque. Sur les cibles non Linux, plateau et notification
sont neutralisés à la compilation (`cfg(target_os = "linux")`) : Windows compile sans eux et le
processus continue en tâche de fond, sans notification.

## Session et préférences

La session (cookies de session PHP et `dashboard_trusted_device`) reste celle du CLI :
`session.json` dans le répertoire de configuration du cœur
(`crates/minichat-core/src/config.rs:48`), écrit avec des permissions 0600 sous Unix
(`crates/minichat-core/src/config.rs:81-86`). Le répertoire est résolu par
`MINICHAT_CONFIG_DIR`, puis `XDG_CONFIG_HOME/minichat`, puis `~/.config/minichat`
(`crates/minichat-core/src/config.rs:34-38`). Les cookies ne sont jamais copiés ailleurs : le
binaire GUI lit et réécrit ce même fichier via le cœur (`backend.rs:380-388`).

Les préférences d'affichage vivent à côté, dans `gui-settings.json`
(`settings.rs:20-27`, chemin `settings.rs:64`) : URL du serveur, identifiant, préréglage du
composeur (`Option<Preset>` : absent tant qu'aucun choix explicite n'a été fait), case appareil de
confiance. Quand aucun préréglage n'est enregistré, la GUI lit `client.preferences()`
(`GET /api/chat/preferences`) au démarrage et applique `defaultMode`, sans jamais écraser un choix
explicite — celui-ci n'est pas persisté non plus. **Aucun secret** n'y est écrit — ni mot de
passe, ni
cookie ; un fichier absent ou illisible retombe sur les valeurs par défaut (`settings.rs:44-49`),
et l'enregistrement crée le répertoire au besoin (`settings.rs:52-62`). L'URL par défaut est celle
du CLI et d'Android (`settings.rs:13`).

## Construction, lancement et vérification

Aucune toolchain Rust n'est installée sur la machine de développement : la compilation et les tests
passent par Docker, comme pour le reste du dépôt.

```bash
# Build (binaire dans target/release/minichat-gui)
docker run --rm -v "$PWD":/w -w /w rust:1 cargo build --release -p minichat-gui

# Tests (sans écran : les tests de la GUI n'en ouvrent pas)
docker run --rm -v "$PWD":/w -w /w rust:1 cargo test --workspace
```

La fenêtre exige un serveur graphique (X11 ou Wayland) sur la machine hôte : le conteneur `rust:1`
n'en fournit pas, on n'y lance donc que la compilation et les tests. Les tests unitaires de la GUI
(`format.rs`, `markdown.rs`, `settings.rs`), les tests headless
(`crates/minichat-gui/tests/headless.rs`) et les tests de rendu de la refonte
(`crates/minichat-gui/tests/refonte_ui.rs`) tournent sans écran.

### Résultats réels

| Vérification | Résultat |
|---|---|
| `cargo test --workspace` dans `rust:1` | **100 tests verts**, 0 échec, code de sortie 0 : 30 unitaires du cœur, 16 `client_http.rs`, 12 `ffi_abi.rs`, 14 unitaires de la GUI (`format`, `markdown`, `settings`), 10 headless `crates/minichat-gui/tests/headless.rs` et 18 `crates/minichat-gui/tests/refonte_ui.rs` |
| Vérification visuelle dans un conteneur `rust:1` + Xvfb + ImageMagick | Fenêtre capturée en 1280×900 (trois colonnes), 700×800 et 520×820 (empilé, inspecteur en fenêtre superposée) : hiérarchie des volets, troncature des titres, sources repliables et composeur conformes |

### Construction Windows (cible x86_64-pc-windows-gnu)

Le client de bureau se compile aussi pour Windows sans toolchain locale : l'image Docker
`docker/windows-build.Dockerfile` (tag `minichat-windows-build`) fournit Rust, MinGW-w64
(`gcc-mingw-w64-x86-64`, lignes 12-16 du Dockerfile) et la cible `x86_64-pc-windows-gnu`
(`rustup target add`, ligne 19) ; l'éditeur de liens est posé par la variable
`CARGO_TARGET_X86_64_PC_WINDOWS_GNU_LINKER` (ligne 21). La cible `gnu` ne demande pas Visual
Studio : elle s'appuie sur MinGW-w64, pas sur la toolchain MSVC.

```bash
# Construction de l'image (une fois)
docker build -f docker/windows-build.Dockerfile -t minichat-windows-build docker

# Compilation croisée du client graphique pour Windows
docker run --rm -v "$PWD":/w -w /w minichat-windows-build cargo build --release --target x86_64-pc-windows-gnu -p minichat-gui
```

Le binaire produit est `target/x86_64-pc-windows-gnu/release/minichat-gui.exe`
(`docker/windows-build.Dockerfile:5`). Il est autonome : aucun runtime n'est à installer côté
Windows (`docker/windows-build.Dockerfile:4`). L'exécutable n'est pas signé numériquement :
Windows peut afficher un avertissement SmartScreen (« Windows a protégé votre ordinateur ») au
premier lancement ; il faut alors choisir « Exécuter quand même ».

L'artéfact Windows publié est l'exécutable **strippé** (`x86_64-w64-mingw32-strip`, 14 148 608
octets), compressé en zip avec les outils de la même image (6 347 061 octets).

### Construction Linux (artéfact publié)

Le binaire Linux destiné au téléchargement est construit sur une base **ancienne** (`rust:1-bullseye`,
glibc 2.31) : une construction dans `rust:1` exige `GLIBC_2.39` et exclurait Debian 12, Ubuntu 22.04
ou 24.04. Le binaire obtenu ne demande que `GLIBC_2.30`, puis il est strippé.

```bash
# construction dans la base ancienne
docker run --rm -v "$PWD":/w -w /w rust:1-bullseye cargo build --release -p minichat-gui

# allègement puis archive (le fichier doit s'appeler minichat-gui dans l'archive)
strip -o target/minichat-gui-linux target/release/minichat-gui
mkdir -p target/pub-linux && cp target/minichat-gui-linux target/pub-linux/minichat-gui
tar -C target/pub-linux --owner=0 --group=0 --numeric-owner \
  -czf minichat-gui-linux-x86_64.tar.gz minichat-gui
```

### Distribution

Les artefacts publics du projet sont servis par le tableau de bord (projet `dashboard`), selon le
modèle des APK du projet watchdog :

| Artefact | URL |
|---|---|
| Page de téléchargement | `https://dendrijver.duckdns.org/apk/minichat/` |
| APK Android release (signé ; `com.anthony.minichat`, `android/app/build.gradle.kts:26` ; Android 8.0, `minSdk = 26` à `android/app/build.gradle.kts:27`) | `https://dendrijver.duckdns.org/apk/minichat/minichat-release.apk` |
| Archive Linux du client de bureau | `https://dendrijver.duckdns.org/apk/minichat/minichat-gui-linux-x86_64.tar.gz` |
| Archive Windows du client de bureau | `https://dendrijver.duckdns.org/apk/minichat/minichat-gui-windows-x86_64.zip` |

Le mécanisme est celui du projet watchdog : les fichiers sont déposés dans le volume Docker
`dashboard-prod_apk_media`, monté sur `/srv/apk` dans le conteneur du tableau de bord, et servis en
lecture seule par Apache. Le volume étant persistant, les artefacts survivent aux redéploiements du
tableau de bord. Le téléversement se fait en SSH avec le compte `deploy@` sur le serveur ; aucun
dépôt Git ni GitHub Releases n'intervient dans la distribution.

```bash
# dépôt d'un fichier dans le volume servi (motif du projet watchdog)
ssh deploy@217.154.14.130 \
  "docker run --rm -i --entrypoint sh -v dashboard-prod_apk_media:/srv/apk caddy:2-alpine \
     -c 'cat > /srv/apk/minichat/minichat-gui-linux-x86_64.tar.gz'" \
  < minichat-gui-linux-x86_64.tar.gz
```

L'index `/apk/` liste les deux projets (Watchdog et Minichat) ; la page `/apk/minichat/` détaille les
trois artefacts, leurs prérequis, leurs empreintes SHA-256 et les commandes de vérification.

### Signature de l'APK release

La variante release n'est signée que si `android/keystore.properties` existe
(`android/app/build.gradle.kts:12-42`) ; sans ce fichier, `assembleRelease` produit un APK non signé.
Le magasin `android/minichat-release.jks` (alias `minichat`, RSA 4096, validité 10000 jours,
`CN=Minichat, O=Anthony, C=FR`) et son mot de passe sont exclus du suivi par `.gitignore`. La
signature obtenue est le schéma v2, suffisant pour `minSdk = 26`. **Conserver ce magasin** : toute
mise à jour publiée doit être signée avec la même clé, sinon Android refuse l'installation par-dessus
l'application existante.

### Vérifications de publication

| Contrôle | Résultat |
|---|---|
| `curl -sI .../minichat-release.apk` | HTTP 200, `content-type: application/vnd.android.package-archive`, 17 842 261 octets |
| `curl -sI .../minichat-gui-linux-x86_64.tar.gz` | HTTP 200, `content-type: application/x-gzip`, 7 802 743 octets |
| `curl -sI .../minichat-gui-windows-x86_64.zip` | HTTP 200, `content-type: application/zip`, 6 347 061 octets |
| `curl -sI .../` (page) | HTTP 200, `content-type: text/html`, 3 139 octets |
| Empreintes des fichiers **téléchargés** depuis le lien public | APK `bce735fb61a01b87b8eb9acda9fbe74d468f4bd9c340144db6d09047fb1053c2`, archive Linux `d231b8df41b88de44f5c937739018031fc0f18acf0ddc6aab426b92455302cd5`, archive Windows `0fb628d34ad5d251fdfe936e151a0a89fb4f65e089a0bebb822ee63d650324d9` — identiques aux empreintes locales (publication du 2026-12-13, APK republié le même jour avec la correction d'envoi ; artefacts précédents conservés dans `/srv/apk/minichat/backup-20261213-2200/` et `backup-20261213/`) |
| `objdump -T minichat-gui` (binaire Linux) | symboles `GLIBC` jusqu'à `GLIBC_2.30` : exécutable sur Debian 11+ et Ubuntu 20.04+ |
| Binaire Linux de l'archive lancé en conteneur (`rust:1` + Xvfb, `MINICHAT_CONFIG_DIR` isolé) | fenêtre ouverte sur l'écran de connexion, processus vivant au bout de 10 s : l'artéfact publié démarre avec l'interface refondue |
| `apksigner verify --print-certs` sur l'APK | signature valide (v2), `CN=Minichat, O=Anthony, C=FR`, RSA 4096 |
| `objdump -p minichat-gui.exe` | `Subsystem 00000002 (Windows GUI)` : aucune fenêtre de console, imports limités aux DLL système Windows |

## Limites connues

- Si l'opérateur quitte vraiment l'application (élément « Quitter » du plateau) ou si la session de
  bureau se termine, **aucune notification ne sera levée** et la réponse terminée ne sera
  consultable qu'au prochain lancement (elle est conservée côté serveur).
- La vérification visuelle a été faite en conteneur (`rust:1` + Xvfb + ImageMagick) sur des captures
  1280×900, 700×800 et 520×820 ; aucune session n'a encore été menée contre un serveur réel depuis
  cette application : le flux SSE et le composeur restent à valider en usage réel.
- Les liens du markdown sont rappelés sous le message (« Liens : ») plutôt que cliquables en ligne
  dans le texte (`markdown.rs:273-299`) ; les sources structurées, elles, sont cliquables
  (`ui/common.rs:126-160`).
- Les libellés sont contraints au jeu de glyphes couvert par les polices embarquées d'egui 0.32.3
  (voir la section « Contrainte de glyphes ») : tout nouveau symbole doit être vérifié avant usage.
