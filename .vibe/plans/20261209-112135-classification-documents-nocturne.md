# Plan — Service nocturne d'extraction + classification documentaire (serveur home `.59`)

**Statut : Draft — en attente de validation utilisateur.**

| Métadonnée | Valeur |
|---|---|
| Créé le | 2026-12-09 11:21:35 +01:00 |
| Projet (racine Git) | `/home/anthony/Workspace/dashboard` |
| Branche au moment du plan | `feat/camera-motion-events` (working tree **non propre** : 7 fichiers modifiés, 14 non suivis — travail de l'opérateur, non touché) |
| Tâche | Service nocturne (0h–6h) sur `.59` : parcours récursif de dossiers de `/mnt/nextcloud_disk`, extraction texte (PDF, images/scans, DOCX/ODT, XLSX/ODS), classification par le LLM local LFM3 (tags + mini-résumé), stockage SQLite ; usage ultérieur pour ranger l'arborescence (one-shot puis nouveaux documents) |
| Cible d'exécution | `192.168.1.59` (`DELL-SERVER-HOME`, Debian 13.8) — **aucune modification apportée par ce plan** |
| Auteur | agent principal + 3 explorateurs (`explorer-repo`, `researcher-web`, `explorer-server`) + 1 validateur (`tester-fts-sql`, GLM Flash) |
| Score de confiance | **81/100 — Good** (voir §10) |

---

## 1. Résumé exécutif

**Direction recommandée** : un service Python conteneurisé `doc-classifier`, versionné dans ce dépôt (`doc-classifier/`, sur le modèle de `ha-collector/`), déployé dans `~/docker/doc-classifier` sur `.59`, déclenché par un **timer systemd root** (`Persistent=true`, `Type=oneshot`) vers 00:30, qui :

1. énumère de façon **incrémentale** les fichiers ciblés de `/mnt/nextcloud_disk/files/{Anthony,Audrey}` (HDD 1,8 T, ~1 220 documents texte + ~46 400 images dont une fraction seulement de scans) ;
2. extrait le texte via un **méta-moteur modulaire par famille** (poppler `pdftotext` → OCR Tesseract `fra+eng` en repli, XML OOXML/ODF en Python pur pour DOCX/ODT/XLSX/ODS, LibreOffice headless optionnel pour le legacy) ;
3. classifie chaque document via **une instance llama.cpp dédiée** (même GGUF `LFM3-1.7B-Q4_K_M`, `--reasoning off`, `-c 8192`, `-t 4`, `127.0.0.1:8082`) avec **sortie contrainte par JSON Schema** ;
4. persiste tout dans **SQLite + FTS5** sur le NVMe (`~/docker/doc-classifier/data/index.sqlite3`), avec idempotence par `(size, mtime_ns)` + déduplication par `sha256` du contenu ;
5. produit un **rapport de rangement** (CSV/table de propositions) sans jamais déplacer de fichier.

**Pourquoi cette direction** : elle réutilise les conventions du dépôt (service `.59` de la forme `ha-collector/`: `Dockerfile` + `collector.py` + `compose.yml` + `secrets/*.env.example`, `logging.basicConfig`, `restart: unless-stopped`), le modèle déjà servi sur la machine (aucun nouveau modèle à télécharger, sha256 déjà connu), et l'index FTS5 déjà pratiqué sur `.59` (`/var/lib/local-research-agent/research.sqlite3`, `research_fts` en `tokenize='unicode61 remove_diacritics 2'`). Elle évite les deux pièges majeurs établis par l'investigation : **`Docling` (pic RSS 6,16 Go > 5,2 Go libres)** et **le serveur LLM du chat qui renvoie un `content` vide** quand `--reasoning auto --reasoning-budget 600` est actif.

**Score global : 81/100 (Good)** — architecture et contraintes matérielles solidement établies, une inconnue bornée demeure : le débit réel et la qualité en français de LFM3-1.7B sur ce CPU (aucune mesure, aucune évaluation publiée par langue).

---

## 2. Périmètre et état du dépôt

### 2.1 Inspecté

- Dépôt `dashboard` : `compose.yml`, `compose.llm.yml`, `compose.prod.yml`, `compose.e2e.yml`, `scripts/fetch-llm-model.sh`, `ha-collector/`, `Docker/llm/`, `docs/LOCAL_SETUP.md`, `docs/ARCHITECTURE.md`, `docs/PRODUCTION_DEPLOYMENT.md`, `symfony/src/{Entity/KeyValue.php,Enum/KeyValueKey.php,Repository/KeyValueRepository.php}`, `symfony/src/Service/Chat/*`, `symfony/src/Scheduler/*`.
- Serveur `.59` (SSH, lecture seule) : arborescence `/mnt/nextcloud_disk`, droits, recensement par extension (`oc_filecache` + `find`), stacks `~/docker/*` (`ha-collector`, `solar-collector`, `imager`), `~/nextcloud/docker-compose.yml`, unités systemd `local-research-{llm,agent}.service` + `research-middleware.service`, `/opt/local-research-agent`, cron root, timers systemd, ressources (CPU/RAM/disque/logs Docker).
- Index plein-texte Nextcloud : `oc_fts_sql_documents`, `oc_fulltextsearch_index`, `oc_fulltextsearch_ticks`, code `~/nextcloud/custom_apps/fts_sql/lib/Extraction/*.php`.

### 2.2 Instructions applicables

- `AGENTS.md` (racine) : accès SSH autonome aux deux serveurs, `sudo -S` via `~/.vibe/.env` (`SERVER_HOME_PWD`), **jamais afficher les mots de passe**, suites de tests complètes réservées à GitHub Actions, état applicatif non métier dans `KeyValue`/`KeyValueKey`.
- `~/.vibe/AGENTS.md` (utilisateur) : PHP/JS en Docker, sous-agents nommés, un seul `qwen-worker`, main agent responsable de la validation finale.

### 2.3 Exclusions explicites

- `files_versions` (≈ 26,3 Go) et `files_trashbin` (≈ 7,2 Go) : **exclus** du parcours (doublons d'historique, cf. §7.1).
- `appdata_*`, `cache/`, `uploads/`, `eurooffice/`, `avatars/`, `files_external/`, `*.log`, `owncloud.db`.
- Audio (~8 300 fichiers, 64 Go) et vidéo : hors périmètre.
- Aucune action sur le serveur public `217.154.14.130` ; aucune intégration Symfony en v1 (voir §9, question ouverte Q3).
- `docs/ARCHITECTURE.md` et `docs/PRODUCTION_DEPLOYMENT.md` sont modifiés non commités : les numéros de ligne cités s'y réfèrent à l'état courant du working tree.

---

## 3. Constatations sur le code existant et l'infrastructure

### 3.1 Modèle de service `.59` déjà versionné dans ce dépôt (à imiter)

- `ha-collector/Dockerfile` (5 lignes, `python:3.13-alpine`), `ha-collector/collector.py` (4,4 ko, bibliothèque standard seule, boucle `while running` + `signal`, log `print(..., flush=True)`), `ha-collector/compose.yml` (`network_mode: host`, `restart: unless-stopped`, `env_file: secrets/ha-collector.env`), `ha-collector/secrets/ha-collector.env.example`.
- Sur `.59`, le même service tourne dans `~/docker/ha-collector/` ; `solar-collector` ajoute `logging.basicConfig` + utilisateur non-root (`useradd --system --uid 10000`), `imager/docker-compose.yml:39-53` montre la persistance SQLite (`./data/queue.sqlite3`) + un sidecar `alpine:3.22` qui écrit `/etc/crontabs/root` et lance `exec crond -f`.

### 3.2 Stack LLM existante sur `.59` (hors Docker, en systemd)

| Élément | Fait vérifié |
|---|---|
| Modèle | `LiquidAI/LFM3-1.7B-GGUF:Q4_K_M`, blob `…/blobs/3793e1e6e2266919d6e015287221b41100175a98eddaba92e111aed3b05c93c4`, **1 099 627 808 o**, lien `…/snapshots/cd0c74c…/LFM3-1.7B-Q4_K_M.gguf` |
| Service `local-research-llm.service` | `ExecStart` surchargé par `…/override.conf` → `llm_supervisor.py` ; processus réel : `llama-server -hf LiquidAI/LFM3-1.7B-GGUF:Q4_K_M -c 32768 -t 4 -tb 4 -np 1 --temp 0.1 --top-k 50 --repeat-penalty 1.1 --reasoning auto --reasoning-budget 600 --host 127.0.0.1 --port 8081 --slot-save-path /var/lib/local-research-agent/kv-cache --load-mode mmap+mlock` ; RSS ≈ 1,97 Go |
| Endpoint | `http://127.0.0.1:8081/v1` — OpenAI-compatible, **sans auth, loopback seulement** ; `/v1/models` → 1 modèle, `n_ctx 32768`, 1 slot, texte seul (pas de vision) |
| Binaire | `/opt/local-research-agent/llama.cpp/build/bin/llama-server`, `version: 1.1.0-dev (build 1, commit 01d5774)` ; variante Vulkan dans `llama-vulkan/build/bin/` (iGPU UHD 620, `SupplementaryGroups=render`) |
| Middleware | `research-middleware.service` → `uvicorn middleware:app --host 127.0.0.1 --port 8090`, `EnvironmentFile=/etc/local-research-middleware.env` (`MIDDLEWARE_TOKEN`) ; verrou fichier → **une seule génération**, sinon HTTP 409 |
| Recherche | SearXNG `127.0.0.1:8888`, shopping `127.0.0.1:8092`, app `0.0.0.0:8088` |

**Piège majeur vérifié (test réel)** : avec `--reasoning auto --reasoning-budget 600`, une requête `POST /v1/chat/completions` + `response_format: json_schema` **est acceptée mais renvoie `content` vide**, tout le budget partant en `reasoning_content` (`finish_reason: length`). Le dépôt connaissait déjà ce comportement et le contourne par un profil middleware à `reasoning_effort: none` (`symfony/src/Service/Chat/ChatMemoryService.php:72-76`). C'est la raison du choix d'une **instance dédiée avec `--reasoning off`** (§5).

### 3.3 Conventions réutilisables (dépôt)

- Prompt **stable en préfixe** + « JSON strict » + parse tolérant + retry par sweep : `ChatMemoryService.php:30`, `:85-91`, `:348-381` ; `max_tokens` dédié, `temperature 0.1`, profil interne.
- Un handler de scheduler ne fait que **dispatcher**, jamais d'appel LLM direct (`ChatMemorySweepHandler.php:11-33`).
- Cron **horodaté** plutôt que `every()` quand l'intervalle approche le `--time-limit=3600` des workers (`symfony/src/Scheduler/ScheduleProvider.php:33-36`).
- Filet de sécurité qui clôt les états bloqués (`ChatStaleGenerationSweepHandler.php:27-51`), handlers qui n'échouent jamais.
- **Confidentialité des logs** : « aucun contenu de conversation ni résumé n'est loggé » (`ChatMemoryService.php:25`, `:106-109`) — règle à étendre aux documents.
- État non métier : `KeyValue` + `App\Enum\KeyValueKey` (`AGENTS.md:43-48`) — non applicable ici (SQLite propre au service), mais utile si un jour le dashboard affiche l'état du service.

### 3.4 Données à traiter sur `.59`

| Extension | Fichiers (index NC) | Taille | Commentaire |
|---|---|---|---|
| pdf | 976 | 685 Mo | 789 indexés par Nextcloud, **593 seulement avec > 200 car.** |
| docx | 105 | 40 Mo | 99 avec > 200 car. |
| epub | 85 | 129 Mo | **aucun extracteur** (Nextcloud : `unsupported`) |
| txt | 19 | 117 ko | |
| xlsx | 15 | 939 ko | |
| rtf / odt / ods / pptx / doc / html / md / csv | 24 | — | legacy `doc`/`ppt` = 4 fichiers |
| jpg / jpeg / png / heic | ≈ 42 800 | ≈ 76 Go | **0 % de contenu indexé** ; quelques centaines de scans probables parmi eux |

- **Droits** : `files/` = `www-data:www-data` (uid/gid 33) ; `anthony` (uid 1000) **n'a aucun droit de lecture** → le job doit tourner **root** ou en `user: "33:33"`.
- **Volume** : `≈ 135 700 fichiers / 222,8 Go` (somme de sous-arbres ; `df` → 210 G utilisés, 1,5 T libres ; 290 231 inodes utilisés). Un `find` complet **ne termine pas** en 3 minutes à cache froid → **le parcours doit être incrémental**, pas un balayage complet.
- **Disque** : HDD 2,5" `TOSHIBA MQ04ABD200` (rotational) sur `/dev/sdb1` autofs ; NVMe `/dev/nvme0n1p2` (353 G libres) pour la base.

### 3.5 Index plein-texte Nextcloud (constat décisif)

- App custom `fts_sql` : extracteurs PHP purs (`PdfExtractor` maison, `OoxmlExtractor`, `OdfExtractor`, `DocExtractor`/PhpWord, `XlsExtractor`/PhpSpreadsheet, `PptExtractor`), **aucun binaire externe, aucun OCR** (`lib/Extraction/*.php`, enregistrement `lib/AppInfo/Application.php:53`).
- Table `oc_fts_sql_documents` : `document_id` = `fileid` (join direct `oc_filecache`), `modified` = mtime, `link` = URL `…/index.php/f/<fileid>`, **`hash` NULL sur 61 637/61 637 lignes** (jamais alimenté : `IndexMappingService.php:38,51`).
- Couverture : pdf 789/976, docx 105/105, xlsx 15/15, odt 4/4, ods 1/1 ; **images 0 % de contenu** ; 58 498 lignes sur 61 637 sans contenu. PDF : 132 vides, 151 « parser gave up », 2 chiffrés.
- **Conclusion** : réutilisation **partielle et optionnelle** (voir §5 et §7.6) — utile pour un backfill à bas coût sur les documents texte déjà extraits, inutilisable pour les scans et sans hash d'idempotence.

### 3.6 Fenêtre nocturne et ressources

- CPU `i5-8350U` (4 cœurs / 8 threads), **AVX2 seulement**, governor `powersave`, ~1 039 MHz mesurés.
- RAM 11 Go, **5,2 Go disponibles** au relevé (llama chat 1,97 Go, Immich ML/Postgres, Nextcloud) ; **zram 16 Go à 4,2 Go utilisés** = pression mémoire réelle.
- Cron root existant : `*/5` `nextcloud cron.php`, `*/10` `occ preview:pre-generate` (nice 19, ionice c3). Timers dans la fenêtre : `dpkg-db-backup` 00:00, `logrotate` ~00:26, `fstrim` lundi 00:48, `apt-daily` ~02:03, `e2scrub_all` dimanche 03:10 ; `apt-daily-upgrade` ~06:40. **Aucune sauvegarde borg/restic planifiée.**
- Docker 29.10.1 / Compose v5.8.1, `overlayfs`, `/var/lib/docker` 21 G, **pas de rotation de logs Docker** (`/etc/docker/daemon.json` absent).
- Python hôte 3.13.5, **pas de pip système**, `python3-venv` installé, `ensurepip` → pip 25.1.1 ; module `sqlite3` 3.46.1 (FTS5 présent) ; **CLI `sqlite3` absent** ; `pdftotext`, `tesseract`, `soffice`, `exiftool`, `jq` absents de l'hôte et du conteneur `nextcloud25` (sauf `gs`).

---

## 4. Recherche externe (faits vérifiés, sources datées)

| Sujet | Fait retenu | Source |
|---|---|---|
| PDF texte | `page.get_text("text")` de PyMuPDF suit l'ordre du flux PDF, pas l'ordre de lecture ; `sort=True` est une heuristique | [PyMuPDF, TextPage](https://pymupdf.readthedocs.io/en/latest/textpage.html) (consultée 2026-12-09) |
| Licence PDF | PyMuPDF = **AGPL-3.0 ou licence commerciale Artifex** ; pdfplumber = MIT, poppler = GPL-2 (binaire, appel en sous-processus) | [PyPI pymupdf](https://pypi.org/project/pymupdf/), [pymupdf.io/licensing](https://pymupdf.io/licensing), [pdfplumber](https://github.com/jsvine/pdfplumber) |
| PDF scannés | Aucun outil texte ne fait d'OCR : texte vide sur scan ; `ocrmypdf -l eng+fra` documenté | [OCRmyPDF languages.md](https://github.com/ocrmypdf/OCRmyPDF/blob/main/docs/languages.md) |
| OCR CPU | RapidOCR 3.x (Apache-2.0, ONNX) ≈ mêmes modèles PP-OCR que PaddleOCR, **0,5 s (mobile) à 2,5 s (medium) / page**, CER ≤ 0,01 sur pages propres ; **page française invalide dans ce corpus → aucune preuve FR** | [ocracy issue #22](https://github.com/thorwhalen/ocracy/issues/22) (travaux 2026-10) ; [PaddleOCR](https://pypi.org/project/paddleocr/), [RapidOCR](https://pypi.org/project/rapidocr/) |
| LibreOffice headless | **Aucune image Docker officielle** ; `docker.io/libreoffice/online` figée depuis **2020-09-08** | [wiki TDF LibreOffice Online](https://wiki.documentfoundation.org/Development/LibreOffice_Online), Docker Hub API (2026-12-09) |
| LibreOffice paquets | `libreoffice-{core,writer,calc}-nogui` = « without GUI support for server-based or commandline usage » | [packages.debian.org trixie](https://packages.debian.org/trixie/libreoffice-core-nogui) |
| LibreOffice pièges | une seule conversion par invocation (`--convert-to`/`--outdir` : « last value is effective ») ; profil isolé `-env:UserInstallation=file:///tmp/…` | [help start_parameters](https://help.libreoffice.org/latest/en-US/text/shared/guide/start_parameters.html) |
| XLSX/ODS multi-feuilles | export CSV : 12ᵉ paramètre `-1` = toutes les feuilles ; **défaut = première feuille seulement** (perte silencieuse) | [help csv_params](https://help.libreoffice.org/latest/en-US/text/shared/guide/csv_params.html) |
| LibreOffice robustesse | Gotenberg redémarre LibreOffice tous les N documents et le tue au-delà d'un plafond mémoire ⇒ fuite mémoire connue ; budget conseillé 900 Mo/2 Go | [gotenberg configuration](https://gotenberg.dev/docs/configuration), [operate/limits](https://gotenberg.dev/docs/operate/limits) |
| Tout-en-un | Docling : pic RSS **6,16 Go** (backend native) / 2,42 Go (pypdfium) ; MarkItDown : images via **services web** et « may not be the best option for high-fidelity » | [arXiv 2408.09869v5](https://arxiv.org/html/2408.09869v5), [markitdown README](https://github.com/microsoft/markitdown) |
| llama.cpp sortie contrainte | `-j/--json-schema`, `-jf`, `--grammar`, `--grammar-file`, `--jinja` (activé par défaut), `response_format` accepte `json_schema` | [tools/server/README.md](https://github.com/ggml-org/llama.cpp/blob/master/tools/server/README.md) (2026-12-09) + `llama-server --help` du binaire `.59` (1.1.0-dev) |
| llama.cpp défauts CPU | `-ngl` défaut = **auto**, `-t` défaut = **moitié des vCPU** (`common_cpu_get_num_math()`), `-c` défaut = **valeur du modèle** (262 144 pour LFM3) ⇒ **toujours borner `-c` et forcer `-t`/`-ngl`** | README llama.cpp + `common/common.cpp:149-150,312-317` |
| Débit attendu | 1,5 B Q4_K_M, CPU seul : **9–40 tok/s** génération, 50–124 tok/s prefill selon vCPU (2 vCPU mesurés, EPYC/Xeon) → analogie, **pas une mesure de LFM3** | [Divyn/llm-on-cheap-cpu-servers](https://github.com/Divyn/llm-on-cheap-cpu-servers) (2026-12-04) |
| Modèle | `LiquidAI/LFM3-1.7B` (1,73 B), contexte **262 144**, langues déclarées **dont fr**, licence **LFM Open v1.0 (commercial si revenu < 10 M$)** ; « not recommended for agentic coding or complex multi-step reasoning » | [blog Liquid 2026-10-27](https://www.liquid.ai/blog/lfm3), carte [LFM3-1.7B-GGUF](https://huggingface.co/LiquidAI/LFM3-1.7B-GGUF) |
| SQLite FTS5 FR | tokenizers `unicode61` (défaut), `ascii`, `porter` (**anglais**), `trigram` ; `remove_diacritics` **défaut 1** ⇒ `eleve` ≈ `élève` | [sqlite.org/fts5.html](https://sqlite.org/fts5.html) |
| SQLite WAL | lecteurs/écrivain non bloquants, **un seul écrivain**, `busy_timeout` ; **WAL interdit sur système de fichiers réseau** | [sqlite.org/wal.html](https://sqlite.org/wal.html), [busy_timeout](https://sqlite.org/c3ref/busy_timeout.html) |
| DuckDB | un seul processus en lecture-écriture ⇒ inadapté au cas « job nocturne écrivain + lecteur en journée » | [duckdb concurrency](https://duckdb.org/docs/2.0/connect/concurrency.html) |
| Planification | cron : granularité 1 min, **ne rattrape pas** les exécutions manquées ; systemd timer : `Persistent=`, `AccuracySec=` (défaut 1 min), `Type=oneshot` ⇒ **timeout désactivé par défaut** | [crontab(5)](https://man7.org/linux/man-pages/man5/crontab.5.html), [systemd.timer(5)](https://www.freedesktop.org/software/systemd/man/latest/systemd.timer.html), [systemd.service(5)](https://www.freedesktop.org/software/systemd/man/latest/systemd.service.html) |
| Arrêt conteneur | `docker stop` → SIGTERM puis SIGKILL après `--stop-timeout` | [docs docker stop](https://docs.docker.com/reference/cli/docker/container/stop/) |

**Corrections apportées par rapport à la demande initiale** : (a) ce n'est pas « LFM2/LFM3 1,7B » mais **LFM3-1.7B** ; (b) il n'existe **pas d'image LibreOffice officielle** ; (c) `-t` par défaut ≠ `nproc` (4 et non 8 sur ce CPU) ; (d) `-c` par défaut = 262 144 ⇒ le laisser libre alloue plusieurs Go de KV cache ; (e) l'export ODS/XLSX sans `-1` perd les feuilles suivantes ; (f) FTS5 gère les accents mais **pas** le stemming français.

---

## 5. Options considérées

### 5.1 Méta-moteur d'extraction

| Option | Avantages | Inconvénients | Verdict |
|---|---|---|---|
| **A. Tout-en-un** (Apache Tika, Docling, Unstructured, MarkItDown) | un seul appel, formats nombreux | Docling : pic **6,16 Go > 5,2 Go libres** ; MarkItDown : images via **web** (inacceptable pour des documents personnels) ; Tika : JVM à dimensionner, aucun RSS primaire ; Unstructured : empile les mêmes dépendances système | **rejeté** |
| **B. Réutiliser uniquement `oc_fts_sql_documents`** | zéro code d'extraction, déjà incrémental | **aucun OCR** (images 0 %, 19 % de PDF < 50 car., 132 vides), `hash` NULL, 187 PDF absents, couplage à une app custom + MariaDB | **rejeté comme source unique** |
| **C. Méta-moteur modulaire par famille (retenu)** | coût CPU/RAM maîtrisé, OCR ciblé, formats maîtrisés, licences sûres (poppler en sous-processus, pdfplumber MIT, XML en stdlib) | plus de code (~6 modules), qualité variable selon l'extracteur | **retenu** |

### 5.2 Voie d'appel du LLM

| Option | Avantages | Inconvénients |
|---|---|---|
| Réutiliser `127.0.0.1:8081` | zéro processus en plus | `--reasoning auto --reasoning-budget 600` ⇒ **`content` vide** (reproduit) ; 1 slot partagé avec le chat ; il faudrait redémarrer un service de prod pour changer les flags |
| Passer par le middleware `:8090` | profils (`reasoning_effort: none`), verrou, gestion 409/503 déjà écrites | verrou **partagé avec le chat** ⇒ 409 en pleine nuit si une génération tourne ; dépendance à `llm-config.json` (hors dépôt) ; pas de `/v1/models` |
| **Instance dédiée `127.0.0.1:8082` (retenu)** | `--reasoning off` explicite ⇒ plus de `content` vide ; slot et KV dédiés ; flags maîtrisés (`-c 8192`, `-t 4`, `-ngl 0`, `--jinja`) ; mêmes poids partagés par `mmap` (coût RAM marginal ≈ 300–500 Mo) | un process de plus ; concurrence CPU avec le chat (nuit = faible) ; image llama.cpp à épingler |

### 5.3 Planification

| Option | Verdict |
|---|---|
| cron root (`/etc/cron.d/`) | simple, cohérent avec le cron Nextcloud existant ; **ne rattrape pas** un arrêt machine |
| Sidecar `alpine` + `crond` (modèle `imager`) | garde tout dans le compose ; même limite de rattrapage ; granularité 1 min |
| **systemd timer root `Persistent=true` + `Type=oneshot` (retenu)** | rattrapage après arrêt, pas de timeout par défaut pour un job de plusieurs heures, `AccuracySec`/`RandomizedDelaySec` maîtrisés, journal structuré |

### 5.4 Stockage

SQLite + WAL retenu (écrivain nocturne unique, lecteurs en journée, FTS5 intégré). DuckDB écarté (mono-écrivain exclusif). L'index va sur **NVMe**, pas sur le HDD des données.

---

## 6. Conception recommandée

### 6.1 Vue d'ensemble

```
systemd timer (root, 00:30, Persistent=true)
   └─> doc-classifier.service (oneshot)
         └─> docker compose run --rm classifier run --until 05:30
               ├─ scan incrémental  /mnt/nextcloud_disk/files/{Anthony,Audrey}  (lecture seule, root/33:33)
               ├─ méta-moteur d'extraction (sous-processus bornés : pdftotext, tesseract, unzip/XML)
               ├─ LLM  POST http://llm:8082/v1/chat/completions  (response_format json_schema)
               └─ SQLite  ~/docker/doc-classifier/data/index.sqlite3  (WAL, FTS5)
```

- Compose `doc-classifier/compose.yml` : 2 services (`classifier`, `llm`) + 1 profil optionnel `office` (LibreOffice).
- Réseau : `llm` non publié (exposé seulement au réseau compose) ; `classifier` sans port.
- Volumes : `/mnt/nextcloud_disk:/data/nextcloud:ro`, `./data:/data`, `./taxonomy.yaml:/app/taxonomy.yaml:ro`, GGUF `:ro`.

### 6.2 Modèle de données SQLite (DDL cible)

```sql
PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA busy_timeout=5000;

CREATE TABLE documents (
  id                INTEGER PRIMARY KEY,
  path              TEXT NOT NULL UNIQUE,      -- chemin relatif à /data/nextcloud
  ext               TEXT NOT NULL,
  size              INTEGER NOT NULL,
  mtime_ns          INTEGER NOT NULL,
  content_hash      TEXT,                      -- sha256 des octets du fichier
  text_hash         TEXT,                      -- sha256 du texte normalisé (dédup sémantique)
  text_len          INTEGER,
  text_source       TEXT,                      -- pdftotext|ocrmypdf|ooxml|odf|epub|nextcloud_fts|office
  extractor_version INTEGER NOT NULL,
  ocr_used          INTEGER NOT NULL DEFAULT 0,
  pages_read        INTEGER,
  ocr_pages         INTEGER,
  extracted_at      TEXT,
  status            TEXT NOT NULL,             -- pending|extracted|classifying|classified|skipped|error
  skip_reason       TEXT,                      -- unsupported|too_large|empty_text|excluded|duplicate
  error             TEXT,
  attempts          INTEGER NOT NULL DEFAULT 0,
  last_run_id       INTEGER REFERENCES runs(id)
);
CREATE INDEX idx_documents_status ON documents(status);
CREATE INDEX idx_documents_hash   ON documents(content_hash);

CREATE TABLE document_text (            -- texte tronqué conservé pour recherche + audit
  document_id INTEGER PRIMARY KEY REFERENCES documents(id) ON DELETE CASCADE,
  text        TEXT NOT NULL,            -- plafonné (64 000 car.)
  truncated   INTEGER NOT NULL DEFAULT 0
);
CREATE VIRTUAL TABLE document_fts USING fts5(
  text, title, tags, summary,
  content='', tokenize="unicode61 remove_diacritics 1"
);

CREATE TABLE classifications (
  id              INTEGER PRIMARY KEY,
  document_id     INTEGER NOT NULL REFERENCES documents(id) ON DELETE CASCADE,
  content_hash    TEXT,                -- classif partagée entre doublons
  model           TEXT NOT NULL,       -- LiquidAI/LFM3-1.7B-GGUF:Q4_K_M
  prompt_version  INTEGER NOT NULL,
  taxonomy_version INTEGER NOT NULL,
  category        TEXT NOT NULL,       -- valeur d'enum du schéma
  subcategory     TEXT,
  tags            TEXT NOT NULL,       -- JSON array
  summary         TEXT NOT NULL,
  language        TEXT,
  confidence      REAL,                -- 'low|medium|high' mappé 0.3/0.6/0.9
  proposed_folder TEXT,                -- suggestion de rangement, jamais appliquée
  raw_json        TEXT,
  prompt_tokens   INTEGER, completion_tokens INTEGER, duration_ms INTEGER,
  created_at      TEXT NOT NULL
);
CREATE UNIQUE INDEX uniq_classif_doc ON classifications(document_id, prompt_version, taxonomy_version);

CREATE TABLE runs (
  id INTEGER PRIMARY KEY, started_at TEXT NOT NULL, ended_at TEXT,
  window_until TEXT, seen INTEGER DEFAULT 0, extracted INTEGER DEFAULT 0,
  classified INTEGER DEFAULT 0, skipped INTEGER DEFAULT 0, errors INTEGER DEFAULT 0,
  llm_calls INTEGER DEFAULT 0, llm_seconds REAL DEFAULT 0,
  interrupted INTEGER DEFAULT 0, notes TEXT
);
CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);  -- curseurs, compteurs
```

Toutes les écritures : **une transaction par document** (reprise idempotente après `SIGTERM`). `INSERT INTO document_fts(document_fts) VALUES('optimize')` en fin de nuit (hors transaction longue).

### 6.3 Méta-moteur d'extraction (règles par famille)

| Famille | Primaire | Repli / conditions | Budget |
|---|---|---|---|
| PDF | `pdftotext -layout` (poppler, sous-processus) | texte < 200 car./page ⇒ `ocrmypdf -l fra+eng --skip-text` **3 premières pages** ; sinon `pdfplumber` (MIT) si tableaux détectés | 60 s/fichier, 200 pages max lues |
| Images (scans candidats) | `tesseract -l fra+eng --psm 3` | — | 60 s, redimensionnement à 2 000 px de large |
| DOCX / PPTX | `zipfile` + XML (`word/document.xml`, `ppt/slides/*.xml`) en stdlib | — | 20 s |
| ODT / ODS | `zipfile` + `content.xml` (stdlib) | — | 20 s |
| XLSX / ODS (tableaux) | lecture cellules par feuille (voir note) | `LibreOffice --convert-to csv` avec **`-1`** si besoin de fidélité | 60 s |
| Legacy `.doc/.xls/.ppt`, `.rtf` | **LibreOffice** (profil compose `office`) | sinon `skipped: unsupported` | 120 s |
| EPUB | `zipfile` + XHTML (bonus, non demandé) | — | 20 s |

Notes : `pdfplumber` et non PyMuPDF (AGPL) ; Tesseract via paquets Debian `tesseract-ocr-fra` (**absent aujourd'hui partout**) ; LibreOffice en option à cause du pic mémoire (900 Mo conseillés) et de sa fuite connue — `UserInstallation` distinct par worker et redémarrage tous les 50 documents si activé.

**Filtre « scan » pour les ~42 800 images** (sinon le backfill est infini) : candidat si `(extension in {tif,tiff,png})` **ou** (`jpg/jpeg` **et** aucune métadonnée EXIF `Make/Model` **et** ratio proche A4/Letter **et** fichier > 150 ko). Les photos Immich (exif caméra) sont exclues d'office. Le seuil est un paramètre (`--scan-filter`), à calibrer sur un échantillon de 200 images avant le backfill.

### 6.4 Contrat LLM

- Endpoint : `POST http://llm:8082/v1/chat/completions`, `stream: false`, `temperature 0.1`, `top_k 50`, `repeat_penalty 1.1`, `max_tokens 320`, `response_format: {"type":"json_schema","json_schema":{"name":"doc_classification","strict":true,"schema":{…}}}`.
- Préfixe de prompt **strictement stable** (nom de modèle, taxonomie, consignes) puis contenu variable ⇒ réutilisation du cache de prompt llama.cpp (déjà pratiqué : KV-cache `--slot-save-path`).
- Budget d'entrée : **2 500 caractères** du texte (début) + 500 (fin) + indices (`filename`, `ext`, `size`, `mtime`, `folder`). Justification : sur 4 threads `powersave`/AVX2, un prefill de 6 000 tokens coûterait 1 à 2 minutes par document.
- Schéma : `category` (**enum fermé** de la taxonomie), `subcategory` (enum par catégorie), `tags` (array 3–8, minuscules, 1–3 mots), `summary` (1–2 phrases, ≤ 240 car.), `language` (enum `fr|en|autre`), `confidence` (enum `low|medium|high`), `suggested_folder` (enum = catégorie).
- Validation applicative systématique (schéma respecté, enums valides, longueurs) ; en cas d'échec : 1 retentat avec `max_tokens` réduit, sinon `status='error'` + `attempts++` (repris la nuit suivante).
- Instance dédiée : `llama-server -m /models/LFM3-1.7B-Q4_K_M.gguf -ngl 0 -t 4 -tb 4 -c 8192 -np 1 --jinja --reasoning off --temp 0.1 --top-k 50 --repeat-penalty 1.1 --host 0.0.0.0 --port 8080` (image `ghcr.io/ggml-org/llama.cpp:server@sha256:…` **épinglée par digest**). RAM attendue : 1,10 Go de poids partagés en `mmap` avec l'instance du chat + ~100 Mo de KV à 8 k + buffers ⇒ **≈ 300–500 Mo marginaux**.

### 6.5 Taxonomie (`doc-classifier/taxonomy.yaml`, `version: 1`)

Seed dérivé de l'arborescence constatée (`Anthony/files`, `Audrey/files`, `Partagé avec ouch`) : `administratif`, `financier` (factures, impôts, banque), `santé`, `logement`, `véhicule`, `travail`, `études`, `famille`, `loisirs-voyages`, `musique-partitions`, `photos-souvenirs`, `cuisine-recettes`, `technique-notices`, `correspondance`, `divers`. Chaque entrée : `label`, `description`, `examples`, `subcategories[]`. La taxonomie est **la seule source des enums** du schéma JSON ⇒ la modifier impose `taxonomy_version += 1` (reclassification ciblée possible avec `--reclassify`).

### 6.6 Idempotence, reprise, coût

- Clé d'identité : `path`. Ignoré si `(size, mtime_ns, extractor_version, prompt_version, taxonomy_version)` inchangés et `status='classified'`.
- Déduplication : `content_hash` (sha256 des octets, calculé pendant l'extraction, pas de lecture supplémentaire) ⇒ **une seule classification par hash**, réutilisée pour tous les chemins identiques (nombreux doublons Anthony/Audrey et `Partagé avec ouch`).
- Reprise : `SIGTERM` (docker `--stop-timeout 120`) ⇒ commit de la transaction courante, `runs.ended_at` + `interrupted=1`, sortie 0 ; la nuit suivante reprend là où le curseur s'est arrêté.
- Budget temps : `--until 05:30` (jamais au-delà) + `--max-llm-calls`, `nice -n 19` + `ionice -c3` (comme `occ preview:pre-generate`).
- Estimation : ~1 220 documents texte à 20–40 s/document (prefill ~700 tok + génération ~120 tok, hypothèse 10–30 tok/s) ⇒ **7 à 13 h** = **2 à 4 nuits** pour le one-shot ; images scans : +0,5 nuit par centaine, à calibrer.

### 6.7 One-shot, puis nouveaux documents

| Mode | Commande | Usage |
|---|---|---|
| backfill | `classifier run --backfill --priority=text` | 1re passe sur les 1 220 documents texte (les images ensuite : `--priority=scans`) |
| incrémental | `classifier run` | mode nightly par défaut : uniquement les nouveaux/modifiés |
| réutilisation Nextcloud | `classifier import-nextcloud-fts --snapshot /data/fts.jsonl` | seed `document_text` depuis un export `oc_fts_sql_documents` (pdf/docx/xlsx/odt/ods), `text_source='nextcloud_fts'` |
| rapport | `classifier report --out /data/rangement.csv` | CSV `path;category;subcategory;tags;summary;proposed_folder;confidence` pour revue humaine |
| audit | `classifier stats`, `classifier bench --n 10` | compteurs, mesure réelle tok/s et s/document |

Aucun déplacement/renommage de fichier n'est implémenté : le rangement reste une **proposition** (§9, décision utilisateur).

---

## 7. Plan d'implémentation ordonné

> Tous les nouveaux fichiers sont créés dans `doc-classifier/` du dépôt `dashboard` (sauf mention). Aucun fichier existant n'est modifié en v1, à l'exception d'une **section ajoutée** à `docs/ARCHITECTURE.md` (tableau des services `.59`) et de `docs/LOCAL_SETUP.md`.

### Étape 1 — Squelette du service et compose (dépend de rien)
- `doc-classifier/compose.yml` : services `classifier` (build local, `user: "33:33"` en mode `ro`, volumes `./data:/data`, `/mnt/nextcloud_disk:/data/nextcloud:ro`, `taxonomy.yaml:ro`, `mem_limit: 1g`, `cpus: 2`, `stop_grace_period: 120s`), `llm` (image épinglée par digest, GGUF `:ro`, `mem_limit: 2g`), profil `office` (`libreoffice-*-nogui`).
- `doc-classifier/Dockerfile` : `python:3.13-slim` + `poppler-utils`, `tesseract-ocr`, `tesseract-ocr-fra`, `tesseract-ocr-eng` ; dépendances Python épinglées (`pdfplumber`, `openpyxl`, `odfpy`, `httpx`) ; `USER 10000:33` ; `ENTRYPOINT ["python","-m","doc_classifier"]`.
- `doc-classifier/secrets/doc-classifier.env.example` (préfixe GGUF, seuils, chemins) — **aucun secret réel**.
- `doc-classifier/README.md` : installation, commandes, restauration.

### Étape 2 — Pas de modèle dupliqué (dépend de 1)
- `doc-classifier/compose.yml` : volume `./models:/models:ro` ; `doc-classifier/scripts/fetch-model.sh` (copie ou hardlink du blob `…/blobs/3793e1e6…` de `/var/lib/local-research-agent/.cache/huggingface/…`, **vérification sha256 `3793e1e6e2266919d6e015287221b41100175a98eddaba92e111aed3b05c93c4`** comme `scripts/fetch-llm-model.sh:14`).
- Compose prêt ⇒ `docker compose -f doc-classifier/compose.yml up -d llm` reste **manuel** à cette étape (aucun lancement dans le cadre de ce plan).

### Étape 3 — Énumération et exclusions (dépend de 1)
- `doc-classifier/doc_classifier/scan.py` : `iter_files(roots, extensions)` avec exclusions codées (`files_versions`, `files_trashbin`, `appdata_*`, `cache`, `uploads`, `eurooffice`, `avatars`, `files_external`, `*.log`), `os.scandir` (pas `os.walk` récursif coûteux), filtres `--max-size`, `--since`.
- Curseur persistant par racine dans `settings` (dernier `mtime_ns` traité) pour ne jamais re-parcourir tout le HDD.
- **Validation** : `pytest tests/test_scan.py` avec une arborescence factice reproduisant un utilisateur Nextcloud.

### Étape 4 — Couche SQLite (dépend de 1)
- `doc-classifier/doc_classifier/store.py` : DDL §6.2, `PRAGMA WAL/NORMAL/busy_timeout`, helpers `upsert_document`, `save_text`, `save_classification`, `fingerprint_unchanged`, `reuse_classification(content_hash)`, `begin_run/finish_run`.
- **Validation** : `tests/test_store.py` (idempotence, reprise, `busy_timeout`, `FTS5` recherche `eleve` → `élève`).

### Étape 5 — Méta-moteur d'extraction (dépend de 3, 4)
- `doc_classifier/extract/__init__.py` : `extract(path) -> Extraction(text, source, ocr_used, pages_read)` + table de dispatch par extension.
- `extract/pdf.py` (`pdftotext -layout`, seuil de repli, `ocrmypdf --skip-text` 3 pages), `extract/office.py` (OOXML/ODF en `zipfile`+XML, feuilles multiples), `extract/images.py` (Tesseract, filtre scan §6.3), `extract/office_soffice.py` (optionnel, `UserInstallation` par worker, `-1` pour toutes les feuilles).
- Tous les sous-processus : `subprocess.run(..., timeout=…)`, `nice`/`ionice`, `stderr` capturé et **tronqué** dans `documents.error` (jamais de contenu).
- **Validation** : `tests/test_extract_*.py` avec 1 fixture par famille (PDF texte, PDF scanné 1 page, DOCX, ODT, XLSX 2 feuilles, ODS, JPG scan, JPG photo) — fixtures **synthétiques** (aucun document personnel dans le dépôt).

### Étape 6 — Taxonomie et schéma JSON (dépend de 1)
- `doc-classifier/taxonomy.yaml` (§6.5) + `doc_classifier/taxonomy.py` (chargement, génération de l'enum JSON Schema, `taxonomy_version`).
- `doc_classifier/schema.py` : schéma `doc_classification`, validation stricte, prompt versionné (`PROMPT_VERSION = 1`).
- **Validation** : `tests/test_schema.py` (rejet d'une catégorie hors enum, `summary` trop long, `tags` vides).

### Étape 7 — Client LLM et boucle de classification (dépend de 2, 5, 6)
- `doc_classifier/llm.py` : `POST /v1/chat/completions`, préfixe stable, budget 2 500 + 500 car., `max_tokens 320`, `response_format` json_schema, retry borné (2), `timeout 180 s`, mesure `prompt_tokens`/`completion_tokens`/`duration_ms`.
- `doc_classifier/pipeline.py` : orchestration scan → extraction → LLM → store, une transaction par document, budget `--until`, `SIGTERM` propre.
- **Validation** : `tests/test_llm.py` avec un **faux serveur HTTP** (fixture `http.server` local, réponse JSON valide/invalide) ; aucun appel LLM réel en test unitaire.

### Étape 8 — CLI et modes (dépend de 7)
- `doc_classifier/__main__.py` : sous-commandes `run`, `run --backfill --priority=text|scans`, `import-nextcloud-fts`, `report`, `stats`, `bench`, `--dry-run`.
- **Validation** : `--dry-run` sur `/data/nextcloud` monté en lecture seule ⇒ sortie du plan d'action sans écriture.

### Étape 9 — Export optionnel depuis l'index Nextcloud (dépend de 8)
- `doc-classifier/scripts/export-nextcloud-fts.sh` : `docker exec nextcloud-db sh -c 'mariadb -unextcloud -p"$MYSQL_PASSWORD" nextcloud -e "SELECT document_id, modified, extraction_cause, content FROM oc_fts_sql_documents"'` → JSONL, **exécuté manuellement** (jamais dans le compose : pas d'accès Docker depuis le conteneur).
- `import-nextcloud-fts` : n'accepte une entrée que si `length(content) >= 400` et `extraction_cause IS NULL`, et **ne fait pas** foi pour les images/PDF sans couche texte.
- **Validation** : comptage avant/après sur un échantillon de 20 lignes ; cohérence `document_id` ↔ chemin via `oc_filecache`.

### Étape 10 — Planification systemd (dépend de 8)
- `doc-classifier/systemd/doc-classifier.service` (`Type=oneshot`, `ExecStart=/usr/bin/docker compose -f /home/anthony/docker/doc-classifier/compose.yml run --rm classifier run --until 05:30`, `Nice=19`, `IOSchedulingClass=idle`, `TimeoutStartSec=infinity`, `User=root`) et `doc-classifier.timer` (`OnCalendar=*-*-* 00:30:00`, `Persistent=true`, `AccuracySec=1min`, `RandomizedDelaySec=300`).
- Note d'exploitation : `dpkg-db-backup` 00:00, `logrotate` ~00:26, `fstrim` lundi 00:48, `apt-daily` ~02:03 ⇒ le créneau 00:30 est volontaire (évite 00:00 et 00:26) mais chevauchera `fstrim`/`apt-daily` ; `Nice`/`ionice` les rendent non bloquants.

### Étape 11 — Tests, lint, CI (dépend de 3–10)
- `doc-classifier/tests/` (pytest) + `doc-classifier/pyproject.toml` (ruff + pytest) ; squelette de job GitHub Actions **optionnel** (le dépôt réserve les suites complètes à la CI : `AGENTS.md`).
- Commande locale ciblée : `docker compose -f doc-classifier/compose.yml run --rm classifier python -m pytest tests/test_scan.py tests/test_store.py`.

### Étape 12 — Documentation (dépend de 11)
- `docs/ARCHITECTURE.md` : compléter le tableau des services `.59` (`:59-66`) avec `doc-classifier` (+ la pile LLM déjà absente : middleware `:8090`, SearXNG `:8888`, shopping `:8092`, `local-research-llm` `:8081`).
- `docs/LOCAL_SETUP.md` : section « Classifieur documentaire nocturne » (déploiement, `systemctl start doc-classifier.timer`, commandes de diagnostic, restauration SQLite).
- `AGENTS.md` : une ligne dans la liste des services de `.59`.

### Étape 13 — Déploiement sur `.59` (dépend de 12 ; **hors périmètre de ce plan**, action utilisateur)
- `rsync`/`git pull` vers `~/docker/doc-classifier`, `docker compose build`, `scripts/fetch-model.sh`, copie `systemd/*` dans `/etc/systemd/system/`, `systemctl daemon-reload && systemctl enable --now doc-classifier.timer`.
- Prérequis : accord explicite (installation de paquets dans l'image, nouveau conteneur, nouveau timer root).

### Étape 14 — Calibration avant backfill (dépend de 13)
- `classifier bench --n 10` (mesure tok/s, s/document), `classifier run --limit 200 --dry-run` pour valider le filtre scan, puis revue manuelle d'un **golden set de 200 documents** (catégorie attendue vs produite) avant de lancer les ~1 220 documents.

---

## 8. Critères d'acceptation et plan de validation

### 8.1 Fonctionnels

1. `run --dry-run` sur `/data/nextcloud` monte **exactement** les extensions déclarées, exclut `files_versions`/`files_trashbin`/`appdata_*`, et n'écrit rien.
2. Pour les 6 familles cibles, un fixture de chaque type produit un texte non vide et le `text_source` attendu (`pdftotext`, `ocrmypdf`, `ooxml`, `odf`, `tesseract`, `soffice`).
3. Une deuxième exécution consécutive **sans modification** ⇒ `seen > 0`, `classified = 0`, `llm_calls = 0` (idempotence).
4. Un `touch` sur un fichier ⇒ re-extraction, **réutilisation** de la classification si `content_hash` inchangé.
5. Deux chemins différents avec le même `content_hash` ⇒ **un seul** appel LLM.
6. Toute classification stockée valide le schéma (catégorie dans l'enum, `summary` ≤ 240 car., 3–8 tags) — contrôlé par `pytest` et par une requête SQL de vérification.
7. `SIGTERM` pendant un run ⇒ `runs.interrupted = 1`, transaction courante commitée, aucun document en `classifying` orphelin.
8. `classifier report` produit un CSV avec une ligne par document classifié et un `proposed_folder` non vide.

### 8.2 Non-régression / préservation

9. Aucun fichier de `/mnt/nextcloud_disk` n'est modifié, renommé ou déplacé (montage `:ro` ; vérifier `find -newer` impossible côté service ⇒ contrôle par montage lecture seule dans le compose).
10. Les services existants de `.59` restent sains : après un run, `curl 127.0.0.1:8081/health`, `curl 127.0.0.1:8888/`, `curl 127.0.0.1:8090/health` (avec token) répondent ; Nextcloud `status.php` = `installed: true`.
11. Aucune régression sur l'index Nextcloud : `oc_fulltextsearch_ticks` continue de progresser (lecture seule de notre côté).
12. `docker stats` du run : RSS `classifier` ≤ 1 Go, RSS `llm` ≤ 2 Go ; pas de montée de zram au-delà du niveau constaté (4,2 Go).

### 8.3 Cas limites

13. Fichier illisible (droits), PDF chiffré, PDF corrompu, DOCX sans `document.xml`, XLSX vide, image sans texte, fichier > `--max-size` ⇒ `status` explicite (`error`/`skipped` + `skip_reason`) et **run non interrompu**.
14. Nom de fichier avec accents/espaces/apostrophes et chemin > 255 car. ⇒ stockage correct (test unitaire dédié).
15. Fichier supprimé entre le scan et l'extraction ⇒ `FileNotFoundError` géré, pas de crash.
16. LLM indisponible (conteneur `llm` arrêté) ⇒ backoff, `documents.status` inchangé (`pending`), run terminé proprement avec compteur d'erreurs.
17. Réponse LLM non conforme (JSON invalide, catégorie hors enum) ⇒ 1 retentat puis `error`, aucun `content` vide accepté (**test de non-régression du piège `--reasoning auto`**).
18. Taxonmie modifiée (`taxonomy_version` +1) ⇒ `--reclassify` reclasse sans ré-extraction.

### 8.4 Performance / exploitation

19. `classifier bench --n 10` mesure et journalise **tok/s prefill, tok/s génération, s/document** (aucune valeur n'est affirmée avant mesure).
20. Un run nocturne respecte `--until` (± 2 min) et n'écrit jamais au-delà.
21. Le timer rattrape une nuit manquée (test : `systemctl start doc-classifier.service` après avoir avancé l'horloge système factice ou validé `Persistent=true` par `systemd-analyze calendar`).
22. `journalctl -u doc-classifier` ne contient **aucun extrait de document** (contrôle par `grep` sur un run de test avec un marqueur unique injecté dans un fixture).

### 8.5 Sécurité / confidentialité

23. `index.sqlite3` en `0600`, propriétaire root/www-data ; le texte des documents n'est **jamais** loggé, uniquement `text_len`.
24. Aucune sortie réseau hors `127.0.0.1`/réseau compose (le LLM est local ; pas de télémétrie).
25. Le conteneur `classifier` n'a **pas** accès au socket Docker ; l'accès MariaDB n'existe que dans un script d'export manuel.
26. Le montage des données est `:ro` et le service peut tourner en `user: "33:33"` (à défaut root, comme le cron Nextcloud).

### 8.6 Tests nommés (ciblés, jamais la suite complète — `AGENTS.md` §Testing)

```bash
docker compose -f doc-classifier/compose.yml run --rm classifier python -m pytest tests/ -q
docker compose -f doc-classifier/compose.yml run --rm classifier ruff check .
docker compose -f doc-classifier/compose.yml run --rm classifier python -m doc_classifier run --dry-run --limit 50
```

---

## 9. Risques, hypothèses et questions ouvertes

### 9.1 Risques (classés)

| # | Risque | Impact | Mitigation |
|---|---|---|---|
| R1 | **Débit LLM réel inconnu** sur i5-8350U AVX2/`powersave` (hypothèse 10–30 tok/s) | backfill 7–13 h → 2–4 nuits, ou plus | `bench` avant backfill ; budget d'entrée 2 500 car. ; cache de prompt stable ; gouverneur `schedutil`/`performance` en option (à mesurer) |
| R2 | **Qualité FR non démontrée** de LFM3-1.7B (aucune éval publiée par langue) | tags/résumés inutilisables ⇒ rangement faux | golden set 200 docs annotés avant backfill ; taxonomie courte ; `confidence` stockée ; revue humaine du CSV |
| R3 | **RAM** (5,2 Go libres, zram à 4,2 Go) | OOM, dégradation d'Immich/Nextcloud | 1 doc à la fois, `mem_limit` 1 Go/2 Go, pas d'OCR en parallèle, pas de LibreOffice par défaut, poids `mmap` partagés |
| R4 | **Nouveau llama-server non épinglé** par digest | mise à jour silencieuse cassant le flag `--reasoning` | épingler `@sha256:` (le dépôt a déjà ce défaut sur `compose.llm.yml:17`) |
| R5 | **`content` vide** (`--reasoning auto`) | classifications vides | instance dédiée `--reasoning off` + test 17 en garde-fou |
| R6 | I/O HDD + `*/10 occ preview:pre-generate` | run lent, contention | `ionice -c3`, `nice 19`, incrémental, curseur, `--until` |
| R7 | Doublons massifs (Anthony/Audrey/`Partagé avec ouch`, `files_versions` 26 Go) | coût LLM ×N | exclusion `files_versions`/`files_trashbin` + dédup `content_hash` |
| R8 | OCR : **`fra` absent partout aujourd'hui** | OCR français dégradé silencieusement | `tesseract-ocr-fra` dans l'image + test 2 |
| R9 | Licence **LFM Open v1.0** (commercial si revenu < 10 M$), **pyMuPDF AGPL** écarté, poppler GPL-2 en sous-processus | conformité | ne pas utiliser PyMuPDF ; usage personnel ⇒ OK |
| R10 | Données personnelles (santé, finances) dans un index SQLite et dans les prompts | fuite/confidentialité | 0600, montage `:ro`, aucun log de contenu, LLM 100 % local, pas de télémétrie |
| R11 | Nextcloud écrit pendant notre lecture (fichier partiel `.part`/upload) | extraction vide | ignorer `.part`, `.~lock.*`, fichiers modifiés < 60 s |
| R12 | Le montage `/mnt/nextcloud_disk` est **autofs** | run échoue si non monté | pré-test dans l'unité systemd (`ExecStartPre=/usr/bin/test -d /mnt/nextcloud_disk/files`) |

### 9.2 Hypothèses explicites

- H1 : le GGUF `LFM3-1.7B-Q4_K_M` reste le modèle de référence (aucune vision ⇒ **pas d'OCR par le LLM**, confirmé par `/v1/models`).
- H2 : le périmètre de documents est celui constaté (≈ 1 220 documents texte, quelques centaines de scans) ; les 42 800 images ne seront pas OCR-isées en masse.
- H3 : le service peut tourner en **root** (comme le cron Nextcloud) à défaut d'appropriation des données par `www-data`.
- H4 : un second processus llama-server sur le même GGUF est acceptable en RAM grâce au `mmap` partagé (à confirmer par `docker stats`).
- H5 : la taxonomie seedée depuis l'arborescence est un point de départ acceptable (révisable, versionnée).

### 9.3 Questions ouvertes (bloquantes pour l'implémentation)

- **Q1 — Périmètre exact des dossiers** : le plan prend `files/{Anthony,Audrey}` (liste configurable). Faut-il inclure `Partagé avec ouch` séparément, `eurooffice/`, les `files_external` ? (impact : volume et taxonomie).
- **Q2 — Images** : traiter **tous** les scans candidats détectés par filtre heuristique, ou seulement un dossier/tag désigné (« Scans », « Documents ») ? (impact : durée du one-shot).
- **Q3 — Restitution** : v1 = CSV + SQLite sur `.59`, ou faut-il dès v1 une page Symfony dans le dashboard (serveur public) qui lit l'index ? (impact : conception d'API/NFS, hors périmètre actuel).
- **Q4 — Rangement** : le service doit-il à terme **déplacer** des fichiers (via l'API Nextcloud, jamais le FS brut) ou seulement proposer un CSV validé manuellement ? (le plan v1 ne déplace rien).

---

## 10. Décomposition de la confiance

| Composante | Points | Justification |
|---|---|---|
| Compréhension du code et de l'infra (0–40) | **36** | 5 investigations croisées : dépôt cartographié (conventions, workers, middleware), `.59` inventorié (arborescence, droits, extensions par `find` **et** `oc_filecache`, unités systemd, endpoints testés, cron/timers), index Nextcloud audité en SQL (couverture, DDL, `hash` NULL). Déductions : distribution des scans parmi 42 800 images non échantillonnée ; la sémantique exacte de `hash` reste `NULL` par construction, donc non testable |
| Vérification externe (0–30) | **24** | Sources primaires datées pour LibreOffice, llama.cpp (README **et** `--help` du binaire du serveur), SQLite FTS5/WAL, systemd/cron, carte LFM3, licences. Déductions : **débit LFM3 sur ce CPU** (analogie 1,5 B Q4), **qualité FR** (aucune éval par langue), comparatif OCR 2026 (un seul corpus, page FR invalide) |
| Cohérence conception / validation (0–20) | **16** | 4 options comparées (extraction, voie LLM, planification, stockage), 12 risques avec mitigation, 26 critères d'acceptation dont idempotence, reprise `SIGTERM`, garde-fou « content vide », confidentialité. Déduction : le rendu de fidélité des tableaux XLSX/ODS sans LibreOffice n'est pas validé sur des cas réels |
| Incertitude résiduelle (0–10) | **5** | Résolus : arborescence, droits, couverture de l'index existant, piège `--reasoning`, absence d'OCR et de binaires. Non résolus : perf LLM mesurée, qualité FR, volume réel de scans, choix de périmètre (Q1–Q4) |
| **Total** | **81 / 100** | **Good** |

---

## 11. Persistance et passation

- Plan enregistré : **`.vibe/plans/20261209-112135-classification-documents-nocturne.md`** (`/home/anthony/Workspace/dashboard/.vibe/plans/20261209-112135-classification-documents-nocturne.md`), répertoire `.vibe/plans/` créé à cet effet.
- **Aucun fichier d'implémentation n'a été créé ou modifié** ; aucun conteneur lancé, aucun paquet installé, aucune base ni fichier de `.59` touché (lectures `SELECT` uniquement ; le validateur a créé puis supprimé un unique fichier temporaire `/tmp/extr.txt` sur `.59` pour contourner les droits de lecture).
- **L'implémentation n'a pas commencé.** Ce document est un plan à valider.
- Pour reprendre : demander à l'agent suivant de **lire d'abord** `.vibe/plans/20261209-112135-classification-documents-nocturne.md`, puis d'exécuter les étapes 1→12 (étapes 13–14 = déploiement et calibration, nécessitant l'accord explicite de l'opérateur).
- Révision : toute évolution de ce plan doit **ajouter** une section `## Revision` datée, sans supprimer le contenu ci-dessus.

---

## Revision — 2026-12-09 11:45 +01:00

**Décision utilisateur : une seule instance LFM3 + verrou de génération partagé** (pas d'instance dédiée sur `:8082`).

### Preuves vérifiées après la première rédaction

- `/opt/local-research-agent/app/middleware.py:288-294` : `chat_completions()` retire le champ `level`, fusionne les paramètres du profil (`llm_config.profile_payload_params(level)`) puis **transmet le reste du payload tel quel** à llama-server ⇒ `response_format` (JSON Schema) **est bien forwardé**.
- `/var/lib/local-research-agent/llm-config.json` : profils `fast` (`max_tokens 1024`, `temperature 0.15`, `top_p 0.9`, **`reasoning_effort: "none"`**), `fast_low`, `standard` également à `none` ; `deep`/`research` à `high`, `office` à `medium`. Serveur : `ctx 32768`, `threads 4`, `threads_batch 4`, `parallel 1`, `reasoning auto`, `reasoning_budget 600`.
- Conséquence : le piège « `content` vide » se règle par le **profil** (`level: "fast"`), pas par un second processus ni par un redémarrage du service.

### Changements apportés au plan ci-dessus

1. **§5.2 / §6.1** — voie d'appel retenue : **middleware `http://127.0.0.1:8090`**. Le service `llm` disparaît du compose ; `classifier` tourne en `network_mode: host` (convention `ha-collector`/`solar-collector` sur cette machine) pour joindre le loopback.
2. **§6.4** — contrat ajusté : `POST /v1/chat/completions` avec `Authorization: Bearer $MIDDLEWARE_TOKEN` (lu dans `/etc/local-research-middleware.env`, recopié dans `secrets/doc-classifier.env`, jamais commité), `level: "fast"`, `response_format` json_schema, `max_tokens 320`, budget d'entrée 2 500 + 500 caractères.
3. **Politesse vis-à-vis du verrou partagé** : `GET /health` avant chaque lot ; `HTTP 409` (génération en cours) ⇒ backoff exponentiel 5→30 s et remise du document en fin de file **sans consommer d'essai** ; `HTTP 503` (llama-server indisponible) ⇒ arrêt propre du run (`interrupted`, reprise la nuit suivante) ; `HTTP 502` ⇒ 1 retentat puis `status='error'`.
4. **Étape 2** du §7 devient « client middleware + token » : plus de copie de GGUF, plus d'image llama.cpp à épingler ⇒ **risque R4 supprimé**.
5. **Risques** : R3 (RAM) amélioré — aucun processus LLM supplémentaire ; R5 reformulé en « contention avec le chat pour l'unique slot » ; **R13 ajouté** : une génération interactive prolongée peut immobiliser le run ⇒ `--until 05:30`, reprise idempotente, priorité aux heures creuses, budget de tokens réduit.
6. **Critères** : #16 adapté (`503` = arrêt propre du run, `pending` conservé) ; #17 conservé (aucun `content` vide accepté — garde-fou du piège `--reasoning`) ; **#27 ajouté** : un `409` n'écrit rien en base, n'incrémente pas `attempts` et n'interrompt pas le run.
7. **Question ouverte ajoutée (Q5)** : ajouter un profil `classify` dédié à `llm-config.json` (via `PUT /admin/config`, modifie un service partagé de production) ou **réutiliser `fast` tel quel** ? Défaut recommandé : réutiliser `fast`.

### Confiance après révision

Cohérence conception/validation : 16 → **17/20** (l'option retenue est celle de l'opérateur et elle est mieux étayée par le code du middleware). **Total : 82/100 — Good.** Les inconnues restantes sont inchangées : débit réel, qualité FR, volume de scans, périmètre (Q1–Q4) et profil (Q5).

---

## Revision 2 — 2026-12-09 11:52 +01:00

### Réponses de l'opérateur (Q1–Q5), intégrées

| Question | Réponse retenue |
|---|---|
| Q1 périmètre | **Uniquement** `files/Anthony` et `files/Audrey`. Ce sont des **racines** : le service doit permettre de **définir à l'intérieur les dossiers réellement traités** (liste d'inclusion + exclusions), modifiable sans redéploiement. |
| Q2 images | **Réglé par le choix des dossiers** : les images ne sont candidates que dans les dossiers inclus ; pas de filtre heuristique imposé (il reste disponible en option). |
| Q3 restitution | **Data seulement** (SQLite + CSV local sur `.59`). Pas d'UI, pas d'API, pas de partage inter-serveurs en v1. |
| Q4 rangement | **Propositions uniquement**. Le déplacement se fera plus tard **par l'API Nextcloud** (jamais par le FS, pour ne pas désynchroniser `oc_filecache`) → colonne `proposed_folder` + rapport CSV conservés, aucun `move` implémenté. |
| Q5 profil | **Profil dédié souhaité.** Le run documentaire est **moins prioritaire** qu'une conversation : si quelqu'un écrit entre 0h et 6h, la conversation **prend le dessus**, le run attend. |

### Preuve mesurée : LFM3 fonctionne sans raisonnement (test réel, 2026-12-09 11:51)

`POST http://127.0.0.1:8090/v1/chat/completions` avec `level: "fast"` + `response_format: json_schema` (schéma à 2 champs, enum fermé) :

```
finish: stop
content: '{\n  "categorie": "facture",\n  "resume": "EDF (Électricité de France) facture, montant 87 euros, date d\'échéance 12/01/2027."\n}'
reasoning_len: 0
usage: {completion_tokens: 47, prompt_tokens: 51}
timings: {prompt_per_second: 67.4, predicted_per_second: 14.4}
```

Conclusions opposables :
1. **Oui, le modèle s'en sort sans raisonnement** : JSON valide, catégorie dans l'enum, résumé en français correct, `reasoning_content` **vide** ⇒ le piège « `content` vide » est neutralisé par le profil, sans second processus.
2. **Débit réel sur `.59`** : **≈ 67 tok/s en prefill** (mesuré à n=50) et **≈ 14,4 tok/s en génération**. Un document = ~700 tok de prefill (10 s) + ~120 tok de génération (8 s) ⇒ **≈ 20 s/document** ⇒ **≈ 7 h pour 1 220 documents** (1 à 2 nuits). Le risque R1 est donc **mesuré**, plus supposé.
3. `GET /health` **exige aussi** `Authorization: Bearer` (retour observé sans jeton : `{"detail":"Non autorisé."}`).

### Contrainte découverte sur le « profil dédié »

- `llm_config.py:42` : `PROFILE_NAMES = ("fast","fast_low","standard","deep","research","assistant","office")` — **liste fermée**.
- `llm_config.py:146-148` : `normalize_profiles` **rejette** tout profil inconnu (`ConfigError: Profil inconnu`).
- `middleware.py:288-294` : `payload.update(params)` ⇒ les paramètres du profil **écrasent** ceux envoyés par le client (`max_tokens`, `temperature`, `top_p`, `reasoning_effort`).
- En-tête du module : un changement de `profiles` est **à effet immédiat** ; seul un changement de la section `server` exige un redémarrage de llama-server.

Conséquence : un profil `classify` n'est pas une simple entrée JSON, c'est **un patch du code du middleware de production** (`/opt/local-research-agent/app/llm_config.py`, hors de ce dépôt, source sauvegardée dans `~/Nextcloud/Logiciels/local-research-agent`) :

```python
PROFILE_NAMES = (..., "classify")
DEFAULT_PROFILES["classify"] = {
    "max_tokens": 400, "temperature": 0.1, "top_p": 0.9,
    "reasoning_effort": "none", "top_k": 50, "repeat_penalty": 1.1, "extra": {},
}
```
puis `systemctl restart research-middleware` (**pas** de redémarrage de llama-server ; interruption du chat de quelques secondes).

**Miroir obligatoire dans ce dépôt** : `symfony/src/Controller/ChatAdminController.php` `DEFAULT_PROFILES` (`:36-44`) doit aussi connaître `classify`, sinon la page d'admin `/ornithorynque/chat-ia` réinitialise le profil à chaque enregistrement (le middleware itère sur `PROFILE_NAMES` et retombe sur le défaut).

**Repli immédiat, déjà prouvé** : `level: "fast"` (reasoning `none`, `max_tokens` 1024 plafond, `temperature` 0.15) fonctionne dès aujourd'hui — le service peut démarrer sans toucher à la prod, puis basculer sur `classify` quand le patch est appliqué.

### Changements apportés

1. **§6.1/§6.4** — `classifier` appelle `http://127.0.0.1:8090` en `network_mode: host`, `Bearer $MIDDLEWARE_TOKEN`, `level: "classify"` (repli `fast`), `response_format` json_schema, budget 2 500 + 500 caractères. Le `max_tokens` effectif vient du profil (le client ne peut pas l'écraser).
2. **Configuration du périmètre** — nouveau fichier `doc-classifier/paths.yaml` (versionné) :
   ```yaml
   roots:
     - /data/nextcloud/files/Anthony/files
     - /data/nextcloud/files/Audrey/files
   include:            # vide = tout ; sinon préfixes relatifs à chaque racine
     - "Documents/**"
     - "Partagé avec ouch/**"
   exclude:
     - "**/Photos/**"
     - "**/files_versions/**"   # ceinture et bretelles
     - "**/files_trashbin/**"
   scan_extensions: [jpg, jpeg, png, tif, tiff, heic]
   ```
   + commande **`classifier list-scope`** qui affiche l'ensemble résolu (chemins inclus, compteurs par extension, volume) **sans rien extraire** : c'est l'outil de réglage demandé en Q1. Surcharges CLI `--include`/`--exclude`/`--root`.
3. **Priorité / politesse** — le run cède le pas à la conversation :
   - `GET /health` (avec Bearer) avant chaque document ; si `busy` ⇒ pause (5 s, backoff jusqu'à 30 s) ;
   - `409` ⇒ backoff sans consommer d'essai, document remis en file ;
   - `503` ⇒ arrêt propre du run, `pending` conservé ;
   - un document mobilise le slot **≈ 20 s** au maximum (mesuré) ; c'est la seule gêne possible pour une conversation, et elle est bornée ;
   - `--yield-after N` (pause de 2 s tous les N documents) pour laisser respirer la machine.
4. **Estimation révisée** : ~20 s/document ⇒ 1 220 documents ≈ **7 h** ⇒ **1 à 2 nuits** (l'ancienne fourchette 7–13 h est resserrée par la mesure).
5. **§7 étape 2** devient : client middleware + `paths.yaml` + `list-scope` (plus de GGUF, plus d'image llama.cpp). **Nouvelle étape** : appliquer le profil `classify` (patch middleware + miroir Symfony) — action sur un service de prod, réalisée au déploiement avec l'accord de l'opérateur.
6. **Risques** : R1 (débit) **levé** (mesuré) ; R3 (RAM) **levé** (aucun processus LLM ajouté) ; R4 supprimé ; R5 remplacé par « attente du verrou » ; R13 conservé (une conversation peut retarder le run, jamais l'inverse) ; **R14 ajouté** : tout enregistrement via `/ornithorynque/chat-ia` sans miroir Symfony réinitialise le profil `classify`.
7. **Critères** : #28 un `busy` détecté précède **toute** requête LLM (aucun 409 en rafale) ; #29 `list-scope` reflète exactement `paths.yaml` ; #30 le JSON retourné contient un `content` non vide et un `reasoning_content` vide pour 100 % des appels (garde-fou du profil).

### Confiance après révision 2

Codebase/infra **36/40** · externe **24/30** · cohérence conception/validation **18/20** · incertitude résiduelle **7/10** (débit et comportement sans raisonnement désormais mesurés ; restent la **qualité FR** — golden set à faire — et le **volume réel de scans** dans les dossiers inclus). **Total : 85/100 — Good.**

---

## Revision 3 — 2026-12-09 11:58 +01:00

**Nouvelle contrainte opérateur : les sources (middleware compris) doivent vivre aussi dans `~/Nextcloud/Logiciels` sur le PC courant, pour être sauvegardées.**

### Constat de la convention existante (vérifié sur ce PC)

- `~/Nextcloud/Logiciels/local-research-agent/` contient les sources du middleware sous forme **plate, non versionnée** (`git rev-parse` → « pas un dépôt git ») : `app.py`, `middleware.py`, `llm_config.py`, `llm_supervisor.py`, `extractor.py`, `benchmark.py`, `patch.py`, `install.sh`, les unités `local-research-{agent,llm}.service`, `research-middleware.service`, `research-tunnel.service`, `local-research-middleware.env.example`, `*.conf` d'override.
- `install.sh` (50 premières lignes lues) est un installeur **idempotent exécuté avec `sudo` sur la machine cible** : il vérifie Debian 13, installe les dépendances apt, Docker, puis déploie dans `/opt/local-research-agent` avec l'état dans `/var/lib/local-research-agent` et l'environnement dans `/etc/local-research-agent.env`.
- Ce dossier est donc le **support de sauvegarde** (synchronisé vers le Nextcloud hébergé sur `.59`), pas la source de vérité de développement.

### Décision

| Rôle | Emplacement | Statut |
|---|---|---|
| **Source de vérité** | `dashboard/doc-classifier/` (git, revu, testé en CI) | canonique |
| **Copie sauvegardée** | `~/Nextcloud/Logiciels/doc-classifier/` sur le PC | miroir strict, rafraîchi par script |
| **Déploiement** | `anthony@192.168.1.59:~/docker/doc-classifier` puis `sudo bash install.sh` sur `.59` | comme `local-research-agent` |
| **Middleware patché** | `~/Nextcloud/Logiciels/local-research-agent/llm_config.py` (patch `classify`) **et** miroir `symfony/src/Controller/ChatAdminController.php:36-44` | les deux mis à jour |

### Contenu du miroir Nextcloud (identique au dépôt, sans données)

```
~/Nextcloud/Logiciels/doc-classifier/
├── install.sh                  # idempotent, sudo sur .59 : build, /data, unités, timer, token
├── compose.yml
├── Dockerfile
├── paths.yaml                  # périmètre (racines + include/exclude)
├── taxonomy.yaml
├── doc_classifier/*.py
├── systemd/doc-classifier.service
├── systemd/doc-classifier.timer
├── scripts/*.sh
├── tests/
├── README.md
└── secrets/doc-classifier.env.example   # exemple SEULEMENT
```

**Interdits dans le miroir Nextcloud** (le dossier est répliqué sur le serveur Nextcloud et sur tout appareil synchronisé) : `secrets/*.env` réels (dont `MIDDLEWARE_TOKEN`), `data/` (l'index SQLite contient le texte des documents personnels), `.venv/`, `__pycache__/`, `*.sqlite3`. Le `.gitignore` du dépôt doit exclure `doc-classifier/data/` et `doc-classifier/secrets/*.env`.

### Changements apportés

1. **Nouveau script** `scripts/sync-doc-classifier.sh` (dépôt, miroir de commande documenté dans le README) :
   ```bash
   rsync -a --delete \
     --exclude 'data/' --exclude 'secrets/*.env' --exclude '__pycache__/' \
     --exclude '.venv/' --exclude '.pytest_cache/' --exclude '*.sqlite3' \
     doc-classifier/ ~/Nextcloud/Logiciels/doc-classifier/
   ```
   Affichage du résumé (`rsync --dry-run` par défaut, `--apply` pour écrire) pour éviter toute suppression accidentelle.
2. **`doc-classifier/install.sh`** (nouveau, modèle `local-research-agent/install.sh`) : `set -Eeuo pipefail`, garde `EUID=0`, `docker compose build`, création de `./data` en `0700` root, copie du `MIDDLEWARE_TOKEN` depuis `/etc/local-research-middleware.env` **sans l'afficher** (échec explicite s'il est absent), `systemctl daemon-reload`, `enable --now doc-classifier.timer`, vérifications finales (`docker compose config --quiet`, `systemctl list-timers doc-classifier`), **aucun** `apt install` sur l'hôte (tout est dans l'image).
3. **§7 étape 1** : le squelette intègre `paths.yaml`, `.gitignore` et `install.sh`. **Étape 12** (documentation) ajoute la procédure « dépôt → miroir Nextcloud → `.59` ». **Étape 13** (déploiement) se fait depuis le miroir Nextcloud, pas depuis le dépôt.
4. **Patch `classify`** : la modification de `PROFILE_NAMES`/`DEFAULT_PROFILES` est appliquée **dans `~/Nextcloud/Logiciels/local-research-agent/llm_config.py`** (source sauvegardée) puis déployée par l'`install.sh` existant du middleware ; le miroir Symfony reste dans le dépôt. Les deux emplacements sont dans la même tâche, jamais l'un sans l'autre.
5. **Critères ajoutés** : #31 `scripts/sync-doc-classifier.sh --dry-run` ne propose que des fichiers de code (aucun `.env` réel, aucun `.sqlite3`) ; #32 le miroir Nextcloud ne contient **aucun** secret (contrôle `grep -r MIDDLEWARE_TOKEN` → seul `*.env.example` avec valeur factice) ; #33 `install.sh` relancé deux fois de suite réussit (idempotence) et `doc-classifier.timer` reste `enabled`.
6. **Risque ajouté — R15** : divergence durable entre le dépôt et le miroir (le miroir n'est pas versionné) ⇒ mitigation : `install.sh` refuse de déployer si `README.md` contient un `build_sha` différent du `git rev-parse --short HEAD` du dépôt, et le script de sync est la seule voie d'écriture du miroir.

### Confiance après révision 3

Cohérence conception/validation : 18 → **19/20** (convention de sauvegarde et de déploiement désormais alignée sur celle du middleware existant, avec garde-fous secrets). **Total : 86/100 — Good.**

---

## Revision 4 — 2026-12-09 12:04 +01:00

**Autorisation opérateur : le patch du profil `classify` dans le middleware de production est autorisé, à appliquer « le moment venu » c'est-à-dire au déploiement (étape 13), pas pendant la phase de développement.** Aucune action n'est réalisée dans le cadre de ce plan.

### 4.1 Emplacement du patch (source sauvegardée, pas le dépôt)

`~/Nextcloud/Logiciels/local-research-agent/llm_config.py` sur le PC (source de vérité du middleware, cf. révision 3) :

```python
# ligne 42 — avant
PROFILE_NAMES = ("fast", "fast_low", "standard", "deep", "research", "assistant", "office")

# ligne 42 — après
PROFILE_NAMES = ("fast", "fast_low", "standard", "deep", "research", "assistant", "office", "classify")

# après DEFAULT_PROFILES (bloc défini lignes 44-85) — ajout
# Classification documentaire nocturne : sortie JSON courte, sans raisonnement
# (cf. ChatMemoryService côté dashboard : reasoning_effort "none" évite le
# content vide observé avec LFM3 quand le raisonnement est actif).
DEFAULT_PROFILES["classify"] = {
    "max_tokens": 400, "temperature": 0.1, "top_p": 0.9,
    "reasoning_effort": "none", "top_k": 50, "repeat_penalty": 1.1, "extra": {},
}
```

### 4.2 Procédure de déploiement (à l'étape 13, avec accord)

1. **Sauvegarde horodatée** avant édition : `cp llm_config.py llm_config.py.bak-$(date +%Y%m%d)` dans le dossier Nextcloud (le dossier n'est pas versionné — R15).
2. Appliquer les deux ajouts ci-dessus, puis `python3 -c "import ast,sys; ast.parse(open('llm_config.py').read())"` (contrôle de syntaxe local, avant tout déploiement).
3. Déployer sur `.59` par la voie habituelle du middleware (`install.sh` du dossier, exécuté avec `sudo` sur `.59`) — ou `scp` du seul `llm_config.py` vers `/opt/local-research-agent/app/llm_config.py` si `install.sh` n'est pas réexécutable sans effet de bord.
4. `sudo systemctl restart research-middleware` — **seul** le middleware redémarre ; `local-research-llm.service` (llama-server) **n'est pas** redémarré : la modification ne touche pas la section `server` de la configuration (en-tête du module : effet immédiat pour `profiles`, redémarrage requis uniquement pour `server`).
5. **Miroir Symfony** (dépôt, `symfony/src/Controller/ChatAdminController.php:36-44`) : ajouter `classify` à `DEFAULT_PROFILES` avec les mêmes valeurs, puis déploiement prod du dashboard par `scripts/deploy-prod.sh` (procédure existante, secrets GPG — action séparée, elle aussi soumise à accord).

### 4.3 Vérifications (lecture seule) et retour arrière

| Contrôle | Commande | Attendu |
|---|---|---|
| Profil visible | `curl -s -H "Authorization: Bearer $TOK" http://127.0.0.1:8090/admin/config` | `profiles.classify` présent avec `max_tokens 400`, `reasoning_effort "none"` |
| Fonctionnement | `POST /v1/chat/completions` avec `level: "classify"` + `response_format` json_schema | `content` non vide conforme au schéma, `reasoning_content` vide |
| Non-régression des profils existants | `POST` avec `level: "standard"` | réponse normale, aucun changement de comportement |
| Pas d'impact LLM | `systemctl show local-research-llm -p ActiveEnterTimestamp` | **inchangé** (pas de redémarrage de llama-server) |
| Page d'admin | `GET /ornithorynque/chat-ia` (après déploiement Symfony) | `classify` listé ; un enregistrement ne le supprime pas |

**Retour arrière** : restaurer `llm_config.py.bak-<date>` puis `systemctl restart research-middleware` (10 s d'interruption du chat). Le service `doc-classifier` retombe automatiquement sur `level: "fast"` si `level: "classify"` renvoie `400 {"detail":"Niveau inconnu"}` — comportement prévu par le client (`HTTP 400` ⇒ bascule une fois sur `fast`, mémorisée dans `settings`, log d'avertissement).

### 4.4 Précision utile (robustesse de l'ordre de déploiement)

`normalize_profiles` (`llm_config.py:138-170`) **itère sur `PROFILE_NAMES`** et, pour un nom absent de la requête, retombe sur `DEFAULT_PROFILES[name]`. Un enregistrement depuis la page d'admin du dashboard avant que le miroir Symfony ne soit déployé **réinitialise donc `classify` aux valeurs par défaut** — qui sont précisément les nôtres. Le patch est donc sûr même si le middleware est déployé avant le dashboard ; le miroir Symfony sert seulement à afficher et faire transiter le profil dans l'UI.

### 4.5 Critères d'acceptation ajoutés

- #34 : après patch, `GET /admin/config` expose `classify` et un appel `level: "classify"` retourne un JSON conforme avec `reasoning_content` vide.
- #35 : `local-research-llm.service` n'a pas été redémarré (horodatage de démarrage inchangé) et le chat répond normalement avec `level: "standard"` juste après.
- #36 : si `classify` est supprimé (simulation par `PUT /admin/config` sans le profil), le service documentaire continue de fonctionner via le repli `fast` sans intervention.

### 4.6 État et confiance

Autorisation enregistrée ; **aucun patch appliqué à ce stade**. Confiance : cohérence conception/validation **19/20** (procédure, vérifications, retour arrière et ordre de déploiement tranchés), **total 86/100 — Good**.

---

## Revision 5 — 2026-12-09 12:20 +01:00

**Implémentation des étapes 1 à 12 réalisée.** Changement de localisation décidé par l'opérateur en cours de route : le service ne vit **pas** dans le dépôt `dashboard`.

### 5.1 Emplacements définitifs

| Rôle | Emplacement | État |
|---|---|---|
| Source de vérité | `~/Nextcloud/Logiciels/doc-classifier/` (dépôt git local initialisé, 2 commits) | implémenté |
| Déploiement (étape 13, à faire) | `anthony@192.168.1.59:~/docker/doc-classifier` + `sudo bash install.sh` | en attente d'accord |
| Middleware (patch `classify`) | `~/Nextcloud/Logiciels/local-research-agent/` (git initialisé, commit de référence `f24a880` avant patch) | en attente d'accord |

Le dépôt `dashboard` ne contient plus **aucun** fichier du service (`git status` propre à cet égard, `.gitignore` restauré) ; il ne garde que 8 lignes de documentation ajoutées (`AGENTS.md`, `docs/ARCHITECTURE.md`). Le script `scripts/sync-doc-classifier.sh` (miroir dépôt → Nextcloud) est supprimé : il n'a plus d'objet.

### 5.2 Ce qui a été produit (36 fichiers versionnés + README)

`compose.yml` (service `classifier` + profil `office`), `Dockerfile` (python:3.13-slim, poppler, ocrmypdf/qpdf/ghostscript, tesseract `fra+eng`), `Dockerfile.office`, `pyproject.toml`, `paths.yaml`, `taxonomy.yaml` (15 catégories, 51 sous-catégories), `install.sh`, `systemd/doc-classifier.{service,timer}`, `scripts/export-nextcloud-fts.sh`, `doc_classifier/{scope,store,scan,taxonomy,schema,llm,pipeline,__main__}.py`, `doc_classifier/extract/{__init__,pdf,office,images,office_soffice,epub}.py`, `tests/` (7 fichiers), `README.md`.

### 5.3 Écarts assumés par rapport aux étapes ci-dessus

1. **Pas de curseur `mtime` par racine** (§7 étape 3) : la reprise repose sur `documents.status` + empreinte `(size, mtime_ns)`. Un curseur `mtime` aurait fait sauter les documents restants (plus anciens) après un arrêt sur échéance. L'énumération est complète chaque nuit mais ne fait que des `stat`.
2. **Seuil `MIN_TEXT_CHARS = 120`** : un texte plus court est `skipped/empty_text` (aucun appel LLM ; un document d'une ligne n'est pas classifiable).
3. **`--skip-recent-seconds`** ajouté à `run` (en plus de la variable d'environnement) pour que `run --dry-run` reste utilisable juste après une modification de fichiers ; `list-scope` recense **toujours** sans filtre de récence (outil de réglage).
4. **`scripts/export-nextcloud-fts.sh` émet `path`** : `files/<utilisateur>/` + `oc_filecache.path` quand le stockage est `home::*` — mapping **vérifié sur `.59`** (`home::Audrey` + `files/Photos/…` → `/mnt/nextcloud_disk/files/Audrey/files/Photos/…`). `import-nextcloud-fts` résout donc le chemin sans `--path-map`.
5. **`install.sh` ne construit pas l'image** (le README documente `docker compose build` avant) et affiche la révision git au lieu d'un `.build-sha` produit par un script de synchronisation disparu.
6. **`OFFICE` reste optionnel** : `.doc/.xls/.ppt/.rtf` ⇒ `skipped/unsupported` sans le profil `office`.

### 5.4 Défauts trouvés en revue et corrigés

| Fichier | Défaut | Correction |
|---|---|---|
| `llm.py` | `[sub.slug for sub in category.subcategories]` (tuple de `str`) ⇒ `AttributeError` dans `build_prompt` | itération directe |
| `llm.py` | `response_schema()` appelé sans taxonomie ⇒ `TypeError` à chaque appel | schéma construit une fois dans `classify` et transmis à `_body`/`_post` |
| `llm.py` | `validate_payload(payload)` sans taxonomie ⇒ toute réponse valide jugée non conforme | `validate_payload(payload, taxonomy).ok` |
| `llm.py` | `401` non converti ⇒ classé `LlmInvalid` | `LlmError` (jeton invalide) |
| `scope.py` | `**/Photos/**` n'élaguait pas `2024/Photos` (comparaison de segments) | correspondance de motif sur le chemin du dossier |
| `schema.py` | `parse_payload(None)` ⇒ `AttributeError` | `ValueError` explicite |
| `extract/office.py` | `openpyxl.load_workbook(zipfile.ZipFile)` ⇒ `AttributeError` (XLSX jamais extrait) | chargement depuis le chemin |
| `extract/epub.py` | annotation `Path` sans import | import ajouté |
| `__main__.py` | `--dry-run` exigeait la taxonomie ; journal `httpx` en INFO (une ligne par requête) | chargement différé ; `httpx` en WARNING |

### 5.5 Vérifications réellement exécutées (poste de dev)

- `uv run --with pytest … python -m pytest tests -q` ⇒ **86 tests, 85 passés, 1 ignoré** (PDF/Tesseract absents de l'hôte) ; `exit=0`.
- `ruff check .` ⇒ **All checks passed** (configuration `pyproject.toml`, ligne 100, `E,F,I,UP,B`).
- Bout en bout avec un faux middleware local (`:8099`) : `run` ⇒ `vus=2 extraits=1 classés=1 LLM=1`, second `run` ⇒ `classés=0 LLM=0` (idempotence), `report` produit la ligne CSV attendue (`financier/facture`, tags, résumé, confiance 0.9).
- `list-scope` (exclusion `**/Photos/**` respectée) et `run --dry-run` n'écrivent rien (aucun fichier de base créé).
- Non exécuté : `docker compose build` / `docker compose config` (image non construite), PDF scanné et Tesseract `fra` (absents de l'hôte ; présents dans l'image), systemd, et tout déploiement.

### 5.6 Reste à faire, sous accord explicite

- **Étape 13** : `rsync` du dossier Nextcloud vers `.59:~/docker/doc-classifier`, `docker compose build`, `sudo bash install.sh`, `systemctl enable --now doc-classifier.timer` ; puis patch du profil `classify` dans `~/Nextcloud/Logiciels/local-research-agent/llm_config.py` + `systemctl restart research-middleware` (sans toucher `local-research-llm`) et miroir `ChatAdminController.php` (déploiement prod du dashboard, action séparée).
- **Étape 14** : `bench --n 10`, `run --limit 200 --dry-run`, golden set de 200 documents avant le backfill complet.

Confiance : codebase **39/40**, externe **24/30**, cohérence conception/validation **19/20**, incertitude **7/10** ⇒ **89/100 — Good** (l'incertitude restante est la qualité FR mesurée et le comportement réel de l'OCR/LibreOffice dans l'image).

---

## Revision 6 — 2026-12-09 13:50 +01:00 — **déploiement effectué (étape 13)**

### 6.1 Ce qui tourne maintenant sur `.59`

| Élément | État vérifié |
|---|---|
| Sources | `~/docker/doc-classifier` (rsync depuis `~/Nextcloud/Logiciels/doc-classifier`) |
| Image | `doc-classifier:local` (734 Mo), construite sans erreur — tesseract `fra`+`eng` présents |
| Données | `data/` = `0700 root`, `data/index.sqlite3` = `0600` (correction ajoutée : `Store` force 0600) |
| Secret | `secrets/doc-classifier.env` (0600), jeton recopié depuis `/etc/local-research-middleware.env` sans affichage |
| Timer | `doc-classifier.timer` **enabled**, premier déclenchement `2026-12-10 00:34:37` (`OnCalendar 00:30` + `RandomizedDelaySec 300`) |
| Unité | `run --until 05:30` (aucune priorité : texte et images mélangés, ordre `mtime` croissant) |

### 6.2 Profil `classify` appliqué

`~/Nextcloud/Logiciels/local-research-agent/llm_config.py` (commit `6836138`, diff de 10 lignes sur un état de référence identique au déployé — vérifié avant écriture), déployé dans `/opt/local-research-agent/app/llm_config.py` (sauvegarde `.bak-20261209`, propriétaire et mode préservés), puis `systemctl restart research-middleware`.

- `GET /admin/config` expose `classify` : `max_tokens 400`, `temperature 0.1`, `reasoning_effort none`.
- `local-research-llm.service` **non redémarré** (`ActiveEnterTimestamp` inchangé : 12:02:16).
- `top_k`/`repeat_penalty` restent `null` dans le profil (champs optionnels non renseignés par le fichier de config runtime) : `profile_payload_params` ignore les valeurs nulles, donc ce sont les 50/1.1 envoyés par le client qui s'appliquent.

### 6.3 Mesures réelles sur `.59`

| Mesure | Valeur |
|---|---|
| Périmètre | **48 482 fichiers / 79,2 Go** : 1 154 documents texte, 47 328 images (111 écartés par taille) |
| Texte par extension | pdf 926, docx 94, epub 85, xlsx 13, txt 12, md 7, rtf 5, odt 4, html 4, doc 2, ods 1, pptx 1 |
| Images | jpg 46 113, jpeg 584, heic 562, png 69 |
| Arborescence (profondeur 1) | Photos 119 doc/40 678 img (56,8 Go) · InstantUpload 0/4 824 (11,6 Go) · Partagé avec ouch 17/1 144 · Documents 759/94 · Musiques 14/434 · FILIANSE 128/3 · Ebooks 85/0 |
| Appel `classify` isolé | `finish_reason: stop`, JSON conforme, `reasoning_len 0`, 63,3 tok/s prefill, 17,3 tok/s génération |
| Run réel (2 documents) | 24,5 s et 15,0 s par document ⇒ **≈ 20 s/document** confirmé |

### 6.4 Corrections faites pendant le déploiement

1. `run --dry-run` n'appliquait ni `--priority` ni `--limit` : l'aperçu montrait des photos alors que la file réelle commençait par des documents. Sélection factorisée dans `pipeline.select_candidates`, partagée par le run et l'aperçu.
2. Seuil de texte utile ramené de 120 à **40 caractères** (`MIN_TEXT_CHARS`, surchargeable) : un scan de carte ou d'attestation ne contient parfois qu'un titre, suffisant avec le nom de fichier et le dossier (l'OCR fonctionne : `ocrmypdf` a bien produit « carte d'assurance maladie »).
3. `data/index.sqlite3` en `0600` (le plan l'exigeait, SQLite créait en 0644).
4. **Nouvelle commande `folders`** (demandée par l'opérateur) : arborescence des dossiers candidats avec compteurs texte/images/volume, profondeur et seuil réglables, et bloc `include:` prêt à recopier. Sert à définir les dossiers cibles dans `paths.yaml` (aucun rebuild : fichier monté).

### 6.5 Reste à faire

- **Étape 14 (calibration)** : `bench --n 10`, golden set de 200 documents, revue du CSV avant de conclure sur la qualité des tags. Les premiers résultats sont plausibles mais imparfaits (« demande de remboursement » classée `sante/ordonnance` alors que `sante/remboursement-mutuelle` existait) : la taxonomie devra probablement être affinée (`version 2`).
- **Périmètre** : décision « tout traiter » retenue pour cette nuit ; le run commencera par les fichiers les plus anciens (donc les photos). L'opérateur veut d'abord définir les dossiers cibles via `folders` + `paths.yaml`.
- **Miroir Symfony** (`ChatAdminController.php`) non modifié : la page d'admin n'affiche pas encore `classify` (sans effet sur le service, cf. révision 4).

## Revision 7 — 2026-12-09 16:05 +01:00 — budget LLM et raisonnement faible

**Demande** : « donner un peu plus de tokens » et « activer un faible reasoning » pour fiabiliser la sortie du classifieur.

### Mesures (réelles, `.59`, LFM3-1.7B, documents du périmètre)

| `reasoning_effort` | `max_tokens` | Durée/doc | Tokens de complétion | Verdict |
|---|---|---|---|---|
| `none` | 400 | 16,2 s | 160 | conforme |
| `low` | 700 | 45,3 s | 700 (`finish=length`) | JSON tronqué |
| `low` | 1000 | 46,8 s | 724 | conforme |
| `low` | 1400 | 48,3 s | 732 | conforme (gain nul) |

Échantillon comparatif de 10 documents : `none` 10/10 conformes à 17,9 s/doc ; `low` 10/10 conformes à 58,6 s/doc. Le raisonnement faible consomme ~730 tokens (budget 1000 nécessaire) et coûte 3,2× ; **aucun gain de conformité mesurable** sur cet échantillon (plafond atteint : toutes les réponses étaient déjà conformes).

### Décision

Le raisonnement n'est **pas** activé globalement : 1 186 documents × 58 s ≈ 19 h, hors fenêtre 0h-6h. Il est réservé au **retentat** (2e essai, après une réponse non conforme), via le profil middleware `classify_low` (`reasoning_effort low`, `max_tokens 1000`). Le premier essai reste `classify`, `max_tokens` porté de 400 à 500.

- `local-research-agent/llm_config.py` : `PROFILE_NAMES` + `classify_low` ; `classify` 400 → 500 (commit `770d371`, déployé sur `.59:/opt/local-research-agent/app/`, `research-middleware.service` redémarré, `GET /admin/config` vérifié).
- `doc-classifier` : `LlmClient(retry_level=…)` + `MIDDLEWARE_RETRY_LEVEL` (défaut `classify_low`), budgets de repli `LLM_MAX_TOKENS` 500 / `LLM_RETRY_MAX_TOKENS` 1000 (les profils middleware ont la priorité) (commit `5c59fd4`, image reconstruite et vérifiée : 19,7 s/doc sur 3 documents en `classify`, 55,5 s en `classify_low`).
- Corrigé au passage : `tests/test_llm.py` — payload de référence sans `suggested_filename`, `test_classify_200_valide` échouait depuis le passage à `PROMPT_VERSION 2`.

### Reste à faire

- Mesurer l'efficacité réelle du retentat raisonné sur les échecs : compter les `attempts` et les `error` après la nuit, comparer au taux de rejet observé (~1 document sur 6 en test).
- Ajouter `classify` / `classify_low` aux `DEFAULT_PROFILES` et `PROFILE_LABELS` de `symfony/src/Controller/ChatAdminController.php` (miroir incomplet : la page d'admin ne les affiche pas ; un enregistrement ne les détruit pas, le middleware complète avec ses propres défauts).

**Statut** : implémenté, testé et déployé — reste la mesure d'efficacité après le premier run complet.
