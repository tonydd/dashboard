# Méta-moteurs de recherche du Minichat

Sources de résultats spécialisées disponibles pour le pipeline de recherche du mode
local fusionné — ex-niveaux Recherche / Réflexion / Investigation (`ChatResearchService::searchWeb()`), **sans aucun
appel LLM** : elles ne coûtent pas de jetons, seulement de la latence. **Rien n'est
lancé automatiquement** : c'est le LLM local qui choisit, tour par tour, lesquels
interroger, avec quelle requête dédiée et pour combien des **cinq sources** du message
(voir « Slots » ci-dessous). Un tour sans moteur choisi ne fait aucun appel de domaine —
le comportement par défaut est « rien d'automatique ».

Code : `symfony/src/Service/Chat/MetaEngine/`.

## Pourquoi

Les « sources prioritaires » (`chat_priority_engines`, onglet « Sources » du client) ne
sont pas un paramètre du moteur de recherche : le paramètre `engines` de SearXNG ne
connaît que des **noms de moteurs**, pas des domaines. Une entrée `service-public.fr` ne
forçait donc aucune requête vers ce domaine — elle ne faisait que re-trier des résultats
déjà trouvés. D'où l'impression que ces sources ne remontent jamais.

Les méta-moteurs rendent la priorité **effective** en interrogeant le domaine lui-même
(`site:<domaine> <requête>` transmis à SearXNG), ou une API dédiée quand elle existe.
Initialement branchés inconditionnellement sur `searchWeb()`, ils sont désormais
**proposés au modèle** : la planification (et l'évaluation des tours suivants) décident
s'ils servent la question, cf. « Le LLM choisit les moteurs » ci-dessous.

## Les moteurs

| id | Ce qu'il fait | Quand le modèle le choisit | Configuration |
|---|---|---|---|
| `priority` | une requête restreinte **au premier domaine prioritaire** de l'onglet « Sources » qui ne soit pas déjà couvert par un moteur dédié (ni `wikipedia.org`, ni un domaine `govfr`) | la question vise spécifiquement ce site configuré | aucune : reprend `chat_priority_engines` |
| `govfr` | sites publics français : `service-public.fr` en premier (puis `legifrance.gouv.fr`, `urssaf.fr`, `impots.gouv.fr`, `ameli.fr`, `data.gouv.fr` — un seul par tour) | procédures administratives, droit, fiscalité, santé en France | code (`GovFrMetaEngine::DOMAINS`) |
| `reddit` | route `/reddit` du research-middleware : SearXNG sert d'index (`site:reddit.com`), l'archive publique **Arctic Shift** fournit titre, sous-reddit, score, activité et **texte du post** | avis, retours d'expérience, problèmes vécus, comparaisons de matériel ou de logiciels | aucune (route surchargeable par `ARCTIC_SHIFT_URL` dans `/etc/local-research-middleware.env`) |
| `wikipedia` | API MediaWiki `fr.wikipedia.org` (`action=query&list=search`), 3 résultats | définitions, notions générales, contexte encyclopédique et dates | code |

Les libellés « quand le modèle le choisit » ci-dessus sont les `description()` des
moteurs (une phrase par outil, en français) : c'est exactement ce que le LLM voit dans
le prompt, cf. `ChatMetaEngineInterface::description()`.

**Un seul domaine par moteur et par tour.** Mesuré le 2026-12-13 : avec trois domaines
par moteur, les deux seuls moteurs généraux de l'instance (`duckduckgo` → CAPTCHA,
`google cse` → « Suspended: too many requests ») saturent, et la recherche générale
elle-même se dégrade. Le quota de sources, lui, est toujours respecté par la registry.

Tous produisent des sources au format habituel `{title, url, content}` : la trame SSE
`links`, la persistance `chat_message.sources` et l'affichage des clients ne changent pas.

## Le LLM choisit les moteurs

Deux décisions successives, avec la même liste d'outils :

1. **Planification** (`ChatResearchService::planQueries()`, profil interne « fast ») :
   l'objet JSON demandé est désormais
   `{"queries": [...], "shopping": [...], "meta": {"<identifiant d'outil>": {"query": "<requête dédiée>", "slots": 2}}}`.
   Le bloc `{meta_tools}` du prompt système liste les outils autorisés pour le mode
   (libellé + description) — moteurs de `ChatMetaEngineRegistry::available()` **plus
   l'outil `searxng`**, la recherche web générale — et le quota `{meta_slots}` du niveau.
   Le prompt impose : outil absent de l'objet = non interrogé, requête courte et
   autonome (pas la question recopiée), somme des `slots` ≤ `{meta_slots}`, slots non
   attribués rendus à la recherche web générale.
   La décision de chercher ou non suit le **besoin réel d'information externe** : une
   relance qui exploite les résultats déjà présents dans la conversation (précision,
   comparaison, choix entre les options déjà trouvées) ne déclenche pas de recherche ;
   une demande d'information nouvelle, récente ou vérifiable en déclenche une ; le doute
   seul ne provoque pas de recherche. Ne pas répéter une recherche déjà faite : ne
   cibler que ce qui manque encore.
   Deux règles impératives complètent les deux prompts de planification (première
   question et relance) : décomposer une demande comparative ou technique en
   **dimensions documentaires** avec une requête ciblée par dimension (une requête
   générale unique ramène des listes de recommandations sans mesure), et conserver les
   **contraintes chiffrées et techniques** de la demande dans les requêtes (taille,
   catégorie, période, matériel, environnement d'exécution — une demande sur des
   appareils « de 4 à 8 kW » doit donner des requêtes où figure cette plage).
   `"queries"` accepte **0 à 5** requêtes : une liste vide (avec `"shopping"` vide et
   aucun outil retenu) est une **décision de ne pas chercher**, pas une erreur — la
   planification le renvoie aussi sur la première question d'une conversation, et le
   pipeline répond alors directement (`ChatLocalPipelineService::directAnswer()`) sans
   recherche, sans évaluation et sans rédacteur de recherche. Sur une relance sans
   nouvelle recherche, la synthèse reçoit un bloc « SOURCES DES RECHERCHES PRÉCÉDENTES »
   (provenance uniquement, extraits non retransmis) listant les sources persistées de la
   dernière réponse assistant (`ChatResearchService::priorSources()`) : les sources
   précédentes sont réutilisées sans re-recherche et sans être traitées comme des preuves
   fraîches. Le plan porte cette
   décision dans sa clé `decision` (`ChatResearchService::DECISION_NO_SEARCH`,
   `DECISION_GENERAL_SEARCH`, `DECISION_SHOPPING_SEARCH`,
   `DECISION_SPECIALIZED_SEARCH`, `DECISION_INVALID`) : une sortie inexploitable vaut
   `invalid_generator_output` et **conserve** le repli sur la question brute, si bien
   qu'une erreur de génération ne supprime jamais une recherche nécessaire.
2. **Évaluation des tours suivants** (`ChatLocalPipelineService::assess()`, prompt
   `DEFAULT_ASSESSMENT_PROMPT`) : l'évaluateur **décompose la question en dimensions
   factuelles** et pèse chaque source à son niveau réel d'exploitation — une source
   « page non consultée : référence seule » ou un extrait hors sujet n'apporte **aucune
   preuve** ; un extrait généraliste ne prouve aucune mesure précise ; un benchmark
   d'un autre modèle ou matériel n'est pas transposable sans le dire. La décision
   `"answer"` exige que **chaque dimension essentielle** soit couverte par au moins un
   extrait pertinent (références non consultées et extraits généralistes ne suffisent
   jamais, contraintes chiffrées comprises) ; `"research_more"` cible précisément les
   dimensions manquantes sans répéter les requêtes déjà effectuées ; `"ask_user"` est
   réservé aux éléments qu'aucune recherche web ne peut fournir — jamais à une
   information technique cherchable. Le `"reason"` décrit la couverture dimension par
   dimension, et un champ `coverage` optionnel
   `{"covered": [...], "partial": [...], "missing": [...]}` accompagne le JSON
   (parsing tolérant : son absence est acceptée). La clé `"meta"` est acceptée avec la
   décision `"research_more"` uniquement — sans tour suivant, aucune source spécialisée ne
   servirait. Le budget de génération de l'évaluation suit : `ASSESSMENT_MAX_TOKENS`
   est passé de 800 à **1000** pour loger les listes de `coverage` — valeur
   indicative seulement : le profil middleware `local` (4096) remplace le
   `max_tokens` envoyé par le dashboard (invariant 2026-12-15, contrat
   `dashboard--middleware-bridge--research-middleware--tunnel`), la constante ne
   borne donc pas la génération réelle. Les métriques de
   trace (`assessment_decisions`, `coverage_missing`, `assessment_invalid`,
   `sources_total`, `sources_fetched`) sont journalisées en une ligne d'info par
   génération, sans contenu personnel (détail : `logTrace()`).

**Parsing** (`ChatResearchService::metaSelection()`) : accepte l'objet
`{id: {"query": …, "slots": n}}` (forme demandée) et ses replis de petit modèle — une
chaîne (requête dédiée, un slot), un entier (n slots, la requête dédiée étant alors la
première requête web planifiée du tour), ou une liste d'identifiants. Un identifiant
inconnu, un moteur non autorisé pour le mode, une requête vide ou un nombre de slots nul
sont ignorés ; les `slots` sont bornés au quota du niveau. Aucun plafond de nombre
d'outils : c'est `ChatResearchService::allocateSlots()` qui répartit le quota
(cf. ci-dessous).

**Repli** : aucune clé `"meta"`, registre vide pour le mode, ou planification en échec
(repli sur la question brute) ⇒ aucun appel de méta-moteur. Le contrat de code est
`ChatMetaEngineRegistry::harvest(array $selection /* id => requête */, ChatMessageLevel, array $priorityEngines, array $slots /* id => slots */)` ;
côté moteur, `ChatMetaEngineInterface::harvest(string $query, ChatMessageLevel, array $priorityEngines)`
reçoit la requête dédiée choisie par le LLM, et la registry ne retient que le nombre de
sources attribué par `allocateSlots()`.

## Slots : cinq sources, réparties par le LLM

Le mode local rend **cinq sources au maximum** (`ChatResearchService::MAX_SOURCES_LOCAL`),
et toutes les couches y prennent des places : offres shopping, sources des moteurs
spécialisés et recherche web générale. C'est le LLM qui répartit ce quota, outil par
outil, dans la clé `"meta"` de sa planification (voir `allocateSlots()`) :

- `{"wikipedia": {"query": "…", "slots": 2}, "reddit": {"query": "…", "slots": 1}, "searxng": {"slots": 2}}`
  → 2 sources Wikipédia, 1 Reddit, 2 pages web générales ; la registry ne rend jamais plus
  de sources qu'un moteur n'a de slots.
- `searxng` n'est pas un méta-moteur : c'est la recherche web générale, qui concourt aux
  mêmes slots (elle n'a pas besoin de requête, ses `queries` sont celles de la
  planification).
- Sans part explicite pour `searxng`, **un slot lui reste réservé** et les slots qu'un
  outil n'a pas consommés (échec, peu de résultats) lui reviennent : le quota sert.
- Les niveaux de recherche historiques (`standard`, `deep`, `research`, rejoués par la
  distillation) gardent 5 et 15 sources ; `{meta_slots}` le leur indique.

Conséquences : le bloc « sources » envoyé au modèle reste borné par
`SOURCES_BLOCK_MAX_CHARS` (24 000 pour `local`, `deep` et `research`, 12 000 pour
`standard` — niveaux historiques), le pipeline local
plafonne en plus les nouvelles sources par tour (`MAX_SOURCES_PER_TURN = 3`) pour garder
de la place à un tour de recoupement, et `cache_prompt` n'est pas invalidé (aucun prompt
système n'est modifié : `{meta_slots}` est constant par mode).

## Coût et latence

- **0 jeton** : aucun appel `/v1/chat/completions` n'est ajouté — le choix des outils
  voyage dans le JSON déjà produit par la planification et l'évaluation.
- Un tour où le modèle n'a choisi **aucun** méta-moteur ne fait **aucun appel de
  domaine** : seules les requêtes web générales partent.
- Les requêtes de domaine partent **en parallèle** (`ChatMiddlewareClient::searchBatch()`)
  avec un timeout de 6 s ; au-delà, le méta-moteur est ignoré pour ce tour.
- Cache à deux étages : `cache.app` 30 min par couple domaine/requête (Symfony), et
  cache sqlite durable côté middleware pour toute requête `site:` (24 h, `SCOPED_SEARCH_CACHE_TTL`)
  et pour chaque fil Reddit (30 j) — une question déjà posée ne repart pas sur le réseau,
  même après un redémarrage.
- Wikipédia passe par l'API MediaWiki en direct (hors middleware) : son cache `cache.app`
  est porté à 7 jours (604 800 s). Un cache sqlite équivalent supposerait une route dédiée
  du middleware.
- Un moteur en échec (HTTP, 429, JSON invalide) est journalisé en `warning` et ignoré : la
  recherche générale n'est jamais impactée.

## Autorisation par mode (admin « Chat IA »)

`/ornithorynque/chat-ia`, section « Méta-moteurs de recherche par mode » : les cases par
moteur et par mode (`local`, `assistant`) sont désormais une **autorisation**, plus un
lancement automatique — un moteur décoché n'est pas proposé au modèle dans le bloc
`{meta_tools}` et ne peut pas être sélectionné. Stockage :
`KeyValue` `chat_meta_engines`, effet au prochain échange, sans redémarrage.
Assistant (boucle d'outils) n'utilise pas la recherche web : ses cases sont sans effet.

## Ajouter un moteur

1. Créer une classe dans `src/Service/Chat/MetaEngine/` implémentant
   `ChatMetaEngineInterface` (`id()`, `label()`, `description()`,
   `harvest(string $query, ChatMessageLevel, array $priorityEngines)`). La
   `description()` (une phrase : ce que couvre l'outil, quand le choisir) est ce que le
   LLM lit pour décider de l'utiliser — soignée, elle conditionne la sélection.
2. Pour une recherche restreinte à des domaines, réutiliser `SiteScopedSearch::search()`
   (parallélisme, cache et filtrage d'hôte déjà en place).
3. Déclarer l'instance dans la liste ordonnée de
   `App\Service\Chat\MetaEngine\ChatMetaEngineRegistry` (`config/services.yaml`).
   L'ordre de la liste décide de l'ordre de présentation au modèle dans `{meta_tools}` et
   de l'alternance quand plusieurs moteurs ont des slots (un tour par moteur).
4. Ajouter un cas dans `tests/Service/Chat/MetaEngine/ChatMetaEngineRegistryTest.php`.

## Limites connues

- `site:` n'est pas une syntaxe SearXNG : elle est relayée aux moteurs activés qui la
  supportent. **Vérifié le 2026-12-13** sur l'instance du home-server
  (`GET http://127.0.0.1:8888/config?format=json`) : il n'existe **aucun** moteur de liste
  `wikipedia` ni `reddit` — d'où l'inutilité d'une préférence par nom de moteur pour ces
  deux sources. Les moteurs généraux sont `duckduckgo`, `google cse`, `brave`, `mwmbl` et
  `yahoo` (les trois derniers activés le 2026-12-13 : les deux premiers suffisaient à
  saturer la recherche et à la rendre vide). `site:` est honoré, mais certains moteurs
  l'ignorent et renvoient du hors-domaine : `SiteScopedSearch` filtre sur l'hôte.
  `SiteScopedSearch::$siteEngines` (variable `siteEngines` dans `config/services.yaml`)
  permet de restreindre les moteurs interrogés ; vide = tous.
- Le `settings.yml` de l'instance n'est pas versionné (`local-research-searxng.config.paths`
  pointe vers `/opt/local-research-agent/searxng/config` dans le registre, snapshot masqué
  dans `infra/home-server/`) : toute modification d'engines y reste invisible sans un
  `curl /config?format=json`, et SearXNG ne relit ses moteurs qu'au redémarrage.
- Les moteurs ne sont pas utilisés en mode Assistant (`ChatToolLoopService`) ni en mode
  pro : l'appel Mistral n'emporte aucun outil de recherche — `MistralApiClient::chatStream()`
  envoie une complétion simple, sans paramètre de recherche ni de raisonnement.
- Le choix des outils reste une décision de modèle : un petit modèle peut omettre un
  outil pertinent (rien n'est lancé), en demander un inutile, ou répartir ses slots de
  façon déséquilibrée ; `metaSelection()` n'interprète pas l'intention, il filtre
  identifiants, requêtes vides et slots nuls. Un moteur autorisé mais jamais choisi par
  le modèle ne produira donc jamais de source, et une part mal placée réduit le nombre de
  sources du message (le quota ne peut pas être dépassé).
- Reddit passe par une route dédiée du middleware (`GET /reddit`) qui ne demande
  **aucune authentification Reddit** : SearXNG y cherche `site:reddit.com <q>` (il ne sert
  que d'index, seuls les chemins `/r/<sub>/comments/<id>` sont retenus), puis Arctic Shift
  (`/api/posts/ids`) fournit le selftext, le score et le nombre de commentaires. Un fil
  absent de l'archive garde l'extrait du moteur (`origin: searxng`), donc un `200` même en
  archive partielle ; `502` seulement si SearXNG répond en erreur.
  Pourquoi pas l'API Reddit : `.json` non authentifié = **403** même depuis l'IP
  résidentielle du home-server, page HTML = **0** caractère exploitable pour trafilatura
  (mesuré le 2026-12-13), et Reddit a fermé la création d'applications OAuth en
  self-service (« Max clients have been reached », décembre 2026) — il n'existe plus de
  chemin d'identifiants à obtenir.
- **Mesuré le 2026-12-14** sur home-server : `/reddit?q=home assistant thermostat` →
  `200`, 3 fils enrichis en 0,07 s (cache Arctic) à 1,5 s (archive froide) après ~1 s de
  recherche SearXNG, score et selftext présents.
- **Vérifié le 2026-12-13** : le conteneur de prod `dashboard-prod-php-1` (public-server)
  atteint bien `fr.wikipedia.org` (API MediaWiki) et `www.service-public.fr` en HTTPS — le
  moteur `wikipedia`, qui appelle l'API en direct sans passer par le middleware, est donc
  opérationnel en production.
