# Factory de méta-moteurs pour le Minichat — plan d'implémentation

- **Statut** : Draft — en attente d'approbation de l'opérateur (aucune implémentation démarrée)
- **Créé** : 2026-12-13T15:37:27Z (16:37 Europe/Paris)
- **Dernière mise à jour** : 2026-12-13
- **Racine projet (implémentation)** : `/home/anthony/Workspace/dashboard` (Symfony 7 / PHP 8.4, branche `main`)
- **Base de connaissances** : `/home/anthony/Workspace/architecture` (registry id `architecture-kb`)
- **Tâche** : donner au chat « Minichat » des outils de pré/post-traitement de recherche (Reddit, Wikipédia, sites du gouvernement français) qui remontent réellement dans les sources, **sans appel LLM supplémentaire**.
- **Session ID** : non disponible (non exposé dans cette session)

---

## 1. Résumé exécutif

**Direction recommandée : une factory de méta-moteurs côté `dashboard` (Symfony), en trois phases, dont la phase 1 ne nécessite aucune infrastructure nouvelle.**

Le constat de l'opérateur (« même en les ayant mis dans les sources prioritaires, j'ai rarement des résultats de ces sources ») a une cause unique et vérifiable dans le code : les « sources prioritaires » (`chat_priority_engines`) ne sont **jamais transmises au moteur de recherche**. Elles servent uniquement à (a) injecter `{preferred_sources}` dans le system prompt de synthèse et (b) re-trier localement des résultats déjà ramenés par une recherche générale. Une entrée de type domaine (`wikipedia.org`, `reddit.com`, `service-public.fr`) ne déclenche donc **aucune requête vers ce domaine** : si SearXNG ne le place pas dans le top 10 de la requête, il ne remonte pas. Le commentaire du code le dit d'ailleurs explicitement (`ChatResearchService.php:750-757`).

La factory proposée exploite ce point d'insertion unique (`ChatResearchService::searchWeb()`, `ChatResearchService.php:737`) pour exécuter, **en HTTP pur et en parallèle**, des méta-moteurs spécialisés dont les résultats entrent dans le même pool, avec le même plafond et le même format `{id,title,url}` — donc **zéro appel LLM supplémentaire** (les deux seuls appels coûteux restent la planification et la synthèse, `ChatResearchService.php:589` et `:1131`), **zéro changement de contrat SSE** et **zéro modification des clients** (`minichat-cli`, GUI, Android).

Les trois phases suivent la contrainte réseau réelle de l'écosystème :

| Phase | Méta-moteur | Où | Autorisation serveur |
|---|---|---|---|
| 1 | Application effective des domaines prioritaires (`site:` sur SearXNG, parallèle + cache) | dashboard seul | aucune |
| 2 | Wikipédia (API MediaWiki), France (`site:` étendu + APIs structurées) | dashboard seul | aucune |
| 3 | Reddit (IP résidentielle obligatoire) | route `/meta` du middleware home-server | requise (skill `server-change`) |

**Confiance globale : 83/100 — Good.** Le code et le point d'insertion sont établis ligne par ligne ; l'inconnue matérielle est la liste des moteurs SearXNG réellement activés sur home-server (fichier de configuration non versionné ni snapshoté), qui conditionne la faisabilité de la phase 1 telle que décrite.

---

## 2. Périmètre et état du dépôt

### Dépôts inspectés

| Dépôt | Branche / état | Rôle dans ce plan |
|---|---|---|
| `/home/anthony/Workspace/dashboard` | `main`, à jour avec `origin/main` ; **1 modification non commitée non liée** : `docs/LOCAL_SETUP.md` (travail de l'opérateur, à ne pas toucher) ; HEAD `93b7d1b` | cible d'implémentation |
| `/home/anthony/Workspace/architecture` | `main` ; 1 modification non commitée : `_kb-work/progress.md` | documentation à mettre à jour en fin de session (`sync-docs`) |
| `/home/anthony/Workspace/minichat-cli` | `main`, propre | client — **inchangé** par ce plan |

### Instructions applicables (lues)

- `~/.vibe/AGENTS.md` (global), `/home/anthony/Workspace/architecture/AGENTS.md`, `/home/anthony/Workspace/dashboard/AGENTS.md`, `/home/anthony/Workspace/minichat-cli/AGENTS.md`.
- Règles structurantes retenues : pas de déploiement depuis un agent ; `KeyValue` + enum `KeyValueKey` pour tout état clé-valeur (pas de table one-off) ; system prompt **constant par mode** (cache KV llama.cpp, `docs/PROMPT_CACHE.md`) ; jamais de secret en clair ; docs en français ici.

### Ce qui n'a PAS été inspecté (et pourquoi)

- `symfony/vendor/`, `node_modules/`, `target/`, `dist/` (généré).
- Le `settings.yml` réel de SearXNG sur home-server (`/opt/local-research-agent/searxng/config`, 20 K, non versionné, absent du snapshot `infra/`) — **trou de documentation** confirmé (`registry/components.yaml`, entrée `local-research-searxng`, `config.paths: []`). Conséquence : la liste des moteurs activés et leur support de `site:` sont inconnus (voir § 9, Q1).
- Aucun accès serveur (SSH/sudo) : non autorisé par la demande, donc aucune vérification en ligne sur public-server/home-server.

---

## 3. Constat sur le code (vérifié)

### 3.1 Chaîne d'exécution complète

`ChatController::postMessage`/`postMessageStream` (`symfony/src/Controller/ChatController.php:269`, `:324`) → `GenerateChatReply` (Messenger) → `GenerateChatReplyHandler` → `ChatStreamService::generate`, qui route par mode :

- `pro` → `MistralApiClient` (`src/Service/Chat/MistralApiClient.php:18`, `https://api.mistral.ai/v1/chat/completions`) ;
- niveau `Investigation` → `ChatInvestigationService` ;
- `Assistant` → `ChatToolLoopService` (`ChatHomeToolsService::definitions()` `:89`, `execute()` `:115`) ;
- `Standard`/`Deep` → **`ChatResearchService::runWithEvents`** → `searchWeb()` → `enrichWithFullText()` → synthèse.

Niveaux : `ChatMessageLevel` = `standard`, `deep`, `research` (= Investigation), `assistant` (`src/Enum/ChatMessageLevel.php:16-19`).

### 3.2 Pourquoi les sources prioritaires ne remontent pas (cause racine)

- Stockage : `KeyValueKey::ChatPriorityEngines` = `chat_priority_engines` (`src/Enum/KeyValueKey.php:29`), liste de chaînes, max 10, regex `/^[a-z0-9_.-]{2,60}$/` (`ChatController.php:52-86`), API `GET|PUT /api/chat/priority-engines`.
- Lecture : `ChatResearchService::priorityEngines()` (`:378`), repli `DEFAULT_PRIORITY_ENGINES = ['wikipedia.org', 'reddit.com']` (`:100`).
- Usages réels :
  1. substitution `{preferred_sources}` dans les prompts de synthèse (`:259`) — **biais sémantique uniquement** ;
  2. `searchWeb()` (`:750-757`) sépare les entrées **sans point** (noms de moteurs) des entrées **avec point** (domaines) : seules les premières partent dans le paramètre `engines=` de SearXNG (`:786-790`) ; les domaines ne servent qu'à un **re-tri local** (`$isPreferred`, `:752-772`) de résultats déjà obtenus.
- Conséquence vérifiée par le commentaire du code (`:750-757`) : « le paramètre `engines` de SearXNG ne restreint que les moteurs qu'il connaît », et depuis SearXNG 2026.12.1 les moteurs `wikipedia`/`reddit` ne produisent plus de résultats de liste. **Une entrée domaine ne force donc jamais une requête vers ce domaine.**

### 3.3 Le moteur réellement appelé, et ce qu'il accepte

- `ChatMiddlewareClient::search($query, $maxResults, ?$engines, ?$language, ?$categories)` (`ChatMiddlewareClient.php:272`) → `GET {RESEARCH_MIDDLEWARE_URL}/search`, params `q`, `format=json`, `engines`, `language`, `categories`, timeout 60 s (`:276-290`), retour = `results` tronqué à `$maxResults` (`:304-306`).
- Côté middleware (snapshot `architecture/infra/home-server/opt/local-research-agent/app/middleware.py`) : `@app.get("/search")` **transmet tous les query params** à SearXNG et force `format=json` — donc `site:…`, `pageno`, `time_range`, `categories`, `engines` passent. Aucun changement middleware n'est nécessaire pour la phase 1.
- Le middleware expose aussi `/shopping` (métamoteur Node+Chromium, précédent **exact** d'un méta-moteur HTTP côté home) et `/extract` (trafilatura, caché 7 j). Le tunnel `dashboard--middleware-bridge` est *path-agnostic* : toute nouvelle route du middleware est joignable depuis `dashboard-prod` sans toucher au tunnel.

### 3.4 Budget de tokens réel (ce qui coûte, ce qui est gratuit)

| Étape | Coût LLM | Preuve |
|---|---|---|
| Planification | 1 appel `fast`, `max_tokens` 300 | `ChatResearchService.php:589` |
| Synthèse | 1 appel streamé (700/3000/8000) | `LEVEL_MAX_TOKENS` `:121` |
| `search()`, `shopping()`, `extract()` | **0** (HTTP pur) | `ChatMiddlewareClient.php:272`, `:320`, `:363` |
| Bloc « sources » envoyé au modèle | borné par `SOURCES_BLOCK_MAX_CHARS` = 12 000 / 24 000 / 24 000 | `:80`, `sourceBlocks()` `:1261` |

Plafonds de volume qui encadrent la factory : `MAX_SOURCES_DEEP = 15` (`:52`), `SEARCH_POOL_PER_QUERY = 10` (`:58`), `MAX_CHARS_PER_SOURCE = 1200`, `MAX_SOURCES_PER_DOMAIN = 2`, `EXTRACT_URLS_PER_LEVEL = [3,6,6]` (bloc de constantes `:52-121`).

**Conclusion du constat** : ajouter des méta-moteurs qui produisent `{title,url,content}` et entrent dans `$pool` coûte **0 jeton LLM** ; l'effet sur le prompt est borné par les plafonds existants (les résultats méta *déplacent* des résultats généraux dans le même quota, ils ne s'y ajoutent pas).

### 3.5 Mécanismes enfichables existants à réutiliser

- **Précédent « couche activable par niveau »** : shopping → `KeyValueKey::ChatShoppingLevels` (`KeyValueKey.php:32`), `shoppingEnabled()`/`saveShoppingLevels()` (`ChatResearchService.php:401-425`), `searchShoppingSources()` (`:734`) appelé **une seule requête**, best effort, `array_slice` plafonné, exceptions `ChatMiddlewareException` avalées.
- **Précédent « registre d'outils nommés »** : `ChatHomeToolsService::definitions()` / `execute()` (`:89`, `:115`).
- **Précédent d'administration web** : `templates/dashboard/chat_admin.html.twig:235-275` (section « Longueur des réponses & recherche shopping », cases par mode).
- **Cache** : pool `app` = `cache.adapter.redis` en prod (`config/packages/cache.yaml:19-26`) → utilisable pour le cache de réponses méta.
- **Aucune** utilisation de `tagged_iterator` / `_instanceof` dans `config/services.yaml` : la factory ne doit donc **pas** introduire de tags de service ; l'injection explicite est le style du dépôt.

### 3.6 Clients : impact nul si le format des sources ne bouge pas

- `Source { id: Option<i64>, title: String, url: String }` (`minichat-cli/crates/minichat-core/src/models.rs:58-64`), trame SSE `links` (`sse.rs:60-71`) et `done.sources`. Un nouveau méta-moteur se matérialise en `{id,title,url}` : **aucune modification Rust/Kotlin**, aucun changement de contrat `interfaces/minichat-cli--dashboard--http-sse.md`.
- Seule une trame SSE nouvelle casserait la compatibilité (`docs/API_BACKEND.md`, spec « noms d'événements jamais émis »). Le plan n'en introduit aucune.

---

## 4. Recherche externe

Recherche web effectuée (4 requêtes), sources primaires privilégiées. Version du projet : SearXNG du serveur home (image non figée dans les docs — voir Q1), Symfony 7.4 / PHP ≥ 8.4 (`symfony/composer.json:7,32-33`).

| Sujet | Constat | Source |
|---|---|---|
| Syntaxe `site:` | `site:` **n'est pas** une syntaxe SearXNG : le moteur la transmet telle quelle aux moteurs sous-jacents qui la supportent (Google, DuckDuckGo, Bing…). La sélection `!engine`/`!categorie` est, elle, native. | [Search syntax — SearXNG](https://docs.searxng.org/user/search-syntax.html) |
| Moteurs disponibles | Liste des moteurs/configurations : indispensable pour savoir si `wikipedia`/`reddit` existent et si un moteur supportant `site:` est activé. | [Configured Engines — SearXNG](https://docs.searxng.org/user/configured_engines.html) |
| Inventaire runtime | `/config?format=json` renvoie `engines[]` (`name`, `enabled`, `categories`, `shortcut`) → permet de **vérifier** les moteurs sans lire `settings.yml`. | [Administration API — SearXNG](https://docs.searxng.org/admin/api.html) |
| Moteur JSON générique | `json_engine` permet d'ajouter un moteur déclaratif (`search_url`, `results_query`, `url_query`…) — utile si l'on préfère déclarer Wikipédia côté SearXNG plutôt qu'en PHP. | [JSON Engine — SearXNG](https://docs.searxng.org/dev/engines/json_engine.html) |
| API Wikipédia | `https://fr.wikipedia.org/w/api.php?action=query&list=search&srsearch=…&srlimit=N&format=json` ; réponse `query.search[]` (`title`, `snippet`, `size`, `wordcount`). Gratuit, sans clé, UA descriptif exigé par la politique Wikimedia. | [API:Search — MediaWiki](https://www.mediawiki.org/wiki/API:Search) |
| Reddit 2026 | OAuth obligatoire ; `.json` non authentifié bloqué, en particulier depuis des IP de datacenter ; User-Agent descriptif exigé ; nouveau client OAuth soumis à approbation manuelle (« Responsible Builder Policy »). | [Reddit Data API Wiki](https://support.reddithelp.com/hc/en-us/articles/16160319875092-Reddit-Data-API-Wiki) ; corroboration secondaire : [Reddit Data API in 2026](https://www.redditapis.com/blogs/reddit-data-api-2026) |
| France — entreprises | `recherche-entreprises.api.gouv.fr` : recherche plein texte + filtres, **7 req/s/IP**, HTTP 429 + `Retry-After` au-delà, sans clé. | [API Recherche d'entreprises](https://recherche-entreprises.api.gouv.fr/docs/) |
| France — droit / service public | Légifrance via PISTE : gratuit après inscription, **quotas** par application (modifiables par la DILA). L'API « Annuaire de l'administration » a changé de domaine au 2025-10-01 (`service-public.gouv.fr`). | [Open data et API — Légifrance](https://www.legifrance.gouv.fr/contenu/pied-de-page/open-data-et-api) ; [API Annuaire de l'administration](https://www.data.gouv.fr/dataservices/api-annuaire-de-ladministration-et-des-services-publics) |

**Ce que cela change dans la conception** : (a) la phase 1 est *conditionnée* au support de `site:` par un moteur activé — d'où la vérification préalable bloquante ; (b) Reddit ne peut pas être appelé depuis public-server (IP datacenter) → phase 3 côté home, avec OAuth ; (c) Wikipédia mérite un adaptateur API (contenu structuré, indépendant de SearXNG) plutôt qu'un simple `site:` ; (d) côté France, seul `site:` (contenu éditorial) et quelques APIs structurées (entreprises, jeux de données) sont accessibles sans compte — Légifrance exige une inscription PISTE.

*Limite de la recherche externe* : les affirmations « 2026 » sur Reddit proviennent en partie de blogs SEO ; la source primaire confirme l'OAuth obligatoire et les conditions d'usage, pas la date exacte de blocage du `.json`. Le plan ne dépend pas de ce détail (un test réel est prévu en phase 3).

---

## 5. Options considérées

| Option | Contenu | Avantages | Inconvénients | Verdict |
|---|---|---|---|---|
| **A. Planificateur de requêtes `site:` côté dashboard** | chaque domaine prioritaire produit une requête `site:domaine <requête>` envoyée au `/search` existant, en parallèle, avec cache | 0 infra, 0 middleware, 0 contrat, 0 jeton, IP résidentielle (SearXNG est sur home), testable avec `MockHttpClient`, **corrige la cause racine** | dépend du support `site:` des moteurs activés ; contenu = extraits de moteur (comme aujourd'hui) | **Phase 1 — retenu** |
| **B. Adaptateurs API directs dans dashboard** | `HttpClientInterface` (déjà en dépendance, `composer.json:33`) vers API MediaWiki + APIs `.gouv.fr` ; egress prouvé par `api.mistral.ai` en mode pro | contenu structuré, indépendant de SearXNG, garanti (Wikipédia toujours présent) | dépend d'API tierces ; quotas (7 req/s) ; IP datacenter pour certains sites ; un adaptateur par source | **Phase 2 — retenu** pour Wikipédia + APIs France |
| **C. Route `/meta` sur le middleware home** | adaptateurs Python, exposition identique à `/shopping`, joignable via le bridge sans tunnel | IP résidentielle (seule voie viable pour Reddit et pour les sites anti-bot), isolation des échecs par moteur (`sites[]` comme shopping) | hors dépôt dashboard (Nextcloud + snapshot) ; **modification serveur** (autorisation requise, skill `server-change`, rollback, CHANGELOG) ; itération plus lente | **Phase 3 — retenu** pour Reddit |
| **D. Méta-moteurs dans le client Rust** | `ureq` déjà présent, `Cmd`/`Evt` comme points d'extension | pas de charge serveur | inverse le sens du contrat (le backend produit les sources), duplication CLI/GUI/Android, sources non persistées dans `chat_message.sources`, casse la distillation et les stats | **rejeté** |
| **E. Nouveau service dédié `local-research-meta`** (calqué sur `local-research-shopping`) | port + dépôt + route middleware | isolation maximale | 1 service de plus pour 2-3 adaptateurs ; déploiement + tunnel/route + doc ; sur-ingénierie à ce stade | **rejeté pour v1**, réévaluable si ≥ 4 adaptateurs |
| **F. Activer `json_engine` Wikipédia/Reddit dans `settings.yml`** | déclaratif côté SearXNG | zéro code PHP | modifie un fichier non versionné sur home (autorisation serveur) ; Reddit exigerait OAuth de toute façon ; couplage à un fichier non sauvegardé | **rejeté** (retenu seulement comme repli documenté du § 9) |

**Pourquoi A d'abord** : le besoin exprimé n'est pas « ajouter des sources » mais « faire remonter les sources déjà déclarées ». A traite exactement cela, sans nouvelle dépendance, sans changement de contrat, sans autorisation serveur, et fournit l'abstraction (factory + registre + activation par niveau) dans laquelle B puis C viennent s'enregistrer.

---

## 6. Conception recommandée

### 6.1 Principe

Un **méta-moteur** est un service PHP sans LLM qui, pour une requête déjà planifiée, produit des sources normalisées `{title, url, content, meta_engine}`. La factory les exécute **en parallèle**, sous plafonds, avec cache, et les injecte dans `$pool` de `searchWeb()` **avant** le tri et la sélection finale : elles héritent donc de la numérotation `[n]` et du quota du niveau, sans changer le format SSE.

```
plan LLM (web[], shopping[])            [1 appel LLM, inchangé]
        │
        ├─► méta-moteurs activés (HTTP parallèle, 0 LLM, cache Redis 30 min)
        │     ├─ wikipedia.org   → site:fr.wikipedia.org …      (phase 1)
        │     ├─ *.gouv.fr       → site:service-public.fr …     (phase 1/2)
        │     └─ reddit.com      → /meta/reddit (home)          (phase 3)
        │
        ├─► recherche générale SearXNG (inchangée)
        │
        ▼
pool → tri (méta d'abord) → quota niveau (5 / 15) → cap 2/hôte → bloc sources borné (12k/24k) → synthèse
```

### 6.2 Interfaces (nouveau namespace `App\Service\Chat\MetaEngine`)

```php
interface ChatMetaEngineInterface
{
    public function id(): string;                    // 'wikipedia', 'govfr', 'reddit'
    public function label(): string;                 // libellé FR pour l'admin
    /** @return array<int, array{title:string,url:string,content:string}> */
    public function harvest(array $queries, ChatMessageLevel $level): array;
}
```

- `ChatMetaEngineRegistry` : reçoit la liste ordonnée des moteurs par constructeur (injection explicite dans `config/services.yaml`, **pas** de tags), lit l'activation par niveau, applique les plafonds, agrège, déduplique par URL, catche les échecs par moteur (miroir de `searchShoppingSources()`, `ChatResearchService.php:734-880`).
- `SiteScopedMetaEngine` (phase 1, générique, déclaratif) : `domains: string[]` + `maxQueries` ; construit `sprintf('site:%s %s', $domain, $query)` et appelle `ChatMiddlewareClient::search()` avec `engines` restreint aux moteurs compatibles `site:` (paramètre de configuration, voir Q1).
- `WikipediaMetaEngine` (phase 2) : API MediaWiki, `HttpClientInterface` direct, UA explicite (`Minichat/1.0 (+contact opérateur)`), `srlimit=META_ENGINE_PER_ENGINE_MAX`, contenu = `snippet` nettoyé des `<span class="searchmatch">` + URL canonique `https://fr.wikipedia.org/wiki/<titre encodé>`.
- `GovFrMetaEngine` (phase 2) : deux étages — (a) `SiteScopedMetaEngine` sur la famille `service-public.fr`, `legifrance.gouv.fr`, `urssaf.fr`, `impots.gouv.fr`, `ameli.fr`, `entreprendre.service-public.fr`, `data.gouv.fr`, `info.gouv.fr` ; (b) adaptateurs structurés optionnels (recherche-entreprises pour les entités, `data.gouv.fr/api/1/datasets/?q=` pour les jeux de données), chacun best effort et désactivable.
- `RedditMetaEngine` (phase 3) : `ChatMiddlewareClient::meta('reddit', $queries)` → `GET /meta/reddit`, même forme que `shopping()` (statut par moteur, échec partiel toléré).

### 6.3 Configuration et activation

- `KeyValueKey::ChatMetaEngines` = `chat_meta_engines` : `{ "wikipedia": true, "govfr": true, "reddit": false }` + liste de domaines additionnels.
- `KeyValueKey::ChatMetaEngineLevels` : activation par niveau (`standard`, `deep`, `research`, `assistant`) — même forme que `chat_shopping_levels` (`ChatResearchService.php:401-425`).
- **Phase 1 sans nouvelle configuration** : par défaut, les **domaines déjà saisis dans `chat_priority_engines`** sont les domaines des `SiteScopedMetaEngine` — l'onglet « Sources » du client (`/api/chat/priority-engines`) devient donc réellement effectif, sans changement de client ni de champ.
- Phase 2 : page d'admin `chat_admin.html.twig` (section voisine de `:235-275`) + `ChatAdminService` + route de formulaire existante. Aucune route API nouvelle : `GET|PUT /api/chat/priority-engines` reste la seule surface d'édition côté client.

### 6.4 Plafonds, cache, latence (paramètres à déclarer dans le bloc de constantes `ChatResearchService.php:52-121`)

| Constante | Valeur proposée | Raison |
|---|---|---|
| `META_ENGINE_MAX_CALLS_PER_TURN` | 4 | 3 requêtes web × N moteurs ferait exploser la latence ; on n'exploite que la 1ʳᵉ requête (précédent shopping `:846`) |
| `META_ENGINE_TIMEOUT` | 4 s | au-delà, on abandonne (le pool général suffit) |
| `META_ENGINE_PER_ENGINE_MAX` | 3 | sous-quota, pour ne pas affamer la recherche générale |
| `META_ENGINE_CACHE_TTL` | 1800 s | pool `app` (Redis) ; clé = `meta:{id}:{sha1(query)}:{niveau}` |
| `META_ENGINE_SITE_ENGINES` | ex. `bing,duckduckgo` | moteurs compatibles `site:` (à figer après Q1) |

Latence cible : +≤ 400 ms en cas de cache chaud, +≤ 4 s à froid (appels en parallèle via `HttpClientInterface` ; ajouter `ChatMiddlewareClient::searchBatch(array $specs): array` qui lance toutes les requêtes puis résout — additif, ne change pas `search()`).

### 6.5 Compatibilité

- **SSE/API** : aucune trame nouvelle, aucun champ nouveau → `minichat-cli`, GUI, Android, FFI/JNI inchangés (contrat `minichat-cli--dashboard--http-sse.md` non modifié).
- **Cache KV** : aucun changement de system prompt (les domaines ne sont pas réinjectés dans `{preferred_sources}`) → `PromptCacheStabilityTest` reste vert, pas d'invalidation.
- **Distillation** : `chat_message.sources` conserve `{id,title,url}` → `docs/DISTILLATION.md` inchangé.
- **Middleware** : phases 1-2 = appels existants uniquement (`/search`, HTTP direct pour Wikipédia) ; phase 3 = une route nouvelle, à documenter dans le contrat `dashboard--middleware-bridge--research-middleware--tunnel.md` + registre.

### 6.6 Cas limites et échecs

- Moteur indisponible / 429 / timeout → moteur ignoré, `catch (ChatMiddlewareException|\Throwable)` + log `warning`, la recherche générale n'est **jamais** impactée.
- `site:` non supporté (résultats vides) → détection sur volume (3 tours consécutifs sans résultat pour un domaine) et log explicite ; repli documenté (option F ou phase 2).
- Domaine déjà présent dans les résultats généraux → dédup par URL (`$seenUrls`, `:775-782`).
- `MAX_SOURCES_PER_DOMAIN = 2` : un domaine bavard (service-public.fr) est plafonné à 2 sources → les profils de domaine contiennent **plusieurs hôtes**, et le sous-quota est compté par hôte, pas par moteur.
- Entrée de priorité sans point (= nom de moteur) → comportement actuel conservé (`engines=`), non concernée par la factory.
- Requêtes non françaises → hors périmètre : le Minichat est francophone (`LANGUAGE_NAME`, `SEARXNG_LANGUAGE = 'fr-FR'`).
- Mode `assistant` (boucle d'outils) : hors périmètre phase 1-2 ; les méta-moteurs pourront y être exposés plus tard comme `definitions()` supplémentaires.

---

## 7. Plan d'implémentation ordonné

### Phase 0 — Vérifications préalables (bloquantes pour la phase 1, ~15 min)

1. **Liste des moteurs SearXNG activés** (nécessite l'accord opérateur pour un accès lecture à home-server, ou exécution par l'opérateur) : `curl -s 'http://127.0.0.1:8888/config?format=json' | jq '.engines[] | select(.enabled) | .name'`. Consigner le résultat dans le registre (`local-research-searxng`, `config.paths`).
2. **Preuve de `site:`** : `curl -s 'http://127.0.0.1:8888/search?q=site%3Aservice-public.fr+RSA&format=json' | jq '.results | length'` puis idem sur `site:reddit.com` et `site:fr.wikipedia.org`. Si 0 partout → phase 1 dégradée : passer directement en phase 2 (API) pour Wikipédia/France et réserver Reddit à la phase 3.
3. Consigner le résultat dans `_kb-work/CHANGELOG.md` (architecture) — c'est la seule « mise à jour d'infra » de cette phase, sans changement serveur.

### Phase 1 — Factory + application effective des domaines prioritaires (dashboard seul)

4. `symfony/src/Service/Chat/MetaEngine/ChatMetaEngineInterface.php` (nouveau) — interface du § 6.2.
5. `symfony/src/Service/Chat/MetaEngine/SiteScopedMetaEngine.php` (nouveau) — requêtes `site:` via `ChatMiddlewareClient::search()`, parallélisées par `searchBatch()`, cache `CacheInterface` injecté, plafonds.
6. `symfony/src/Service/Chat/MetaEngine/ChatMetaEngineRegistry.php` (nouveau) — agrégation, activation par niveau, dédup URL, sous-quota, best effort.
7. `symfony/src/Service/Chat/ChatMiddlewareClient.php` — **ajout** de `searchBatch(array $specs): array` (requêtes concurrentes, timeout `META_ENGINE_TIMEOUT`, même extraction `results`) ; `search()` inchangé.
8. `symfony/src/Service/Chat/ChatResearchService.php` — dans `searchWeb()` (`:737`) : après le 1ᵉʳ passage `engines` (`:786-791`) et **avant** le passage général (`:793-800`), appeler la registry sur `$queries[0]`, injecter dans `$pool` via `$collect`, marquer les résultats méta comme prioritaires (`preferred` → `$isPreferred` renvoie vrai), puis laisser le tri (`:801`) et le cap (`:805-830`) inchangés. Nouvelles constantes dans le bloc `:52-121`.
9. `symfony/config/services.yaml` — déclaration de `ChatMetaEngineRegistry` avec la liste ordonnée `[SiteScopedMetaEngine(domaines issus de priorityEngines)]` (injection explicite, aucun tag).
10. Tests (voir § 8) : `symfony/tests/Service/Chat/ChatMetaEngineRegistryTest.php` (nouveau) + cas ajoutés dans `ChatResearchServiceTest.php` à côté de `testEngineNamePreferenceSendsEnginesParamAndReorders` (`:266`) et `testSearchWebCapsSourcesPerDomain` (`:645`).

### Phase 2 — Wikipédia (API) et France (familles de domaines + APIs structurées)

11. `MetaEngine/WikipediaMetaEngine.php` (nouveau) : MediaWiki API, UA explicite, cache, contenu nettoyé ; enregistré dans la registry.
12. `MetaEngine/GovFrMetaEngine.php` (nouveau) : `SiteScopedMetaEngine` multi-domaines `*.gouv.fr` + adaptateurs `recherche-entreprises` / `data.gouv` (désactivés par défaut derrière un flag `KeyValueKey::ChatMetaEngines`).
13. `symfony/src/Enum/KeyValueKey.php` — ajouter `ChatMetaEngines` et `ChatMetaEngineLevels` (à la suite de `ChatPriorityEngines`/`ChatShoppingLevels`, `:29-32`).
14. `symfony/src/Service/Chat/ChatAdminService.php` + `symfony/src/Controller/ChatController.php` (formulaire admin existant) + `symfony/templates/dashboard/chat_admin.html.twig` (section voisine de `:235-275`) : cases par moteur et par niveau, aide en français.
15. `symfony/tests/Service/Chat/ChatAdminServiceTest.php` (ou équivalent existant) : aller-retour de configuration ; `ChatResearchServiceTest::test...` pour l'activation par niveau (miroir de `testShoppingDisabledPerLevelSkipsShoppingLayers`, `:952`).

### Phase 3 — Reddit via home-server (autorisation serveur requise)

16. `~/Nextcloud/Logiciels/local-research-agent/app/` : module `meta_engines/reddit.py` + route `GET /meta/reddit` dans `middleware.py` (patron de `/shopping`, statut par moteur). OAuth Reddit (client credentials) via variables d'environnement ; UA descriptif. **Aucune valeur de secret dans le dépôt.**
17. Appliquer le skill `server-change` : capture d'état, rollback écrit avant, changement minimal, vérification (`curl` local + via bridge), rafraîchissement `infra/home-server/...`, entrée dans `_kb-work/CHANGELOG.md`.
18. `MetaEngine/RedditMetaEngine.php` (nouveau) + `ChatMiddlewareClient::meta(string $engine, array $queries): array`.
19. Documentation : `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md` (nouvelle route), `registry/components.yaml` (entrée `dashboard` et `research-middleware` : route/interfaces), runbook si procédure d'exploitation.

### Phase 4 — Documentation et cohérence (fin de session, `sync-docs`)

20. `dashboard/docs/META_ENGINES.md` (nouveau, FR) : rôles, activation par niveau, plafonds, coût (0 jeton), procédure d'ajout d'un moteur.
21. `dashboard/docs/API_BACKEND.md` : paragraphe « sources » de la recherche web (comportement, sans changement de contrat).
22. `dashboard/AGENTS.md` : routing table → « Méta-moteurs de recherche → `docs/META_ENGINES.md` + `src/Service/Chat/MetaEngine/` ».
23. `architecture` : registre (`local-research-searxng` : `config.paths` renseigné après Q1 ; `dashboard` : `docs.other` + éventuelle interface), puis `bash registry/validate.sh` (PASS attendu).

---

## 8. Critères d'acceptation et validation

### Fonctionnels

1. Une entrée domaine dans `chat_priority_engines` produit **au moins une requête `site:<domaine>`** par tour de recherche (assertion sur `MockHttpClient`, pattern de `ChatResearchServiceTest.php:45-77`).
2. Les sources issues des méta-moteurs apparaissent **en tête** et reçoivent `[1]`, `[2]`… (ordre vérifié sur `publicSources()`).
3. Les sources méta sont **visibles dans la trame `links`** puis persistées dans `chat_message.sources` en `{id,title,url}`.
4. **Preuve d'absence de coût jeton** : le nombre de requêtes `POST /v1/chat/completions` observées dans le mock reste **exactement 2** (planification + synthèse) avec méta-moteurs activés puis désactivés.
5. Taille du bloc `sourceBlocks()` ≤ `SOURCES_BLOCK_MAX_CHARS` du niveau, méta-moteurs activés (test existant `testSourceBlocksAreBoundedByLevelBudget`, `:244`, étendu au nouveau cas).

### Régression

6. `ChatResearchServiceTest` complet vert (28+ cas), notamment `testRunPipelinesPlanSearchSynthesizeAndPersistsSources` (`:78`), `testEngineNamePreferenceSendsEnginesParamAndReorders` (`:266`), `testSearchWebCapsSourcesPerDomain` (`:645`), `testShopping*` (`:884`, `:952`, `:988`).
7. `PromptCacheStabilityTest` vert (aucun placeholder nouveau dans les constantes `*PROMPT*`).
8. `ChatStreamServiceTest`, `ChatInvestigationServiceTest`, `ChatToolLoopServiceTest` verts (aucun effet de bord sur les autres modes).
9. `bash registry/validate.sh` PASS (architecture).

### Cas limites

10. Méta-moteur en échec (HTTP 500 / timeout / JSON invalide) → sources générales intactes, aucune exception propagée, log `warning`.
11. Cache chaud (2ᵉ tour identique) → **0 nouvelle requête** vers le méta-moteur.
12. `site:` sans résultat → pas de source fantôme, compteur de « yields » incrémenté (log exploitable pour décider du repli).

### Sécurité / exploitation

13. Aucun secret dans le diff (grep du dépôt, cf. `architecture/AGENTS.md`) ; UA Wikipédia/Reddit = chaîne non secrète.
14. Aucun changement de `config/packages/cache.yaml`, ni de `compose*.yml`, ni de contrat SSE.
15. Après déploiement (opérateur, jamais un agent) : mesure avant/après sur un jeu figé de 5 questions (`sources` contenant `*.gouv.fr` / `wikipedia.org` / `reddit.com` rapportées au total), via `chat_message.sources` — c'est la validation métier du besoin initial.

### Commandes exactes (à exécuter en phase d'implémentation, jamais la suite complète)

```bash
# tests ciblés (dépôt dashboard, stack dev)
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/ChatResearchServiceTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/ChatMetaEngineRegistryTest.php
docker compose -f compose.yml exec php php bin/phpunit tests/Service/Chat/PromptCacheStabilityTest.php
# après modif : workers longue durée
docker compose restart messenger scheduler
```

---

## 9. Risques, hypothèses et questions ouvertes

### Risques (classés)

1. **Élevé — support de `site:` inconnu** : si aucun moteur activé ne le supporte, la phase 1 ne produit rien. Mitigation : phase 0 (vérification bloquante) ; repli = phase 2 (API) + phase 3, ou ajout d'un moteur `json_engine` (option F, avec autorisation serveur).
2. **Moyen — latence** : jusqu'à 4 appels HTTP supplémentaires par tour. Mitigation : parallélisation, timeout 4 s, cache 30 min, plafond de 4 appels.
3. **Moyen — qualité du snippet** : `site:` renvoie l'extrait du moteur, pas la fiche. Mitigation : `enrichWithFullText()` (déjà gratuit, `:908`) appliqué aux sources méta en priorité, dans le quota `EXTRACT_URLS_PER_LEVEL`.
4. **Moyen — Reddit bloqué / OAuth refusé** (phase 3) : l'approbation manuelle peut ne pas être accordée. Mitigation : dégradation propre (moteur désactivé), pas de dépendance dure.
5. **Faible — dérive de la diversité** : `MAX_SOURCES_PER_DOMAIN = 2` peut plafonner un domaine unique. Mitigation : profils multi-hôtes, sous-quota par hôte.
6. **Faible — coût de maintenance** : un adaptateur par source. Mitigation : un seul adaptateur générique en phase 1, adaptateurs ajoutés seulement là où `site:` échoue.
7. **Faible — doublons de sources** : dédup par URL déjà en place (`:775-782`).
8. **Faible — trou de documentation** : `settings.yml` SearXNG non versionné (risque de reconfiguration invisible). Mitigation : `config.paths` + snapshot sanitarisé (étape 23).

### Hypothèses

- H1 : le périmètre « Minichat » = le backend `dashboard` (le client Rust ne modifie pas le backend, cf. `minichat-cli/AGENTS.md`).
- H2 : l'opérateur veut d'abord que les priorités **fonctionnent**, la factory extensible ensuite — donc trois phases livrables séparément.
- H3 : `dashboard-prod` a un egress Internet général (prouvé indirectement par `api.mistral.ai` en mode pro ; à confirmer par un `curl` contrôlé avant la phase 2).
- H4 : la configuration se fait d'abord dans l'admin web ; l'onglet « Sources » du client reste alimenté par `chat_priority_engines` (phase 1 : aucun nouveau champ).

### Questions bloquantes

- **Q1 (bloque la phase 1)** : quels moteurs SearXNG sont activés sur home-server, et lesquels supportent `site:` ? Réponse obtenue par la commande de l'étape 1 du § 7 (accès lecture home-server, autorisation opérateur nécessaire) ou par l'opérateur lui-même.
- **Q2 (bloque la phase 3 uniquement)** : l'opérateur autorise-t-il la modification du middleware home-server (skill `server-change`) et l'inscription d'une application OAuth Reddit ?

---

## 10. Décomposition de la confiance

| Composant | Points | Justification |
|---|---|---|
| Compréhension du code (0-40) | **36/40** | Chaîne complète lue et citée ligne par ligne (`ChatResearchService`, `ChatMiddlewareClient`, `ChatStreamService`, `ChatAdminService`, twig admin, tests, client Rust) ; point d'insertion unique et plafonds identifiés. −4 : `ChatInvestigationService` et `ChatHomeToolsService` seulement survolés (pas de modification prévue). |
| Vérification externe (0-30) | **22/30** | Sources primaires pour `site:`/`/config`, API MediaWiki, `recherche-entreprises`, Légifrance PISTE. −8 : configuration SearXNG du serveur inconnue (déterminante) ; affirmation « `.json` Reddit mort en 2026 » appuyée sur des blogs secondaires. |
| Cohérence conception/validation (0-20) | **18/20** | Réutilise trois mécanismes existants (couche shopping, registre d'outils, admin web), respecte les plafonds et le cache KV, critères d'acceptation observables dont la preuve « 0 jeton ». −2 : `searchBatch()` est un ajout non encore validé par un prototype. |
| Incertitude résiduelle (0-10) | **7/10** | Restent Q1 et Q2, bornées et vérifiables par deux commandes / une autorisation. |
| **Total** | **83/100** | **Good** — approche bien étayée, une inconnue matérielle (moteurs SearXNG) et deux autorisations. |

---

## 11. Persistance et passation

- Plan enregistré : **`/home/anthony/Workspace/dashboard/.vibe/plans/20261213-153700-factory-meta-moteurs-minichat-plan.md`** (chemin relatif au dépôt dashboard : `.vibe/plans/20261213-153700-factory-meta-moteurs-minichat-plan.md`).
- Reprise : demander à l'agent suivant de **lire ce fichier avant toute action**, puis de commencer par la **Phase 0** (§ 7) — les phases 1 et 2 n'exigent aucune autorisation serveur, la phase 3 exige l'accord explicite de l'opérateur.
- Aucun fichier d'implémentation n'a été créé ni modifié ; seul le répertoire `.vibe/plans/` a été créé. Aucune dépendance installée, aucun test lancé, aucun accès serveur effectué.
- **Statut : Draft — en attente d'approbation. Aucune implémentation démarrée.**

---

## Revision — 2026-12-13 (retour opérateur : les méta-moteurs prennent des slots)

**Décision modifiée.** L'opérateur a précisé la sémantique de quota : les méta-moteurs ne
s'ajoutent pas aux sources, ils **occupent des places dans le quota du niveau** (5 en
Recherche, 15 en Réflexion/Investigation). Exemple validé : si Reddit, Wikipédia et un site
public ont répondu (3 sources), la recherche générale ne complète qu'avec 2 sources.

**Ce que cela change dans le plan**

- § 6.1/§ 7 : la récolte méta est appelée **avant** le passage « recherche générale »
  (et non après), avec `slotBudget = max(1, maxSources - 1)` : les sources méta comptent
  dans `count($pool)`, donc la boucle générale existante
  (`if (count($pool) >= $maxSources) break;`) s'arrête d'elle-même. Un slot reste toujours
  réservé à la recherche générale, pour qu'un moteur méta défaillant ne puisse pas
  monopoliser le quota.
- Nouvelle signature : `ChatMetaEngineRegistry::harvest($queries, $level, $priorityEngines, int $slotBudget)`.
- Les plafonds par moteur (`SiteScopedSearch::RESULTS_PER_CALL = 4`, `MAX_CALLS_PER_TURN = 6`)
  restent des bornes de travail ; c'est `$slotBudget` qui décide de ce qui entre.
- Documentation utilisateur : `dashboard/docs/META_ENGINES.md` (§ « Slots »).

**État d'avancement depuis ce plan** (phases 1 et 2 approuvées par l'opérateur,
implémentation en cours) : factory, `SiteScopedSearch`, moteurs `priority`/`govfr`/`wikipedia`,
`ChatMiddlewareClient::searchBatch()`, intégration `searchWeb()`, `KeyValueKey::ChatMetaEngines`,
câblage `services.yaml`, cases d'admin — écrits ; `lint:container` OK ; tests délégués.

**Confiance révisée : 85/100 (Good)** — la sémantique de quota est désormais explicite et
implémentée ; l'inconnue `site:` (Q1) reste la seule inconnue matérielle.

---

## Revision — 2026-12-13 (Q1 résolue : `site:` vérifié en direct)

**Inspection lecture seule du home-server** (autorisée par l'opérateur), résultats :

- `GET http://127.0.0.1:8888/config?format=json` : **79 moteurs activés**. Les seuls
  moteurs de la catégorie `general`/`web` sont `duckduckgo` et `google cse` ; il n'existe
  **aucun** moteur de liste `wikipedia` ni `reddit` (seuls `arch linux wiki` et
  `nixos wiki`, catégorie IT). Cela confirme par la mesure le commentaire du code
  (`ChatResearchService.php:750-757`) : une préférence par nom de moteur ne peut pas
  faire remonter Wikipédia/Reddit.
- `GET /search?q=site:<domaine>+RSA&format=json` : **`site:` est honoré** —
  `service-public.fr` → 25 résultats tous sur `*.service-public.fr` (dont
  `entreprendre.service-public.fr`, `lannuaire.service-public.fr`), `legifrance.gouv.fr` →
  26 sur `www.legifrance.gouv.fr`, `reddit.com` → 30 sur `www.reddit.com`,
  `fr.wikipedia.org` → 20 sur `fr.wikipedia.org`. Aucun résultat hors domaine.

**Conséquences**

- Phase 1 validée sur le terrain : la configuration `$siteEngines: ''` (tous moteurs) est
  conservée — le filtrage d'hôte rend les moteurs non compatibles inoffensifs.
- Risque n°1 du plan levé. Registre mis à jour : `local-research-searxng`
  (`config.paths: [/opt/local-research-agent/searxng/config]` + règles datées des faits
  vérifiés), `dashboard` (docs + règle méta-moteurs). `validate.sh` : 121 checks OK, PASS.
- Reste à vérifier avant un déploiement prod : l'egress du conteneur `dashboard-prod-php-1`
  vers `fr.wikipedia.org` (non testé : accès public-server non demandé par l'opérateur).
  Dégradation attendue si bloqué : le moteur `wikipedia` renvoie `[]` et journalise, les
  moteurs `site:` (qui passent par le middleware) restent fonctionnels.

**Confiance révisée : 92/100 (High)** — code, intégration et `site:` vérifiés ; seule
inconnue résiduelle, bornée et sans effet de bord : l'egress Wikipédia depuis la prod.

---

## Revision — 2026-12-13 (egress prod vérifié : dernière inconnue levée)

Inspection lecture seule de `public-server` (autorisée par l'opérateur), exécution d'une
sonde PHP **dans** `dashboard-prod-php-1` (aucune modification, aucun fichier écrit sur le
serveur, sonde passée par stdin) :

- `WIKI_OK {"batchcomplete":true,…}` — l'API MediaWiki `fr.wikipedia.org` est joignable
  depuis le conteneur de prod (HTTPS + DNS OK, User-Agent explicite accepté).
- `SERVICEPUBLIC_OK` — `www.service-public.fr` également joignable.

**Conséquences** : le moteur `wikipedia` (appel direct, hors middleware) fonctionnera en
production, et le chemin `site:` via le middleware est déjà prouvé. Plus aucune inconnue
matérielle sur les phases 1 et 2. `docs/META_ENGINES.md` mis à jour (fait daté).

**Reste hors périmètre de ce plan** : phase 3 Reddit (route `/meta` du middleware,
autorisation `server-change` + OAuth), et le paragraphe « sources » de
`docs/API_BACKEND.md` (non touché : fichier en cours de modification par l'opérateur).

**Confiance finale : 95/100 (High).** Déductions : 2 points pour l'absence de mesure
réelle de la qualité des résultats `site:` en conversation (à faire après déploiement sur
le jeu de 5 questions), 3 points pour la phase 3 non réalisée.

---

## Diagnostic 2026-12-13 — pénurie de moteurs généraux dans SearXNG (proposition non appliquée)

**État mesuré** (`GET /config?format=json`, lecture seule, home-server) :

- moteurs `general`/`web` réellement actifs : **`duckduckgo`** (actuellement en
  `CAPTCHA`) et **`google cse`** (`Suspended: too many requests`) — les autres entrées
  `general` de la liste sont des utilitaires (currency, lingva, dictzone, mymemory) ou du
  média (bing/brave images et vidéos) ;
- `brave` et `mwmbl` sont **présents mais désactivés** ; `startpage`, `mojeek`,
  `marginalia`, `presearch`, `searx`, `stract` sont **absents** de cette version, et
  `wikipedia`/`reddit` n'existent pas comme moteurs de liste (d'où les méta-moteurs).

**Toute recherche web du Minichat est donc à la merci de deux scrapers fragiles** : quand
ils tombent, `searchWeb()` renvoie zéro source, méta-moteurs compris (mesuré : questions
« qui a écrit Les Misérables » et « Home Assistant Docker » → 0 résultat).

**Modification proposée** (home-server, skill `server-change`, non appliquée) —
`/opt/local-research-agent/searxng/config/settings.yml`, ajout de deux moteurs
indépendants de DDG/CSE dans la liste `engines:` existante :

```yaml
  - name: brave
    disabled: false
  - name: mwmbl
    disabled: false
  - name: yahoo
    disabled: false
```

Garde-fous : `cp settings.yml settings.yml.bak-20261213` **avant** modification (rollback =
restauration + `docker restart local-research-searxng`) ; `limiter: false` inchangé ;
vérification par `curl '/search?q=test&format=json'` (résultats > 0, `unresponsive_engines`
vide) puis re-mesure des 5 questions. Option supérieure si l'opérateur accepte une clé :
moteur **Brave Search API** (officiel, quota gratuit) au lieu du scraping.

## Revision — 2026-12-14 (Reddit : impasse OAuth, route reconstruite sans identifiants)

**Nouvelle évidence** : la création de l'application OAuth Reddit échoue avec « Max clients
have been reached » sur `reddit.com/prefs/apps`. Reddit a fermé l'accès API en self-service
(Responsible Builder Policy + Data Access Request sur validation, non garantie). Ce n'est pas
un blocage navigateur : Playwright n'y changerait rien, il n'y a pas d'identifiants à obtenir.

**Décision** : la route `GET /reddit` du research-middleware n'utilise plus d'OAuth. Elle
combine deux sources ouvertes — SearXNG comme index (`site:reddit.com`, seuls les chemins
`/r/<sub>/comments/<id>` sont retenus) et l'archive publique Arctic Shift
(`/api/posts/ids`, `ARCTIC_SHIFT_URL` surchargeable) pour le selftext, le score et le nombre
de commentaires. Un fil absent de l'archive garde l'extrait du moteur (`origin=searxng`) ;
`502` seulement si SearXNG échoue. `REDDIT_CLIENT_ID`/`_SECRET`/`_USER_AGENT`, le cache de
jeton et le cas 401 disparaissent. Côté dashboard, `RedditMetaEngine` garde son contrat
(titre, sous-reddit, score, activité, texte) : seuls le libellé et les docblocks changent, et
la branche 503 de `ChatMiddlewareClient::reddit()` est supprimée (plus de configuration
possible ni nécessaire).

**Chemins écartés par la mesure (home-server, 2026-12-14)** : `.json` non authentifié = 403
(même IP résidentielle) ; page HTML = 0 caractère pour trafilatura ; `/search.rss` = 404 puis
429 ; `api.pullpush.io` = injoignable ; `subreddit=all&query=` sur Arctic Shift = timeout ;
instances redlib publiques = 429/410/502 sauf `safereddit.com` (200 mais HTML à parser, donc
dépendance fragile).

**Vérifié** : 26 tests middleware verts (4 cas Reddit réécrits), service `active`, `/health`
200, `/reddit?q=home assistant thermostat` = 200 avec 3 fils enrichis (`score 21/26/3`,
`comments 92/54/26`, selftext ≤ 800 car.), archive froide 1,5 s / chaude 0,07 s, et le même
appel depuis `dashboard-prod-php-1` = HTTP 200 (tunnel + Bearer OK) ; dashboard : 18 tests
`tests/Service/Chat/MetaEngine`, 200 tests `tests/Service/Chat`, `lint:container` OK ;
`registry/validate.sh` = PASS.

**Confiance** : 88/100 (Good). Compréhension du code 36/40 ; vérification externe 26/30
(politique Reddit confirmée par plusieurs sources, aucune doc officielle stable sur les
quotas Arctic Shift, qui sont dynamiques) ; cohérence design/validation 18/20 ; incertitude
résiduelle 8/10 — reste non vérifié un tour de chat complet avec sources Reddit, puisque le
moteur n'est pas encore dans l'image de prod (commit dashboard local, non poussé) ; l'archive
tierce peut limiter ou disparaître, auquel cas le repli est l'extrait SearXNG.
