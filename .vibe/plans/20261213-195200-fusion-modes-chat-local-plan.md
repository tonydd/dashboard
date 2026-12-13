# Plan — Fusion des niveaux de chat `standard` + `deep` + `investigation` en un seul mode « local » (privé, lent, exécuté en arrière-plan avec notification)

**Créé** : 2026-12-13T19:51Z
**Racine projet** : `/home/anthony/Workspace/dashboard` (branche `main`, arbre propre, HEAD `180ecd1`)
**Session** : identifiant de session non disponible dans le contexte — non renseigné (pas de valeur inventée).
**Statut** : **Implémenté** (voir la section « Révision » en fin de document pour les écarts constatés à l'implémentation).

---

## 1. Résumé exécutif

**Direction recommandée** : conserver l'axe `mode` (`local` | `pro`) tel quel, et **remplacer les trois niveaux `standard` / `deep` / `research` du mode local par un seul niveau `local`**, servi par **un pipeline unique adaptatif** obtenu en généralisant `ChatInvestigationService` (boucle multi-tours, `MIN_TURNS` abaissé à 1) avec les paramètres « qualité » de `deep` et un prompt de synthèse constant unifié. Les clients historiques qui envoient encore `standard`/`deep`/`research` sont acceptés et **normalisés en `local`** côté contrôleur, donc aucun client ne casse à la bascule.

**Bonne nouvelle sur le volet arrière-plan + notification** : côté dashboard, la génération **est déjà asynchrone** (worker Messenger `GenerateChatReplyHandler`), le front peut se détacher et se rattacher (relais SSE + rejeu des événements), et **la Web Push de fin de génération existe déjà** (`X-Push-Installation` → `NotificationQueue` → `WebPushSender`, plus service worker `symfony/public/notification-worker.js`). Ce qui manque réellement est : (a) le mode unique et son discours « privé / lent » dans l'UI, (b) le même confort sur **minichat-cli** — confirmé absent sur desktop (egui, pas de tray/notification) et sur Android (pas de foreground service, pas de `POST_NOTIFICATIONS`, `viewModelScope` lié à l'Activity).

**Confiance globale : 79/100 — Good** (détail §10).

---

## 2. Périmètre et état du dépôt

### Composants touchés (ids registry)

| id | nature du changement |
|---|---|
| `dashboard` | cœur : énum de niveau, pipeline unique, contrôleur, admin, front `/chat`, docs, tests |
| `local-research-agent` (home-server) | profils LLM du middleware : ajout d'un profil `local` dans `llm_config.py` (source `~/Nextcloud/Logiciels/local-research-agent`, déployée `/opt/local-research-agent/app`) |
| `middleware-bridge` (public-server) | **aucun changement** (forwarder TCP path-agnostique) |
| `minichat-cli` | presets, exécution en arrière-plan, notifications desktop et Android |
| `lfm3-distill` | éligibilité du nouveau niveau pour la distillation nocturne |

Instructions appliquées : `/home/anthony/Workspace/dashboard/AGENTS.md` (app Symfony, déploiement manuel par le propriétaire, jamais de déploiement depuis un agent, prompts à `system` constant), `~/.vibe/AGENTS.md` (safety §4, délégation, langue), skills `route`, `server-inspect`, `plan-approfondi`.

### Exclusions assumées (non inspectées en profondeur)

- `e2e/tests/*.spec.js` : parcourus par un rapport d'exploration seulement ; aucune assertion de sélecteur de mode n'y a été trouvée (le défaut `local:standard` est utilisé implicitement).
- Code Kotlin Android de minichat-cli : lu via rapport d'exploration (`MinichatViewModel.kt`, `AndroidManifest.xml`, `SessionStore.kt`), pas ligne à ligne par moi.
- `symfony/src/Service/Distill/*` : seul le point de branchement par niveau a été lu.
- Le middleware déployé n'a **pas** été modifié ; seule la lecture (fichiers + config live) a été faite.

### État des sources à ne pas ignorer (vérifié sur place)

- `llm_config.py` : copie Nextcloud **identique** au déployé (sha256 `a3d4549a…` des deux côtés, 9 déc.).
- `middleware.py` : **la copie Nextcloud est en retard** — local `28494` octets (13 déc. 17:48) vs déployé `28681` octets (13 déc. 18:26, sha `c9a369c7…`). Toute modification du middleware doit commencer par resynchroniser la copie Nextcloud depuis le serveur, sinon on édite un fichier obsolète.

---

## 3. Constats codebase (vérifiés) et inférences

### 3.1 Deux axes distincts, déjà nommés

- `mode` = **fournisseur** : `local` (LLM local via middleware) ou `pro` (API Mistral) — `symfony/src/Controller/ChatController.php:34` (`private const MODES = ['local', 'pro']`).
- `level` = **profondeur** pour le mode local — `symfony/src/Enum/ChatMessageLevel.php:14-19` : `Standard='standard'`, `Deep='deep'`, `Investigation='research'`, `Assistant='assistant'`.
- Le sélecteur UI combine les deux : `local:standard` (« Recherche »), `local:deep` (« Réflexion »), `local:research` (« Investigation »), `local:assistant` (« Assistant »), `pro` — `symfony/src/Service/Chat/ChatDefaultModeService.php:22-35`, `symfony/assets/chatLogic.js:16-21`.

**Conséquence de nommage majeure** : la valeur `local` est **déjà prise** par l'axe fournisseur (et par le champ `model: 'local'` du payload middleware, `symfony/src/Service/Chat/ChatMiddlewareClient.php`). Le niveau fusionné s'appellera donc `local` sur l'axe `level` : un message local porte `{mode: "local", level: "local"}`. C'est redondant mais non ambigu pour le code (deux colonnes distinctes) ; c'est un point à documenter explicitement.

### 3.2 Routage actuel d'une génération

`ChatStreamService::generate()` (`symfony/src/Service/Chat/ChatStreamService.php:100`) :

| mode | level | service | réf. |
|---|---|---|---|
| `pro` | quelconque | `generatePro()` (Mistral) | `:163` |
| `local` | `research` | `ChatInvestigationService::runWithEvents()` (boucle multi-tours) | `:165` |
| `local` | `assistant` | `ChatToolLoopService::runWithEvents()` (outils maison) | `:170` |
| `local` | `standard`/`deep` | `ChatResearchService::runWithEvents()` (web) | `:176` |

Profil transmis au middleware = `mode === 'pro' ? 'pro' : level->value` (`:108`) ; plafond d'ETA spécifique Investigation (`:110`).

### 3.3 Écarts réels entre `standard`, `deep` et `research` (vérifiés)

| Aspect | standard | deep | research |
|---|---|---|---|
| Pipeline | `ChatResearchService` simple passe | idem | `ChatInvestigationService`, 1→4 tours |
| Requêtes planifiées | ≤ 3 (`ChatResearchService.php:599`) | ≤ 5 | ≤ 5 |
| Sources retenues | 5 (`:746`) | 15 (`:747`) | 20 cumulées, 8/tour (`ChatInvestigationService.php:60-77`) |
| Extraits plein texte | 3 (`:72`) | 6 | 6 |
| Budget bloc sources | 12 000 (`:82`) | 24 000 | 24 000 |
| `max_tokens` | 700 (`:123`) | 3000 | 8000 |
| Profil live middleware | 512 tok, `reasoning none` | 4096, `temp 0.1`, `top_p 0.8`, `reasoning medium` | 8000, `temp 0.05`, `top_p 0.95`, `reasoning high` |
| Prompt de synthèse | `DEFAULT_SYNTHESIS_PROMPT_STANDARD(_DIRECT)` (`:174`, `:206`, choix `:253-256`) | `…_DEEP(_DIRECT)` (+ section « Limites et points à vérifier ») | prompt propre (`ChatInvestigationService.php:108`) + prompt d'évaluation + prompt de clarification |
| Appels LLM | 1 plan + 1 synthèse | idem | 1 plan + 1 évaluation/tour + 1 synthèse |
| Longueur par défaut | 120/300 mots (global) | global | illimitée (`:303`) |
| Plafond ETA | 300 s | 300 s | 1800 s |

Les valeurs de profils « live » ne sont pas celles des défauts du code : `/var/lib/local-research-agent/llm-config.json` (lu en lecture seule) contient `standard 512/none`, `deep 4096/medium/0.1/0.8`, `research 8000/high/0.05/0.95`, `assistant 2000/low`, `fast 1024`, `fast_low 800/low`. Les défauts dupliqués côté dashboard (`ChatAdminController::DEFAULT_PROFILES`, `symfony/src/Controller/ChatAdminController.php:42-50`) sont donc déjà divergents du live — à ne pas prendre comme référence.

### 3.4 Inventaire vérifié des points de branchement par niveau

- Énum/entité/contrôleur : `Enum/ChatMessageLevel.php:16-19` ; `Entity/ChatMessage.php:34-35` (`VARCHAR(10)`, défaut `standard`) ; `Controller/ChatController.php:575-579` (validation, message d'erreur `standard|research|assistant` qui omet déjà `deep`), `:625` (`level` exposé dans `serializeMessage`).
- Routage/ETA : `Service/Chat/ChatStreamService.php:108`, `:110`, `:165`, `:170`, `:176`.
- `Service/Chat/ChatResearchService.php` : `:72`, `:82`, `:123`, `:250-256`, `:289-317` (`replyLengthRules`), `:327`/`:348` (formulaires admin), `:356` (`effectiveMaxTokens`), `:407-417` (shopping par niveau), `:599`, `:742-747`, `:1081-1402` (synthèse/replay/préfixe).
- `Service/Chat/ChatInvestigationService.php:152` (force `Investigation`), `:53-77` (bornes de boucle), `:362` (évaluation).
- `Service/Chat/ChatToolLoopService.php:88` (force `Assistant`).
- `Service/Chat/MetaEngine/ChatMetaEngineRegistry.php:21` (`WEB_LEVELS = ['standard','deep','research']`), `:134`/`:152` (matrice de réglages par niveau).
- Progression/ETA/stats : `Service/Chat/ChatProgressStats.php:56-60` (`PIPELINES` par profil), `Service/Chat/ChatReplyTokensStats.php` (EWMA par nom de niveau), `Service/Chat/ChatStreamProgress.php` (plafonds d'ETA).
- Admin : `Controller/ChatAdminController.php:42-50` (profils par défaut), `:68-75` (libellés), `:203` (liste des profils envoyés au middleware), `:234-249` (longueurs par niveau).
- Mode par défaut : `Service/Chat/ChatDefaultModeService.php:22-35` (sélections + libellés), KeyValue `chat_default_modes` (`Enum/KeyValueKey.php:36`), commande `app:chat:mode`.
- Distillation : `Service/Distill/TurnCandidate.php:56` (`in_array($level, ['standard','deep'])`), `Service/Distill/DistillRunner.php:208`, `TurnReader.php:195`.
- Clés KeyValue indexées par nom de niveau : `chat_reply_length_profiles`, `chat_shopping_levels`, `chat_meta_engines`, `chat_llm_profiles`, `chat_default_modes`, plus stats `chat_reply_tokens_rolling`, `chat_stage_timings` (`Enum/KeyValueKey.php:29-39`).
- Front : `assets/chatLogic.js:16-21`, `:217-240`, `:278-298` ; `assets/chat.js` (`MODE_ICONS` ~`:430-460`, badge `:866-870`, envoi SSE `:1460-1470` + `X-Push-Installation`, rattachement `:1379-1443`, polling `:952-971`) ; `templates/chat/index.html.twig:69-112` (5 radios + sous-titres) ; `templates/dashboard/chat_admin.html.twig:253-283`, `:305-328`.

### 3.5 Arrière-plan et notification : ce qui existe déjà (vérifié)

1. La génération ne vit jamais dans la requête HTTP : `postMessage`/`postMessageStream` créent deux messages puis `$this->bus->dispatch(new GenerateChatReply(...))` (`ChatController.php:308`, `:365`) → transport `async` (Messenger), consommé par `src/MessageHandler/GenerateChatReplyHandler.php`.
2. Le navigateur peut partir : relais SSE (`ChatStreamRelay`) + endpoint de rattachement `GET /api/chat/conversations/{id}/messages/{messageId}/stream` (`ChatController.php:436-470`) qui rejoue les événements depuis le curseur 0 ; polling de repli toutes les 3 s côté front.
3. Reprise/relance : statuts `pending|running|waiting|done|error|stopped`, relance `POST .../retry`, arrêt `POST .../stop`, balayage des générations bloquées (`ChatStaleGenerationSweepHandler`, 30 min), ré-essais 30× sur modèle occupé (`GenerateChatReplyHandler::MAX_ATTEMPTS = 30`).
4. Notification de fin : `resolvePushDevice()` lit l'en-tête `X-Push-Installation` (`ChatController.php:552-562`), transmis dans `GenerateChatReply` ; à l'état terminal `notifyDevice()` enfile `NotificationQueue::enqueue(..., 'chat', 'Minichat', 'Réponse prête.', [$pushDeviceId], '/chat')` (`GenerateChatReplyHandler.php:98-109`) → `DeliverNotificationHandler` → `WebPushSender` (VAPID, `config/services.yaml:55-58`). Pas de notification en cas de `stopped` (choix assumé, commenté dans le code).
5. Front : Web Push complet — `assets/notifications.js` (clé VAPID, `pushManager.subscribe`), `public/notification-worker.js`, `assets/notification-overlay.js`, `assets/pwa.js`, testé par `tests/Frontend/notifications.test.cjs`.

**Trous constatés** :

- `postMessage` (variante 202 + polling) appelle `GenerateChatReply` **sans** `pushDeviceId` (`ChatController.php:308`) → aucune notification sur ce chemin (seuls `/stream` et `/retry` en envoient). Asymétrie à corriger, utile pour les clients natifs qui préfèrent le polling.
- La push est **mono-appareil** (celui qui a émis la requête) et **Web Push uniquement** : `docs/API_BACKEND.md` documente explicitement qu'il n'existe aucun champ fournisseur/FCM/APNs dans `push_device`. Un client natif (minichat-cli desktop/Android) **ne peut donc pas** recevoir la notification serveur en l'état.
- minichat-cli : desktop egui sans tray/daemon et sans notification OS ; Android sans foreground service, sans `WorkManager`, sans permission `POST_NOTIFICATIONS` (rapport d'exploration, `AndroidManifest.xml` ne déclare qu'`INTERNET`), flux SSE porté par `viewModelScope` → meurt avec l'Activity. Un `maybeReattachStream` + polling 3 s existent déjà (rattachement après relance).

### 3.6 Contraintes de projet à respecter

- **Cache KV llama.cpp** : `system` constant par mode, tout ce qui varie en fin de message `user` (`docs/PROMPT_CACHE.md`, garde-fou `symfony/tests/Service/Chat/PromptCacheStabilityTest.php` qui exige aussi de déclarer tout nouveau fichier porteur de prompt dans `ALLOWED_PLACEHOLDERS`). Un nouveau mode = une ligne d'inventaire dans `~/Workspace/architecture/docs/audits/kv-cache-appels-inventaire.md` + un test de stabilité.
- État applicatif en KeyValue, pas de table ad hoc (`Entity/KeyValue.php`, `Enum/KeyValueKey.php`).
- Libellés/messages **en français** ; code/identifiants en anglais.
- Après modification de code : `docker compose restart messenger scheduler` + `php bin/console asset-map:compile` (assets servis via AssetMapper/importmap, pas Vite : `symfony/importmap.php`, `templates/base.html.twig:21`).
- Déploiement **manuel par le propriétaire** (`scripts/deploy-prod.sh` sur public-server) — jamais depuis un agent.
- Le middleware (home-server) rejette tout profil inconnu : `llm_config.py:166-168` (`ConfigError` si clé hors `PROFILE_NAMES`), et `/v1/chat/completions` répond 400 sur niveau inconnu (`middleware.py:539-541`).

---

## 4. Recherche externe

| Sujet | Constat | Source | Décision appuyée |
|---|---|---|---|
| Foreground service Android (`dataSync`) | Android 14 impose de déclarer le type + `FOREGROUND_SERVICE_DATA_SYNC` ; notification persistante obligatoire ; `POST_NOTIFICATIONS` (Android 13+) requis pour qu'elle soit visible ; Android 15 plafonne un FGS `dataSync` à 6 h | [Android 14 foreground services](https://dev.to/davekurian/android-14-foreground-services-declare-the-type-and-permission-1g7m), [Guide FGS Android 14](https://landomen.github.io/posts/foreground-services-14/) | choix FGS `dataSync` pour l'app Android |
| Worker longue durée WorkManager | `setForeground()` lève la limite des 10 min en déléguant à un FGS ; Android 16 fait consommer ce FGS sur le quota de jobs → FGS direct recommandé si quota épuisé | [Support for long-running workers — Android Developers](https://developer.android.com/develop/background-work/background-tasks/persistent/how-to/long-running) | FGS direct préféré (générations de plusieurs minutes, non déférables) |
| Notifications desktop Rust | `notify-rust` 4.18.x, client D-Bus XDG (GNOME/KDE/XFCE…) | [docs.rs notify-rust](https://docs.rs/crate/notify-rust/latest), [lib.rs](https://lib.rs/crates/notify-rust) | notification desktop de fin de génération |
| Tray + masquage fenêtre egui 0.32 | Pas de support natif : `tray-icon` + `ctx.send_viewport_cmd(ViewportCommand::Visible(false))` | [egui discussion #737](https://github.com/emilk/egui/discussions/737), [exemple tray-icon egui](https://github.com/tauri-apps/tray-icon/blob/dev/examples/egui.rs) | « fermer la fenêtre = continuer en arrière-plan » |

Non recherché volontairement : Web Push (déjà implémenté et testé dans ce dépôt), comportement du cache KV llama.cpp (documenté et testé en interne, `docs/PROMPT_CACHE.md`), protocole SSE (stable, déjà maîtrisé côté code).

---

## 5. Options considérées

### 5.1 Valeur de fil pour le niveau fusionné

| Option | Avantages | Inconvénients | Verdict |
|---|---|---|---|
| **A. Nouveau niveau `local`** (+ alias des anciennes valeurs) | correspond à la demande, lisible dans l'API et la DB, comportement unique | redondance `mode=local`/`level=local` ; exige un profil `local` dans le middleware | **retenu** |
| B. Réutiliser `deep` comme valeur de fil | zéro changement middleware | l'API et la DB continuent de dire « deep » alors que l'UI dit « Local » ; source de confusion durable | rejeté |
| C. Supprimer `level` du corps | plus simple | perd le profilage par mode (stats, longueurs, shopping, meta-moteurs), casse `serializeMessage` et la distillation | rejeté |

### 5.2 Comportement du mode local fusionné

| Option | Description | Coût | Verdict |
|---|---|---|---|
| **A. Pipeline unique adaptatif** : boucle de recherche existante (`ChatInvestigationService`) généralisée, `MIN_TURNS = 1`, paramètres `deep`, prompt unique | question simple ≈ 1 tour (plan + recherche + évaluation + synthèse) ; question difficile = tours supplémentaires automatiques (max 4) ; questions de suivi sans recherche = 1 seul appel | +1 appel d'évaluation par tour vs `standard` | **retenu** : c'est la seule option qui honore les deux promesses (qualité « investigation » quand il le faut, latence supportable sinon) sans choix utilisateur |
| B. Passe unique « deep » (aucune boucle) | simple, prévisible | perd le recoupement multi-tours que l'Investigation vend aujourd'hui (baisse de qualité perçue) | rejeté |
| C. Toujours ≥ 2 tours | qualité maximale | chaque question banale coûte plusieurs minutes sur un 1,7 B (~15 tok/s) | rejeté |
| D. Heuristique de complexité côté serveur (longueur, mots-clés…) | — | comportement inexplicable, réglages arbitraires, aucun précédent dans le code | rejeté |

### 5.3 Notification pour les clients natifs

| Option | Verdict |
|---|---|
| **A. Notification locale pilotée par un processus qui garde la génération en vie** (desktop : tray + `notify-rust` ; Android : FGS `dataSync`) | **retenu** : pas de nouvelle infrastructure, cohérent avec l'absence de FCM/APNs dans `push_device` |
| B. Ajouter FCM/APNs au backend (`push_device` + envoi natif) | rejeté pour ce lot : nouveau fournisseur, secrets, contrat, hors périmètre ; à garder en backlog |
| C. Polling seul tant que l'app est ouverte | insuffisant : « notification quand la réponse est arrivée » implique app en arrière-plan |

---

## 6. Design recommandé

### 6.1 Vocabulaire cible

- `mode` inchangé : `local` | `pro`.
- `level` : `local` (nouveau, mode unique privé/lent) et `assistant` (inchangé : données maison via outils). `standard`, `deep`, `research` deviennent des **alias d'entrée normalisés en `local`** ; ils restent lisibles en base pour l'historique.
- Sélections UI/admin : `local`, `local:assistant`, `pro`. Défaut : `local`.

### 6.2 Comportement du mode `local`

1. Planification (`fast` / `fast_low`, inchangé) : reformule la question en requêtes SearXNG, ou décide qu'aucune recherche n'est nécessaire (réponse directe = un seul appel LLM, comme aujourd'hui en `standard` sur un suivi).
2. Recherche + extraction plein texte avec les moyens de `deep` : ≤ 5 requêtes, ≤ 15 sources cumulées, 6 extractions, bloc sources 24 000 caractères, meta-moteurs et shopping activés.
3. **Évaluation** (`local`, `reasoning_effort = medium/high`) : `answer` (synthèse finale), `research_more` (tour supplémentaire, ≤ 4 tours), `ask_user` (précision manquante). `MIN_TURNS = 1` : une conclusion immédiate est acceptée (contrairement à l'ancienne Investigation).
4. Synthèse streamée avec **un prompt constant unique** (`DEFAULT_SYNTHESIS_PROMPT_LOCAL`), dérivé du prompt `deep` + section « Limites et points à vérifier » + les règles anti-hallucination de l'Investigation. Un seul `system` pour tous les tours ⇒ le cache KV se réchauffe dès le 2ᵉ tour (gain direct sur la latence perçue).
5. ETA : plafond `ETA_MAX_SECONDS_INVESTIGATION` (1800 s) et pipeline de progression `planning → search → reading → assessment → synthesis`.

### 6.3 Ce qui reste tel quel

- `ChatToolLoopService` (`assistant`) et `generatePro()` (`pro`) : aucun changement fonctionnel.
- Mécanique Messenger / relais SSE / rejeu / stop / retry / sweep : réutilisée sans modification.
- Web Push navigateur : réutilisée ; on corrige seulement l'asymétrie `postMessage` (§3.5).

### 6.4 Compatibilité

- **API** : `level` accepte `local|assistant` + alias `standard|deep|research` (normalisés en `local`, donc un ancien client minichat-cli ou une app Android non mise à jour obtient immédiatement le comportement fusionné). `level` reste renvoyé tel que persisté.
- **Middleware** : ajout d'un profil `local` dans `PROFILE_NAMES` + `DEFAULT_PROFILES`, **sans retirer** `standard`/`deep`/`research` (les tours historiques, les alias et la distillation nocturne continuent de fonctionner, et le déploiement du middleware peut précéder celui du dashboard).
- **Base** : pas de réécriture de l'historique (`chat_message.level` reste tel quel) ; migration des **clés KeyValue indexées par niveau** (`chat_default_modes`, `chat_meta_engines`, `chat_shopping_levels`, `chat_reply_length_profiles`, `chat_stage_timings`, `chat_reply_tokens_rolling`) avec reprise de la ligne `deep` comme source, repli `standard`, puis `research`.
- **Distillation** : le niveau `local` devient éligible, l'ancien gating `['standard','deep']` reste accepté pour les tours historiques.

---

## 7. Plan d'implémentation ordonné

### Phase 0 — Préparation (aucun effet fonctionnel)

1. **Resynchroniser la copie Nextcloud du middleware** depuis `/opt/local-research-agent/app/` (au minimum `middleware.py`, en retard de 187 octets) avant toute édition — sinon on modifie un fichier obsolète.
2. Capturer la base de référence : contenu de `/var/lib/local-research-agent/llm-config.json` (profils live) et de `GET /health` du middleware ; noter le SHA de `main` qui partira en déploiement.
3. Écrire le rollback (copie de `llm_config.py`, commande `systemctl restart research-middleware.service`) **avant** de toucher au serveur (`server-change`).

### Phase 1 — Middleware `local-research-agent` (home-server, en premier car rétro-compatible)

4. `llm_config.py` : ajouter `"local"` à `PROFILE_NAMES` (ligne 42) et à `DEFAULT_PROFILES` — proposition de valeurs de départ : `max_tokens 4096`, `temperature 0.1`, `top_p 0.9`, `reasoning_effort "high"`, `top_k/repeat_penalty null`, `extra {}`. Corriger au passage le message d'erreur de `normalize_profiles` qui ne liste qu'un sous-ensemble de profils.
5. Déployer (copie root → `/opt/local-research-agent/app/llm_config.py`, propriétaire `localresearch` conservé), `systemctl restart research-middleware.service`, puis vérifier : `GET /health` 200 ; un `POST /v1/chat/completions` avec `level: "local"` répond 200 ; un `level` inconnu répond toujours 400.
6. Appliquer les valeurs voulues au **profil live** (`/var/lib/local-research-agent/llm-config.json`) via la page admin « Chat IA » du dashboard ou `PUT /admin/config` — le live ne reprend pas automatiquement les défauts du code.
7. Vérifier depuis `dashboard-prod-php-1` (public-server) que le tunnel relaie le nouveau niveau (`curl` avec `level: "local"` → 200), sans changer le bridge.
8. Rafraîchir `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md` (mention du profil `local`) et `runbooks/home-server.md` (liste des profils).

### Phase 2 — Dashboard, modèle et validation

9. `symfony/src/Enum/ChatMessageLevel.php` : ajouter `Local = 'local'` ; documenter `Standard`/`Deep`/`Investigation` comme **legacy (lecture seule)** ; ajouter `public const SELECTABLE = [self::Local, self::Assistant]` et `public static function normalize(string $value): ?self` qui mappe `standard|deep|research|local → Local`, `assistant → Assistant`.
10. `symfony/src/Entity/ChatMessage.php:34-35` : défaut d'entité `Local` (les envois posent toujours le niveau explicitement). Aucune migration de colonne nécessaire (`VARCHAR(10)` suffit pour `local`, `assistant`).
11. `symfony/src/Controller/ChatController.php:566-581` : valider via `normalize()` (donc alias acceptés), message d'erreur corrigé `local|assistant` + mention des alias ; conserver `MODES` inchangé. Ne pas oublier `serializeMessage` (`:625`), qui continue de renvoyer la valeur persistée.
12. **Migration de données `KeyValue`** (migration Doctrine idempotente) : pour `chat_default_modes` → `local:standard|local:deep|local:research` deviennent `local` ; pour `chat_meta_engines`, `chat_shopping_levels`, `chat_reply_length_profiles`, `chat_stage_timings`, `chat_reply_tokens_rolling` → copier la ligne `deep` (repli `standard`, puis `research`) vers la clé `local`, **sans supprimer** les clés historiques (nécessaires au replay de distillation et aux messages historiques).

### Phase 3 — Dashboard, pipeline unique

13. Nouveau service `symfony/src/Service/Chat/ChatLocalPipelineService.php` (issu de `ChatInvestigationService`, qui est supprimé une fois migré — pas de doublon laissé) :
    - `MIN_TURNS = 1` (constante commentée : la promesse n'est plus « recoupement obligatoire » mais « qualité adaptative ») ;
    - réutilise `ChatResearchService::planQueries()`, `searchWeb()`, `enrichWithFullText()`, `sourceBlocks()`, `replyLengthRules()` en passant `ChatMessageLevel::Local` ;
    - conserve l'évaluation JSON (`answer|research_more|ask_user`) et les replis actuels (jamais de blocage, section « Limites »).
14. `symfony/src/Service/Chat/ChatStreamService.php` : le niveau `Local` route vers `ChatLocalPipelineService` ; `Assistant` inchangé ; `generatePro()` inchangé ; ETA `local` = plafond investigation ; clé de profil = `local`.
15. `symfony/src/Service/Chat/ChatResearchService.php` : ajouter les clés `local` aux tables par niveau (`EXTRACT_URLS_PER_LEVEL`, `SOURCES_BLOCK_MAX_CHARS`, `LEVEL_MAX_TOKENS`, requêtes max, sources max, `shoppingLevels()`, `replyLengthRules()`) avec les valeurs `deep` ; **conserver** les clés legacy (replay) ; un seul prompt de synthèse `local` (constant) + variante `_DIRECT` ; conserver `PromptCacheStabilityTest` vert (prompts sans placeholder dynamique).
16. `symfony/src/Service/Chat/MetaEngine/ChatMetaEngineRegistry.php` : `WEB_LEVELS = ['local']` (+ legacy pour le replay), matrice de réglages par niveau réduite à `local|assistant`.
17. `symfony/src/Service/Chat/ChatProgressStats.php:56-60` : `'local' => ['planning','search','reading','assessment','synthesis']` ; `ChatReplyTokensStats` : clé `local`.
18. `symfony/src/Service/Chat/ChatDefaultModeService.php` : `SELECTIONS = ['local','local:assistant','pro']`, `DEFAULT_SELECTION = 'local'`, `LABELS` (`local` → « Local (privé, plus lent) »), normalisation des valeurs historiques ; `symfony/src/Command/ChatDefaultModeCommand.php` et son test suivent.
19. `symfony/src/Controller/ChatAdminController.php` : `DEFAULT_PROFILES` + `PROFILE_LABELS` gagnent `local` ; la liste envoyée au middleware (`:203`) doit inclure `local` (sinon `normalize_profiles` côté serveur réinjecte les défauts) ; les formulaires de longueur/shopping/meta-moteurs (`:234-249`) passent à `local|assistant`.
20. `symfony/src/MessageHandler/GenerateChatReplyHandler.php` (`notifyDevice`) : texte inchangé, mais **passer le `pushDeviceId` aussi sur `postMessage`** (`ChatController.php:308`) pour que le chemin 202+polling notifie comme le chemin SSE.
21. Distillation : `symfony/src/Service/Distill/TurnCandidate.php:56` accepte `local` (+ `standard|deep` historique) ; `DistillRunner.php:208` doit savoir reconstruire le prompt pour `local` (le mapping existant `synthesisMessagesForPrefix($messages, $snapshot, $level)` couvre le cas dès que la clé `local` existe en 15).

### Phase 4 — Front dashboard

22. `symfony/assets/chatLogic.js` : `LEVELS = ['local','assistant']`, `SELECTIONS = ['local','local:assistant','pro']`, `LEVEL_LABELS` (`local`: « Local », `assistant`: « Assistant », `pro`: « Pro »), `initialModeSelection` par défaut `local`, `parseModeSelection` mappe les anciennes valeurs stockées (`local:deep`, `local:research`, `local:standard`) sur `local`.
23. `symfony/templates/chat/index.html.twig:69-112` : trois radios. Sous-titre du mode `local`, formulation à valider par le propriétaire : « 100 % local · vos messages ne quittent pas la maison · plus lent (quelques minutes) », plus une mention sous le sélecteur : « La génération continue en arrière-plan ; vous recevez une notification à la fin. »
24. `symfony/assets/chat.js` : `MODE_ICONS` sur les nouvelles sélections (avec repli `local`), badge de message historique conservant son libellé d'origine (un message `deep` de l'historique reste « Réflexion »), texte d'état vide, et message explicite quand le flux se détache (« la réponse continue, notification à la fin »).
25. `symfony/templates/dashboard/chat_admin.html.twig:253-283`, `:305-328` : sections par niveau alignées sur `local|assistant`.
26. Rebuild : `php bin/console asset-map:compile`, puis `docker compose restart messenger scheduler`.

### Phase 5 — minichat-cli (desktop + Android)

27. `crates/minichat-core/src/models.rs` : `Level` gagne `Local` (+ alias des anciennes valeurs en désérialisation), presets ramenés à Local / Assistant / Pro ; `client.rs:203-216` envoie `level: "local"`.
28. Desktop (`crates/minichat-gui`, eframe 0.32) : découpler le worker SSE de la durée de vie de la fenêtre (le thread `Worker` continue après fermeture), ajouter `tray-icon` + `ViewportCommand::Visible(false)` pour « fermer = continuer », et `notify-rust` en fin de génération (`done`/`error`) ; clic sur la notification → réafficher la fenêtre sur la conversation concernée.
29. Android (`android/`) : service de premier plan `dataSync` (`FOREGROUND_SERVICE`, `FOREGROUND_SERVICE_DATA_SYNC`, `android:foregroundServiceType="dataSync"`), demande runtime `POST_NOTIFICATIONS` (Android 13+), notification persistante pendant la génération puis notification de fin (canal dédié, deep link vers la conversation) ; déplacer le flux SSE du `viewModelScope` vers le service via la surface JNI (`crates/minichat-core/src/ffi.rs`, `jni_bridge.rs`) ; conserver `maybeReattachStream` et le polling 3 s comme repli si la permission est refusée.
30. Documentation client : `minichat-cli/docs/DESKTOP.md`, `docs/ANDROID.md`, `AGENTS.md` du dépôt client (comportement arrière-plan, permissions, limites FGS 6 h Android 15).

### Phase 6 — Documentation et contrats

31. `docs/API_BACKEND.md` : section Chat IA — valeurs de `level` (`local|assistant` + alias), tableau des pipelines (une seule ligne locale), sélections de mode par défaut, commande `app:chat:mode`, asymétrie corrigée de `postMessage`.
32. `docs/PROMPT_CACHE.md` + `~/Workspace/architecture/docs/audits/kv-cache-appels-inventaire.md` : inventaire du mode `local` (prompts planification/évaluation/synthèse) ; test de stabilité associé.
33. `docs/META_ENGINES.md` (niveaux concernés), `docs/DISTILLATION.md` (éligibilité `local`).
34. `interfaces/minichat-cli--dashboard--http-sse.md` : valeurs de `defaultMode`, sémantique de `level`, et **exigence d'arrière-plan + notification locale côté client**.
35. `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md` : profil `local` et règle « un profil ajouté côté middleware est additif ».
36. `registry/components.yaml` : entrées `dashboard`, `minichat-cli`, `local-research-agent` (config/profils) ; `runbooks/dashboard-prod.md` (ordre de déploiement).

### Phase 7 — Déploiement (manuel, par le propriétaire)

37. Ordre : **middleware (déjà fait phase 1, rétro-compatible)** → `main` dashboard déployé via `scripts/deploy-prod.sh` → builds minichat-cli publiés ensuite. Un dashboard déployé avant le middleware produirait des 400 sur `level=local` : l'ordre est impératif.
38. Après déploiement : vérifier `level=local` de bout en bout depuis le navigateur, l'arrivée d'une Web Push avec onglet fermé, et `app:chat:mode` dans `dashboard-prod-php-1`.

---

## 8. Critères d'acceptation et validation

### Fonctionnel (observable)

- Un envoi depuis `/chat` avec le mode **Local** fonctionne en une seule sélection, sans choix de profondeur ; les anciennes sélections stockées (localStorage `minichat-mode`, KeyValue `chat_default_modes`) retombent sur `local` sans erreur.
- Une question factuelle simple aboutit en **un tour** ; une question nécessitant un recoupement déclenche ≥ 2 tours ; une question de suivi sans recherche n'effectue **aucun** appel de recherche (comportement actuel de planification conservé).
- `POST /api/chat/conversations/{id}/messages` avec `level: "deep"` (client non mis à jour) est accepté et le message est persisté en `local`.
- Fermeture de l'onglet pendant une génération : la réponse est complète à la réouverture (rattachement) et une Web Push intitulée « Réponse prête. » arrive.
- minichat-cli desktop : fermeture de la fenêtre pendant une génération → notification OS à la fin, réouverture sur la bonne conversation.
- minichat-cli Android : mise en arrière-plan (ou verrouillage) pendant une génération → notification persistante visible, notification de fin ; `POST_NOTIFICATIONS` demandée une seule fois.

### Tests à exécuter (ciblés, jamais la suite complète en local — CI pour le reste)

```sh
docker compose -f compose.yml exec php php bin/phpunit tests/Controller/ChatControllerTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/ChatStreamServiceTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/ChatResearchServiceTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/PromptCacheStabilityTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Command/ChatDefaultModeCommandTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Distill/TurnReaderTest.php
cd symfony && node --test tests/Frontend/chat.test.cjs
```

À adapter/additionner : `tests/Service/Chat/ChatLocalPipelineServiceTest.php` (remplace `ChatInvestigationServiceTest.php`), `tests/Controller/ChatAdminControllerTest.php`, `tests/MessageHandler/GenerateChatReplyHandlerTest.php`. E2E Playwright (`e2e/tests/chat.spec.js`, `notifications.spec.js`) : en CI uniquement.

### Régression / contrats

- `docs/API_BACKEND.md` relu contre l'implémentation (aucun niveau fantôme), contrat `minichat-cli--dashboard--http-sse.md` à jour, `registry/validate.sh` vert après mise à jour du registry.
- Un ancien client (build Android/minichat-cli non mis à jour, envoyant `deep`) continue de fonctionner : vérifié par `ChatControllerTest`.

### Sécurité / vie privée

- Aucun message ne sort du LAN en mode `local` : vérifier qu'aucun appel Mistral n'est déclenché (`ChatProUsageService` inchangé, `generatePro()` non atteint) ; la mention « 100 % local » doit rester vraie y compris pour les meta-moteurs (SearXNG/Reddit/Arctic Shift sont des appels *sortants* de recherche : la formulation UI doit dire « aucun message envoyé à un fournisseur d'IA », pas « aucun accès réseau »).
- Aucun secret dans les modifications ; `.env` jamais lu ; middleware non exposé.

### Performance / exploitation

- Mesurer avant/après : durée d'un message local simple (attendu : proche de l'ancien `standard` + 1 appel d'évaluation) et d'une question complexe ; vérifier `ETA` affichée vs réelle (`ChatProgressStats`).
- Après bascule, surveiller `chat_stage_timings` (nouvelle clé `local`) et le taux de `waiting` (modèle occupé, `parallel = 1`).

---

## 9. Risques, hypothèses et questions ouvertes

### Hypothèses explicites (à corriger si la demande diffère)

1. **Le mode « Assistant » (données maison) et le mode « Pro » (Mistral) restent inchangés** : la demande ne nomme que `standard`, `deep` et `investigation`.
2. La valeur de fil du niveau fusionné est `local`, avec alias `standard|deep|research` normalisés côté serveur (pas de rupture client).
3. La notification des clients natifs reste **locale** (pas de FCM/APNs dans ce lot).
4. `MIN_TURNS` passe de 2 à 1 : la promesse « recoupement obligatoire » de l'Investigation disparaît au profit d'une profondeur adaptative. Si le propriétaire préfère garantir ≥ 2 tours, c'est une constante à changer (coût : latence sur toute question).
5. Les messages historiques conservent leur niveau d'origine (affichage « Réflexion »/« Investigation » sur l'historique), aucune réécriture de masse.

### Risques classés

1. **Ordre de déploiement** : dashboard déployé avant le middleware ⇒ `400 Niveau inconnu` sur tous les envois locaux. Mitigation : phase 1 d'abord, alias conservés, vérification de bout en bout avant de déployer le dashboard.
2. **Latence perçue** : l'évaluation par tour ajoute un appel LLM à chaque question, sur un modèle 1,7 B à ~15 tok/s. Mitigation : `MIN_TURNS = 1`, réponse directe sans recherche conservée, ETA honnête, et surveillance des `chat_stage_timings`.
3. **Cache KV** : un prompt de synthèse unifié invalide le cache une fois pour tout le monde (acceptable, règle 3 de `docs/PROMPT_CACHE.md`) ; risque réel = réintroduire un placeholder dynamique dans le `system` → bloqué par `PromptCacheStabilityTest`.
4. **Migration KeyValue partielle** : un admin qui a réglé le shopping ou les meta-moteurs par niveau perd ses réglages si la reprise `deep → local` est oubliée. Vérifiable par test de migration.
5. **Verrou de génération par utilisateur** (`hasRunningAssistantMessage`, 409) : avec un mode plus lent, une génération longue bloque tout nouvel envoi, toutes conversations confondues. À traiter dans un lot ultérieur (file d'attente), sinon frictions quotidiennes.
6. **Sources serveur désynchronisées** : `middleware.py` local en retard → éditer la copie Nextcloud avant tout changement, et non depuis le serveur.
7. **Android** : FGS `dataSync` tué par des surcouches constructeur ; plafond 6 h Android 15 (non bloquant ici) ; quota de jobs Android 16 si WorkManager était choisi (d'où FGS direct). Prévoir repli polling et reprise au lancement.
8. **Desktop Wayland** : `tray-icon` peut être limité selon le compositeur ; repli = notification seule + app en arrière-plan sans icône.
9. **Distillation nocturne** : si `local` n'est pas déclaré éligible, le corpus s'arrête (perte silencieuse de données d'entraînement).
10. **Un seul slot llama.cpp** (`parallel = 1`) : deux générations simultanées (deux comptes, ou `distill` la nuit) se mettent en `waiting` jusqu'à 30 tentatives.

### Questions ouvertes (non bloquantes, valeurs par défaut proposées)

- Formulation exacte du sous-titre UI (proposition §7.24) — ajustable sans impact technique.
- Faut-il notifier **tous** les appareils du compte plutôt que l'appareil émetteur (`PushDeviceRepository`) ? Défaut : conserver le comportement actuel (appareil émetteur).
- Faut-il autoriser plusieurs générations simultanées pour un même compte ? Défaut : non (hors périmètre).

---

## 10. Décomposition de la confiance

| Composante | Points | Justification |
|---|---|---|
| Compréhension du codebase | **36 / 40** | chaîne complète tracée et grep-vérifiée (contrôleur, énum, entité, routage, constantes par niveau, admin, KeyValue, distillation, front, SSE, push) ; zones non lues ligne à ligne : specs e2e, Kotlin Android (via rapport), `Service/Distill/*` au-delà du point de branchement. |
| Vérification externe | **20 / 30** | Android FGS/WorkManager et Rust (notify-rust, tray-icon) confirmés par sources secondaires et documentation officielle pour les workers longue durée ; non vérifié : doc officielle llama.cpp `reasoning_effort` (le comportement interne est déjà documenté et testé dans le dépôt), détails Wayland du tray. |
| Cohérence design / validation | **17 / 20** | quatre alternatives comparées, compatibilité ascendante assurée par alias, critères d'acceptation observables ; incertitude résiduelle sur le coût réel de l'évaluation par tour. |
| Incertitude résiduelle | **6 / 10** | le middleware a été inspecté (profils, code de validation) mais la modification reste un changement serveur à valider en conditions réelles ; MIN_TURNS=1 est un choix produit à confirmer. |
| **Total** | **79 / 100** | **Good** — approche bien étayée, un changement serveur et un choix produit borné restent à confirmer. |

---

## 11. Persistance et passation

- Plan complet enregistré dans **`.vibe/plans/20261213-195200-fusion-modes-chat-local-plan.md`** (`/home/anthony/Workspace/dashboard/.vibe/plans/20261213-195200-fusion-modes-chat-local-plan.md`) — le fichier a été relu après écriture pour vérifier son contenu.
- **Aucun fichier d'implémentation modifié** : seules des lectures ont été faites côté dépôt ; côté serveurs, uniquement de la lecture (aucun redémarrage, aucune écriture, aucun déploiement).
- Pour reprendre : demander au prochain agent de lire `.vibe/plans/20261213-195200-fusion-modes-chat-local-plan.md` avant toute action, puis d'attaquer la **phase 0** (resynchronisation de la copie Nextcloud du middleware) et la **phase 1**, avec l'accord explicite du propriétaire pour le changement home-server.
- En attente d'approbation explicite : aucune implémentation ne démarre avant.

---

## Revision — 2026-12-13T20:10Z (décisions du propriétaire)

**Décisions actées** (elles remplacent les hypothèses 1 et 4 du §9) :

1. **« Assistant » et « Pro » conservés tels quels** — aucune modification de `ChatToolLoopService` ni de `generatePro()`. Le sélecteur expose donc trois entrées : `local` (fusionné), `local:assistant`, `pro`.
2. **`MIN_TURNS = 1`** confirmé : la promesse « recoupement multi-tours obligatoire » de l'ancienne Investigation est abandonnée au profit d'une profondeur adaptative (1 tour accepté, jusqu'à 4 si l'évaluation demande `research_more`). L'étape 13 de la phase 3 est donc à implémenter exactement ainsi.

### Question tranchée : « notification native locale » vs FCM/APNs

**FCM** = *Firebase Cloud Messaging* (Google) ; **APNs** = *Apple Push Notification service*. Ce sont les deux canaux de push **serveur → application native** : le backend envoie un message à Google/Apple, qui le délivre à l'appareil **même application fermée**. Il faut : un jeton d'enregistrement par appareil (donc étendre `push_device`, qui ne stocke aujourd'hui que des endpoints Web Push — voir `docs/API_BACKEND.md`, « pas de champ fournisseur »), les identifiants du projet Firebase/clé APNs dans l'archive GPG, un nouveau service d'envoi dans `dashboard-prod`, et un appel sortant vers Google/Apple à chaque fin de génération.

Conséquence concrète de **rester en notification locale** (option retenue, §5.3 option A) :

| Aspect | Notification locale (retenu) | FCM/APNs (écarté pour ce lot) |
|---|---|---|
| Appui technique | le client garde la génération attachée : desktop = processus en tray, Android = foreground service `dataSync` + `POST_NOTIFICATIONS` | nouveau canal serveur + secrets + schéma `push_device` |
| App **entièrement fermée** | **pas de notification** à l'instant T ; l'état est retrouvé au prochain lancement (`maybeReattachStream`, reprise de conversation) | notification délivrée même app fermée |
| Fuite de métadonnées | aucune : rien ne sort du LAN (« Réponse prête. » est émis localement) | Google/Apple apprend qu'une notification existe (contenu non transmis) |
| Dépendance externe | aucune | compte Google/Apple + SDK + secret à gérer |
| Desktop Linux | seule option réaliste (pas d'équivalent FCM/APNs) | sans objet |

**Ce que cela implique à accepter explicitement** : sur Android, fermer l'app UI suffit (le service de premier plan continue, la notification persistante le signale), mais **tuer le processus** (balayage dans le gestionnaire de tâches, surcouche constructeur agressive) supprime la notification de fin ; sur desktop, quitter complètement l'app (pas « fermer la fenêtre ») fait la même chose. Ce sont les deux seules régressions de confort par rapport à un push natif, et elles sont bornées : à la relance, la conversation affiche la réponse terminée.

**Recommandation maintenue** : notification locale pour ce lot (cohérente avec la promesse « 100 % local » — un push Google pour un mode privé serait contradictoire). FCM reste une extension possible et strictement additive plus tard, à condition de traiter la métadonnée comme une sortie réseau et de le dire dans l'UI.

### Ajustements induits dans le plan

- §7 phase 5.29 : ajouter la mention explicite de la limite « processus tué = pas de notification » dans `minichat-cli/docs/ANDROID.md` et `docs/DESKTOP.md`, et dans l'interface `minichat-cli--dashboard--http-sse.md`.
- §8 critères d'acceptation : préciser « application en arrière-plan ou UI fermée, **processus vivant** » ; ajouter le cas de reprise après kill (réponse complète visible au relancement, sans notification rétroactive).
- §9 risque 7 conservé ; ajouter que l'absence de push natif est un **choix documenté**, pas une lacune.

**Confiance mise à jour : 81/100 (Good)** — composante « incertitude résiduelle » portée de 6 à 8/10 : les deux choix produit qui restaient ouverts sont tranchés ; il ne subsiste que la validation en conditions réelles du profil `local` côté middleware (36 + 20 + 17 + 8 = 81).


## Révision — 2026-12-13 (implémentation)

Plan approuvé puis implémenté. Écarts et précisions constatés pendant la mise en œuvre :

- **Arrêt immédiat** : la lecture en flux des appels bloquants (`chat()`) n'est activée que si la sonde d'annulation est *armée* (`ChatGenerationCancellation::isArmed()`). Hors génération annulable (admin, distillation, tests), la lecture reste d'un seul bloc JSON : les mocks existants et le contrat de réponse ne changent pas. Approche « stream + poll `1.0s` » abandonnée après mesure (retour seulement à la fin de la réponse).
- **Migration des clés KeyValue** : `Version20261213193000` copie `deep` → `local` et normalise les clés historiques ; l'historique `ChatMessage` n'est pas réécrit (normalisation à la lecture).
- **Middleware** : le profil `local` est *additif* ; les profils historiques restent acceptés pour les anciens clients.
- **Clients** : le desktop n'embarque pas de tray GTK (`tray-icon` rejeté pour sa dépendance GTK) ; `ksni` (D-Bus, pur Rust) est utilisé.
- **Publication** : binaires et APK publiés sur les URLs publiques ; l'APK/binaires envoient `level: "local"`, donc le dashboard de production doit être déployé (`main`) avant usage.
- Vérifications : `php bin/phpunit tests/Service/Chat tests/MessageHandler tests/Controller tests/Command` → 403 tests OK ; `node --test tests/Frontend/*.test.cjs` → 82 OK ; `cargo test` minichat-core/gui → 115 OK.
