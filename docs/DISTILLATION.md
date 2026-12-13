# Distillation nocturne (Minichat local vs modèle enseignant)

Run nocturne qui rejoue les conversations du Minichat sur le modèle local
LFM3, interroge un modèle enseignant **OpenRouter** sur exactement le même
contexte, et exporte un jeu de **candidats d'entraînement** anonymisé (JSONL).

Ce document est la référence d'exploitation. La conception transverse (rôle des
serveurs, pipeline du chat) reste dans le dossier `architecture/` hors dépôt
(`architecture/distillation-lfm3.md`).

## 1. Ce que fait le run

Pour chaque tour utilisateur terminé de la journée locale ciblée :

1. lecture du préfixe de conversation, en **lecture seule** ;
2. caviardage local (courriels, téléphones, secrets, IBAN, adresses, URL…)
   puis scan de contrôle ; un tour douteux est **écarté**, jamais envoyé ;
3. récupération web **unique** (planification → SearXNG → extraction plein
   texte), le même cliché servant aux deux modèles ;
4. appel du modèle enseignant, avec politique de confidentialité stricte ;
5. rejeu local LFM3 avec **le même prompt** et le même cliché ;
6. export JSONL déterministe + journal d'exécution.

Les deux modèles reçoivent donc des messages identiques : seule la cible change.
L'équivalence de contexte est enregistrée (`retrieval.context_equivalence`).

## 2. Découverte de l'environnement (état vérifié)

| Élément | Valeur constatée | Preuve |
|---|---|---|
| Historique des conversations | MySQL, tables `chat_conversation` / `chat_message` (Doctrine, `dashboard_user`) | `symfony/src/Entity/ChatMessage.php`, migration `Version20261204153814.php` |
| Rôles stockés | `user` / `assistant` uniquement (pas de message `system` en base) | `symfony/src/Enum/ChatMessageRole.php` |
| Tour terminé | message assistant `status = done` (terminal : `done`, `error`, `stopped`) | `symfony/src/Enum/ChatMessageStatus.php` |
| Niveaux rejouables | `local` (niveau fusionné, éligible à la distillation) ; les niveaux `research` et `assistant` ont leur propre pipeline, hors V1 | `symfony/src/Enum/ChatMessageLevel.php`, `TurnCandidate.php:56` |
| Sources archivées | `chat_message.sources` = `{id,title,url}` seulement (aucun extrait, aucun score) | `Version20261204173704.php` |
| Pipeline local | `ChatResearchService` (planification, SearXNG, extraction, synthèse) + `ChatMiddlewareClient` | `symfony/src/Service/Chat/` |
| Modèle local | middleware `POST /v1/chat/completions` avec `level=standard`, sur `127.0.0.1:8090` côté serveur public (tunnel inverse `research-tunnel.service` depuis le serveur home) | `config/services.yaml`, `research-tunnel.service` |
| Extraction plein texte | `POST /extract` du middleware (trafilatura, cache 7 j), limites 15 URL / 6 000 caractères | `local-research-agent/middleware.py`, `extractor.py` |
| Base de production | MySQL 8 sans port publié → le run doit tourner **sur le serveur public** | `compose.prod.yml` |

Le cahier des charges initial supposait un service Node.js appelant
`http://127.0.0.1:8088` (`app.py`). La découverte montre que `app.py` est une UI
de recherche autonome que le Minichat n'appelle jamais : le vrai pipeline est
celui des services PHP ci-dessus, joint par le middleware. L'implémentation
réutilise donc directement ce code (voir §3).

## 3. Architecture retenue

Le code vit dans le dépôt `dashboard` (aucune duplication de prompt, aucun
second pipeline de récupération) :

| Fichier | Rôle |
|---|---|
| `symfony/src/Service/Distill/DistillRunner.php` | orchestration d'un run, reprise, arrêts |
| `symfony/src/Service/Distill/TurnReader.php` | SELECT en session MySQL read-only, découpage des tours (fonctions pures testables) |
| `symfony/src/Service/Distill/Anonymizer.php` | caviardage déterministe + scan post-caviardage |
| `symfony/src/Service/Distill/OpenRouterTeacher.php` | quota `/key`, appel `/chat/completions`, politique stricte |
| `symfony/src/Service/Distill/CheckpointStore.php` | état de reprise JSON privé (0600), écriture atomique |
| `symfony/src/Service/Distill/DistillExporter.php` | JSONL déterministe (régénéré + renommage atomique) et journal |
| `symfony/src/Service/Distill/DistillRecordValidator.php` | contrôle du contrat d'export avant écriture |
| `symfony/src/Service/Distill/DistillWindow.php` | fenêtre d'exécution et bornes de journée locale |
| `symfony/src/Command/Distill*Command.php` | `app:distill:inspect`, `app:distill:run`, `app:distill:fill`, `app:distill:context:build`, `app:distill:canary` |
| `symfony/src/Service/Distill/SyntheticTaskGenerator.php` | tâches 100 % synthétiques du mode « fill » (sujets, graines, aucun contenu utilisateur) |
| `symfony/src/Service/Distill/FillRunner.php` | boucle fill : quota (marge, plafond journalier, rythme), export des tâches synthétiques |
| `symfony/src/Service/Distill/TeacherQuotaGuard.php` | garde-fous de quota partagés (lecture `/key` avant chaque appel, marge, intervalle, fail-closed) |
| `symfony/src/Service/Distill/ContextDraftBuilder.php` | brouillon de contexte : filtrage des JSONL, condensation par le teacher, écriture versionnée |
| `symfony/src/Service/Chat/ChatResearchService.php` | ajout de `retrieveForPrefix()`, `synthesisMessagesForPrefix()`, `replayWithSnapshot()` (mêmes prompts, historique fourni) |
| `symfony/src/Service/Chat/ChatContextBuilder.php` | ajout de `buildSynthesisFromMessages()` (sans lecture en base, sans profil/mémoire) |

Les unités systemd, le script d'installation et le modèle de variables vivent
hors dépôt, dans `~/Nextcloud/Logiciels/lfm3-distill/` (paquet de déploiement,
comme `doc-classifier` et `Caddy-front`).

Deux écarts assumés au cahier des charges :

- **Pas de SQLite** pour l'état : l'extension `pdo_sqlite` n'est pas compilée
  dans l'image PHP du projet. L'état est écrit en JSON privé (0600) hors de la
  base métier, plutôt que dans `KeyValue` : ce n'est pas de l'état applicatif du
  tableau de bord, il doit rester exportable et supprimable indépendamment.
- **Pas de détection NER locale** (aucun modèle hors ligne installé côté PHP) :
  le caviardage repose sur des reconnaissance par expressions régulières, une
  liste de sujets exclus et un scan de contrôle, avec `redaction_confidence`
  dégradée en conséquence. Un tour douteux est écarté.

## 4. Fenêtre d'exécution

| Créneau (Europe/Paris) | Service |
|---|---|
| 00:00 → 02:00 | `doc-classifier` (`--until 02:00`, ramené de 06:00) |
| 02:00 → 04:00 | `app:distill:run --live --until 04:00`, puis `app:distill:context:build --origin=chat --live`, puis `app:distill:fill --live --until 04:00` |

Les trois étapes partagent le même middleware LLM local : ne pas décaler l'une sans
revoir les autres. Le brouillon de contexte passe **avant** le fill pour ne jamais
tomber sur le 429 d'épuisement du quota, et il est poussé puis installé sur
home-server dans la foulée (§5.4).

**Configuration cible** : l'étape `context:build` de la nuit sera lancée avec
`--base=middleware` pour repartir du bloc installé et le compléter (§5.3). L'option
n'existe en production qu'après déploiement de la version correspondante : tant que
l'unité déployée ne la passe pas, la nuit continue de reconstruire le contexte
depuis zéro. Une étape en échec marque l'unité en échec sans
empêcher les suivantes de s'exécuter. L'échéance est aussi vérifiée par le code
(`DistillWindow`) : un run démarré à 02:00 s'arrête proprement à 04:00, état sauvegardé.

Les deux fenêtres sont exprimées en **heure de Paris** et chacune est rendue
explicite côté système, un décalage d'une heure suffisant à les faire mordre :
le serveur public est en UTC (`OnCalendar=*-*-* 02:00:00 Europe/Paris` dans
`lfm3-distill.timer`) et le conteneur du doc-classifier aussi
(`TZ=Europe/Paris` dans son compose, sinon son `--until 02:00` valait 03:00
heure de Paris).

## 5. Commandes

```bash
# Inventaire en lecture seule (aucun contenu affiché)
bin/console app:distill:inspect --date=2026-12-09

# Simulation : lecture, caviardage, écriture d'état ; aucun appel réseau
bin/console app:distill:run --dry-run --limit=3

# Run réel borné à la fenêtre
bin/console app:distill:run --live --until 04:00

# Canari synthétique (une requête, aucun contenu privé)
bin/console app:distill:canary --live

# Mode fill : tâches synthétiques sur le quota restant (simulation par défaut)
bin/console app:distill:fill --max 3
bin/console app:distill:fill --live --until 04:00

# Brouillon de contexte : filtrage puis condensation par le teacher
bin/console app:distill:context:build --input=var/distill/output/2026-12-10.training.jsonl --output=var/distill/context
bin/console app:distill:context:build --input=... --output=... --live
bin/console app:distill:context:build --input=... --output=... --live --base=middleware

# Fill avec tâches écrites à la main (voir §5.2 ; en production, même invocation que §5.1)
bin/console app:distill:fill --live --input=taches-manuelles.jsonl
```

Sans `--date`, la journée ciblée est la plus ancienne journée incomplète, sinon
la veille. `--live` exige `DISTILL_ENABLED=true` et une configuration
OpenRouter complète.

### 5.1 En production (serveur public)

Les secrets ne sont déchiffrés qu'au déploiement, en RAM, par
`scripts/deploy-prod.sh` : hors déploiement, les commandes passent donc par
`docker exec` dans le conteneur php démarré, jamais par `docker compose run`
(qui réclamerait `.env.compose.prod` et `SYMFONY_ENV_FILE`).

```bash
CID=$(docker ps -q --filter name=dashboard-prod-php --filter status=running)
docker exec -u www-data "$CID" php bin/console app:distill:inspect --env=prod
docker exec -u www-data "$CID" php bin/console app:distill:run --oldest --live --limit=1 --env=prod
```

Le run nocturne (`lfm3-distill.timer`, paquet `~/Nextcloud/Logiciels/lfm3-distill`)
utilise exactement cette invocation, avec `--until 04:00`. Le volume nommé
`distill_data` est créé en `root` au premier montage : `deploy-prod.sh` le
repasse en `www-data` après le démarrage des services.

### 5.2 Mode « fill » (`app:distill:fill`)

Exploiter les 50 requêtes OpenRouter/jour (UTC) même quand aucun tour de chat
n'est à distiller : la commande lance des tâches **100 % synthétiques**
(`SyntheticTaskGenerator`) sur les compétences visées du LLM local, réparties
en 12 sujets à rotation, 2 à 4 variantes chacun :

| Sujet | Compétence visée |
|---|---|
| `recherche_web` | planification de requêtes, pondération des sources (primaire vs secondaire, fraîcheur, recouvrements à éviter) |
| `croisement_sources` | contradictions entre extraits, citations `[S1]..[Sn]`, désaccords assumés |
| `redaction_fr` | reformulation, registre, synthèse |
| `classification` | catégorie imposée + justification |
| `resume` | résumé fidèle (chiffres, entités) |
| `entites` | entités nommées au format « TYPE : entité » |
| `sortie_structuree` | JSON strict / appel d'outil conforme au schéma, ou déclaration du champ manquant |
| `calculs_dates_unites` | arithmétique de dates, jours ouvrés, conversions d'unités |
| `refus_incertitude` | dire « je ne sais pas » au lieu d'inventer — sans refuser à tort quand la réponse est dans le texte |
| `suivi_consigne` | **multi-tours** : le raffinement respecte les contraintes antérieures non levées |
| `decision_recherche` | **multi-tours** : décider s'il faut une nouvelle recherche web ou réutiliser les extraits déjà obtenus (suffisants, reformulation, données périmées, approfondissement d'une source citée) |
| `selection_sources` | classement autorité/fraîcheur, doublons et quasi-doublons, requêtes redondantes, critère d'arrêt de la collecte |

Chaque tâche est déterministe (sujet, variante, graine — aucune horloge, aucun
hasard) et ne contient **aucune donnée utilisateur** : rien n'est lu en base.
Une variante multi-tours est une suite `user, assistant, user` : le message
`system` du sujet reste constant et le dernier message est toujours `user`
(contrat de `DistillRecordValidator`).

Gouvernance du quota (`FillRunner` + `TeacherQuotaGuard`) :

- lecture `GET /key` **avant chaque appel** ; arrêt si `remaining` descend à
  `DISTILL_FILL_QUOTA_MARGIN` — le compteur est différé de 6 à 10 minutes
  (§7.1), et tout état inconnu est un arrêt fail-closed. En production la marge
  est fixée à **0** : on consomme les 50 appels dus, le 429 d'épuisement
  faisant office de vrai plafond (arrêt fail-closed, appel rejeté non
  comptabilisé) ;
- rythme plafonné par `request_interval_ms` (≥ 3 s, soit ≤ 20/min) ;
- plafond `DISTILL_FILL_MAX_PER_DAY` appels par jour UTC ;
- 402/403/429 et tout état ambigu : arrêt fail-closed, la tâche n'est pas
  figée et reste retentable ;
- l'état passe par `CheckpointStore` : une reprise ne repaie jamais un appel
  déjà obtenu ; **aucun rejeu local** (champ `local_replay.pipeline` =
  `synthetic_no_replay`).

Les enregistrements sortent dans le même JSONL que les tours « chat », avec
`origin: "synthetic"`, `topic` et `seed`.

#### Tâches écrites à la main (`--input`)

L'option `--input=FILE` (répétable) importe des tâches rédigées par
l'exploitant, une par ligne au format JSONL (lignes vides ignorées) :

```json
{"topic": "manuel_recherche_web", "seed": 12, "messages": [{"role": "system", "content": "..."}, {"role": "user", "content": "..."}]}
```

- `topic` : étiquette non vide, reprise telle quelle dans l'enregistrement
  exporté ;
- `seed` : entier positif facultatif ; à défaut il est dérivé du sujet
  (1 + crc32(topic) % 97) ; la clé de reprise dépend de (date, sujet, graine,
  messages) ;
- `messages` : rôles `system|user|assistant`, devant commencer par un message
  `system` et se terminer par un message `user` (contrat
  `DistillRecordValidator`), contenu non vide.

Comportement :

- les tâches importées sont exécutées **avant** les tâches synthétiques
  générées : elles ne sont pas perdues si le quota ou l'échéance coupe le run ;
  `--max` ne borne que les tâches générées ;
- elles consomment le même quota et passent par les mêmes garde-fous
  (`TeacherQuotaGuard`, gouvernance ci-dessus) ; aucun rejeu local
  (`local_replay.pipeline = synthetic_no_replay`) ;
- les enregistrements sortent avec `origin: "synthetic"` et le `topic` du
  fichier : ils restent **exclus du brouillon de contexte** (filtre `--origin`,
  voir §5.3) ;
- un fichier invalide (JSON cassé, `topic` vide, mauvais rôle, premier message
  non `system`, dernier non `user`, graine non entière) est **refusé
  entièrement** avant tout appel : aucun état écrit, aucun quota consommé, code
  de retour 2 (`INVALID`) avec le message `<fichier>:<ligne> : <motif>`.
- rien n'est lu en base et aucun caviardage n'est appliqué : le contenu vient
  de l'exploitant, qui en répond.

En production, cela s'exécute hors de la nuit, par `docker exec` dans le
conteneur php démarré (même invocation que §5.1), avec
`DISTILL_FILL_ENABLED=true` pour `--live` ; par défaut la commande reste une
simulation.

### 5.3 Brouillon de contexte (`app:distill:context:build`)

À partir de JSONL de distillation filtrés, le modèle enseignant produit un
**brouillon de contexte injectable** : un bloc d'instructions concis (1 à 3 k
jetons), en français, de style system prompt, destiné à être injecté en tête du
message `system` de chaque requête vers le LLM local (règle
`docs/PROMPT_CACHE.md`).

- Filtrage des entrées (`ContextDraftBuilder`) : `privacy.post_scan_passed`
  = `true`, réponse enseignante en français (champ `language` s'il existe,
  sinon heuristique locale) et de longueur bornée, déduplication par empreinte
  SHA-256 de la réponse, plafond d'enregistrements par sujet. Les tâches
  synthétiques (`origin: "synthetic"`) n'y contribuent pas : le contexte se
  construit à partir de l'usage réel. C'est le rôle de `--origin` (défaut
  `chat` ; `--origin=chat,synthetic` pour les inclure explicitement) ; un
  enregistrement sans champ `origin` compte comme `chat`.
- Les appels de condensation comptent dans le **même budget de quota** et
  passent par les mêmes garde-fous (`TeacherQuotaGuard`) que le run et le fill.
  Un appel par lot de 12 enregistrements retenus : quelques appels par nuit.
- Sans `--live` : sélection affichée, aucun appel, aucun fichier écrit. Avec
  `--live` : exige `DISTILL_ENABLED=true` (comme `app:distill:run`).

#### Compléter le bloc en service (`--base`)

Par défaut, le brouillon est reconstruit **depuis zéro** à partir des seuls
enregistrements du jour. L'option `--base` fait au contraire partir le teacher
du bloc de contexte actuellement en service et le **compléter** :

- `--base=middleware` : le bloc est lu via `GET /context` du research-middleware
  (même route et même jeton que la page d'admin `/ornithorynque/chat-ia`,
  délai d'attente 10 s) ;
- `--base=<chemin>` : le bloc est lu dans un fichier markdown ; un éventuel
  en-tête de contrat `<!-- context: … -->` / `<!-- sha256: … -->` est retiré
  avant usage.

Le bloc est envoyé au teacher en tête du message utilisateur sous
`BLOC ACTUEL À COMPLÉTER (à conserver et enrichir)`, avec une consigne
système dédiée et constante (§ règle `docs/PROMPT_CACHE.md`) : conserver le
plan, le vocabulaire et toutes les règles, enrichir à partir des exemples du
jour, ne rien supprimer sans raison, rendre le bloc **complet** en markdown et
rester sous `DISTILL_CONTEXT_MAX_TOKENS` jetons (rappelé en fin de message
utilisateur ; voir §7).

Conséquences :

- **une seule condensation** dans ce mode (les 12 premiers enregistrements
  sélectionnés), le teacher rendant le bloc complet et non un fragment ;
- le brouillon produit reste au contrat ci-dessous
  (`context-draft-vN-<sha256[:12]>.md`) et remplace `current.md` comme avant
  (installation automatique de §5.4) : la nuit, le bloc de l'owner est donc
  enrichi puis réinstallé, sans jamais être écrasé par une reconstruction
  depuis zéro ;
- le cache KV n'est invalidé qu'une fois par nuit, quand l'empreinte du bloc
  enrichi diffère de celle du bloc en service (§ règle `docs/PROMPT_CACHE.md`,
  mécanisme décrit en §5.4) ;
- **fail-closed** : avec `--base=middleware`, si le middleware ne sert pas de
  bloc valide (injoignable, `enabled`/`valid` à false, corps vide), la commande
  échoue (code 1) et **n'écrit aucun brouillon** — le bloc en service reste
  intact et l'étape `push` de l'unité n'a rien à installer. Un fichier
  `--base` illisible ou vide après retrait de l'en-tête donne le code 2
  (`INVALID`).

Le résumé de la commande affiche `Base complétée` (empreinte courte et nombre
de caractères, ou « aucune (reconstruction depuis zéro) ») ; le journal JSONL
`context_build_started` porte `base` = empreinte courte ou `none`. Sans
`--base`, le comportement est inchangé (reconstruction depuis zéro, plusieurs
condensations par lots de 12).

Sortie : `context-draft-v<N>-<sha256[:12]>.md` dans le répertoire donné par
`--output`, au **contrat de fichier du chargeur côté home-server**
(`context_loader.parse_context_file`, installé tel quel par
`tools/build_context.py`) :

```
ligne 1 : <!-- context: v1 -->
ligne 2 : <!-- sha256:<empreinte SHA-256 hex complète (64 car.) du corps, sans le newline final> -->
puis    : le corps tel quel
```

La première ligne est la marque de version du contrat ; la deuxième porte
l'empreinte **du corps**, qui est identifiée par le nom de fichier (version
humaine + empreinte courte). Le hash du contenu est ce que compare le
chargeur, et son changement pilote l'invalidation KV côté backend (une
seule fois).

### 5.4 Installation automatique sur home-server

Le brouillon produit la nuit est **installé sans intervention** comme contexte
système actif du LLM local (`/var/lib/local-research-agent/context/current.md`) :

1. l'unité `lfm3-distill.service` enchaîne `app:distill:run`, puis
   `app:distill:context:build --origin=chat` (avant le fill, pour ne jamais
   tomber sur le 429 d'épuisement), puis `/home/deploy/lfm3-context-push.sh` ;
2. le script prend le brouillon le plus récent du volume `distill_data` et le
   pousse par SSH vers home-server, avec une **clé dédiée** dont l'entrée
   `authorized_keys` est limitée à `restrict,command="/usr/local/sbin/lfm3-context-install.sh"`
   — la clé ne peut rien faire d'autre que pousser un brouillon sur stdin ;
3. l'installateur écrit le brouillon en 0640 `localresearch`, laisse
   `tools/build_context.py` valider (en-tête, sha256 du corps, taille, plafond
   de jetons) et renommer atomiquement sur `current.md` ; l'ancienne version
   reste dans `current.md.bak`. Un brouillon invalide est refusé en
   **fail-closed** : `current.md` n'est pas touché ;
4. le middleware relit le fichier au changement de mtime : aucun redémarrage.
   Une empreinte différente invalide le cache KV une seule fois.

La page d'admin « Chat IA » du dashboard (`/ornithorynque/chat-ia`) affiche en
lecture seule le bloc installé (version, empreinte, jetons, date, corps) via
`GET /context` du middleware.

## 6. Sorties et reprise

```
var/distill/output/AAAA-MM-JJ.training.jsonl   # candidats (unreleased, unreviewed) + tâches synthétiques (origin: synthetic)
var/distill/output/AAAA-MM-JJ.run.log         # journal JSON Lines
var/distill/state/AAAA-MM-JJ.json             # état de reprise (0600)
<répertoire --output>/context-draft-vN-<sha256[:12]>.md  # brouillon de contexte (app:distill:context:build)
```

- Le JSONL est **régénéré** depuis l'état à chaque tour abouti, puis renommé
  atomiquement : ni doublon ni ligne partielle après interruption. Le mode
  fill y ajoute ses enregistrements synthétiques, jamais rejoués localement.
- Une réponse enseignante déjà obtenue est conservée : une reprise ne
  redemande jamais un appel externe déjà payé en quota.
- Un tour dont la réponse assistant manque reste `pending` (`awaiting_assistant`)
  et sera réexaminé au run suivant.

## 7. Variables d'environnement

| Variable | Rôle |
|---|---|
| `DISTILL_ENABLED` | `true` requis pour `--live` (défaut `false`) |
| `DISTILL_DEADLINE` | fin de fenêtre, défaut `04:00` |
| `DISTILL_OPENROUTER_MODEL` | modèle épinglé, doit finir par `:free` |
| `DISTILL_OPENROUTER_FALLBACK_MODELS` | modèles de secours séparés par des virgules, essayés dans l'ordre sur absence d'endpoint (404) uniquement |
| `OPENROUTER_API_KEY` | clé OpenRouter (requise même en gratuit), jamais commitée |
| `DISTILL_SOURCE_DATABASE_URL` | connexion source ; défaut `DATABASE_URL`, à remplacer en production par un compte MySQL `SELECT` seul |
| `DISTILL_STATE_DIR`, `DISTILL_OUTPUT_DIR` | répertoires d'état et de sortie |
| `DISTILL_FILL_ENABLED` | `true` requis pour `app:distill:fill --live` (défaut `false`) |
| `DISTILL_FILL_QUOTA_MARGIN` | marge sur le quota affiché (défaut 5 ; **0 en prod** : le 429 d'épuisement est le vrai plafond, l'appel rejeté ne consomme rien) |
| `DISTILL_FILL_MAX_PER_DAY` | plafond d'appels synthétiques par jour UTC (défaut 50) |
| `DISTILL_CONTEXT_MAX_TOKENS` | budget de jetons du brouillon de contexte (défaut 6000) |

La session MySQL de la source est basculée en `TRANSACTION READ ONLY` et le
serveur le vérifie (`SELECT @@transaction_read_only`) avant toute lecture.

### 7.1 Compteur de quota gratuit

`GET /key` renvoie `free_model_daily_requests {used, limit, remaining}` :
requêtes vers les modèles `:free` enregistrées depuis **00:00 UTC**, remises à
zéro à cette heure-là. Ce n'est **pas** une fenêtre glissante de 24 h —
vérifié le 2026-12-11 : 8 appels le 2026-12-10 entre 22:30 et 23:00 UTC, puis
`used = 0` à 01:00:30 UTC, et `used = 3` (les seuls appels de la nouvelle
journée) à 10:37 UTC, alors qu'une fenêtre glissante aurait affiché 11.

La comptabilisation est **différée de plusieurs minutes** : mesuré le même
jour, un appel réussi à 10:31 UTC n'apparaît qu'après 10:37 (relevés : `used`
= 3 à 10:31, 10:32, 10:33 et 10:37, puis 4 à 10:41), soit 6 à 10 minutes de
retard. Pendant un run nocturne, la valeur lue entre deux tours est donc en
retard de quelques unités : le garde-fou `REASON_QUOTA_EXHAUSTED` est
indicatif, ce sont les plafonds réels (50 requêtes par jour UTC, 20 par
minute) qui arrêtent le run.

## 8. Politique de fournisseur et modèle enseignant

Décision d'exploitant du 2026-12-10 : l'anonymisation locale systématique étant
la barrière de confidentialité, la politique envoyée à OpenRouter est
configurable et a été relâchée pour permettre l'exécution sur le palier gratuit.

| Réglage | Défaut (strict) | Valeur retenue |
|---|---|---|
| `DISTILL_PROVIDER_DATA_COLLECTION_DENY` | `true` | `false` → `data_collection: allow` |
| `DISTILL_PROVIDER_ZDR` | `true` | `false` |
| `DISTILL_ENFORCE_DISTILLABLE_TEXT` | `true` | `true` — **non relâchable** |

Constat de la vérification (compte gratuit, tous les modèles `:free` balayés) :

| Filtre | Réponse OpenRouter |
|---|---|
| `data_collection: deny` + `zdr: true` | `404 no endpoints matching your data policy (Zero data retention)` |
| `data_collection: deny` seul | `404 … (Free model training)` |
| certains modèles, tous filtres | `404 no endpoints found with models that allow text distillation` |

Autrement dit, sous politique stricte aucun endpoint gratuit n'existe pour ce
compte : le run s'arrêtait en fail-closed. Avec `data_collection: allow` et
`zdr: false`, `enforce_distillable_text: true` continue de garantir que seuls
les modèles dont l'auteur autorise la distillation sont utilisés.

Chaque enregistrement exporté conserve la politique **réellement appliquée** :
`teacher.provider_policy` (`data_collection=allow|zdr=false|enforce_distillable_text=true`)
et les booléens `data_collection_denied`, `zdr_requested`,
`distillable_filter_enforced`. Un export produit sous politique relâchée ne
prétend donc jamais avoir été produit sous politique stricte.

Modèles retenus, vérifiés le 2026-12-10 (11 modèles `:free` balayés sous cette
politique ; les 7 autres sont rejetés comme non distillables) :

| Rang | Modèle | Fournisseur servi |
|---|---|---|
| principal | `nvidia/nemotron-3-ultra-550b-a55b:free` | Nvidia |
| secours 1 | `nvidia/nemotron-3.5-lightning:free` | Nvidia |
| secours 2 | `nvidia/nemotron-3.5-super-vl:free` | Nvidia |
| secours 3 | `nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free` | Nvidia |

La bascule est ordonnée et **restreinte** : elle ne s'applique qu'à une absence
d'endpoint conforme (HTTP 404 de routage). Un 402, un 403, un 429 ou un état
ambigu arrêtent le run, comme avant.

Limite à connaître : les quatre modèles éligibles sont servis par **le même
fournisseur** (Nvidia). Il n'existe aucune diversité de fournisseur parmi les
modèles gratuits distillables de ce compte : si Nvidia devient indisponible, le
run s'arrête (fail-closed) plutôt que de sortir du périmètre.

## 9. Vérifications effectuées

- `bin/console lint:yaml config/` et `lint:container` : OK.
- `bin/phpunit tests/Service/Distill` : 81 tests, 234 assertions, OK
  (caviardage, quota, mapping d'erreurs, reconstruction des tours, fenêtre,
  export déterministe, refus des enregistrements non conformes, politique
  relâchée enregistrée fidèlement).
- `app:distill:inspect` sur la base de dev : SELECT réel en session read-only
  (0 tour : la base de dev ne contient pas l'historique de production).
- `app:distill:canary --live` : quota lu (0/50), appel réel **réussi** —
  modèle demandé = modèle servi `nvidia/nemotron-3-ultra-550b-a55b:free`,
  fournisseur Nvidia, 3,2 s, 123 → 206 jetons, réponse de 558 caractères.
- **Run réel en production** (2026-12-10 après déploiement, base MySQL de prod,
  `--oldest --live`) : journée 2026-12-04, 13 tours découverts, 3 tours traités
  sur deux invocations (`--limit=1` puis `--limit=2`), 3 enregistrements
  exportés, 0 échec, 0 enregistrement rejeté, quota 7 → 8 / 50. Chaque
  enregistrement porte le modèle servi, le fournisseur, la politique appliquée,
  les cinq sources et leurs empreintes SHA-256 ; `redaction_count` à 0 et
  `post_scan_passed` à `true` (aucune donnée personnelle dans ces tours). La
  reprise est confirmée sur le volume de production : la seconde invocation a
  compté `already_done: 1` sans redemander l'appel déjà payé.
- **Première nuit non surveillée** (timer, 2026-12-11 02:00 → 03:13 Paris) :
  journée 2026-12-10, 9 tours découverts, 3 appels enseignants réussis,
  2 enregistrements exportés, arrêt `local_llm_unavailable`. Le rejeu local
  du 3e tour (prompt de 5 497 jetons) a dépassé le timeout de 300 s du client
  (`ChatMiddlewareClient`), relevé à 600 s depuis. Le tour correspondant est
  resté `failed` cette nuit-là, sa réponse enseignante étant déjà comptée en
  quota ; il figure dans le jeu de données de la nuit suivante (ci-dessous).
- **Deuxième nuit non surveillée** (timer, 2026-12-12 02:00 → 02:17 Paris pour
  le run, puis fill jusqu'à 02:25) : journée 2026-12-10 reprise, 9 tours
  découverts, `already_done: 2`, 7 tours traités, 9 enregistrements au total
  dans `2026-12-10.training.jsonl` (tous `origin: chat`, fournisseur Nvidia,
  `redaction_count: 0`, `post_scan_passed: true`), arrêt `queue_empty`, quota
  enseignant 5/50 ; latences de rejeu local entre 37 s et 273 s, sous le
  timeout de 600 s. Le fill a enchaîné 47 appels synthétiques réussis sur 50
  planifiés, 1 échec (le rejet 429) et 2 tâches non demandées
  (`2026-12-12.training.jsonl`), puis s'est arrêté sur
  `rate_limited_429` avec la marge à 0 : le 429 d'épuisement joue bien son rôle
  de plafond réel, la tâche rejetée reste retentable.
- **Unité `lfm3-distill.service` vérifiée le 2026-12-13 par `systemctl cat`** :
  l'ExecStart enchaîne, en une seule unité, `app:distill:run --live --until
  04:00`, puis `app:distill:context:build` sur les `*.training.jsonl` du
  volume, puis `/home/deploy/lfm3-context-push.sh` (si `context:build`
  réussit), puis `app:distill:fill` avec `DISTILL_FILL_ENABLED=true` et
  `DISTILL_FILL_QUOTA_MARGIN=0`. Une étape en échec marque le code de retour
  à 1 sans empêcher les suivantes quand c'est le cas dans l'unité.
- Non exécuté : reprise automatique des tours `failed` (décision d'exploitant en attente).
