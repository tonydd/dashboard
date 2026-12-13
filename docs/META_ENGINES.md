# Méta-moteurs de recherche du Minichat

Sources de résultats spécialisées disponibles pour le pipeline de recherche des modes
mode local fusionné — ex-niveaux Recherche / Réflexion / Investigation (`ChatResearchService::searchWeb()`), **sans aucun
appel LLM** : elles ne coûtent pas de jetons, seulement de la latence. **Rien n'est
lancé automatiquement** : c'est le LLM local qui choisit, tour par tour, lesquels
interroger et avec quelle requête dédiée. Un tour sans moteur choisi ne fait aucun
appel de domaine — le comportement par défaut est « rien d'automatique ».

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
   `{"queries": [...], "shopping": [...], "meta": {"<identifiant d'outil>": "<requête dédiée>"}}`.
   Le bloc `{meta_tools}` du prompt système liste les moteurs autorisés pour le mode
   (libellé + description), construit par `ChatResearchService::metaToolsPrompt()` à
   partir de `ChatMetaEngineRegistry::available()`. Le prompt impose : outil absent de
   l'objet = non interrogé, requête courte et autonome (pas la question recopiée),
   trois outils au maximum.
2. **Évaluation des tours suivants** (`ChatLocalPipelineService::assess()`, prompt
   `DEFAULT_ASSESSMENT_PROMPT`) : la clé `"meta"` est acceptée avec la décision
   `"research_more"` uniquement — sans tour suivant, aucune source spécialisée ne
   servirait.

**Parsing** (`ChatResearchService::metaSelection()`) : accepte l'objet `{id: requête}`
(forme demandée) ou une liste d'identifiants (repli d'un petit modèle — la requête
dédiée est alors la première requête web planifiée du tour). Un identifiant inconnu,
un moteur non autorisé pour le mode ou une requête vide sont ignorés ; plafond
`MAX_META_ENGINES = 3` moteurs par tour (`ChatResearchService`).

**Repli** : aucune clé `"meta"`, registre vide pour le mode, ou planification en échec
(repli sur la question brute) ⇒ aucun appel de méta-moteur. Le contrat de code est
`ChatMetaEngineRegistry::harvest(array $selection /* id => requête */, ChatMessageLevel, array $priorityEngines, int $slotBudget)` ;
côté moteur, `ChatMetaEngineInterface::harvest(string $query, ChatMessageLevel, array $priorityEngines)`
reçoit la requête dédiée choisie par le LLM.

## Slots : les méta-moteurs ne noient pas le modèle

Les sources méta **prennent des places dans le quota du niveau**, elles ne s'y ajoutent
pas. Le quota est de 15 sources en mode local (fusion des anciens niveaux Recherche et Réflexion/Investigation) ; le
budget laissé aux méta-moteurs est `max(1, quota - 1)`, donc **un slot reste toujours
réservé à la recherche web générale** — ce budget ne s'applique qu'aux moteurs
effectivement choisis par le LLM :

> Recherche (5 sources) : Reddit, Wikipédia et un site public répondent → 3 sources méta,
> la recherche générale complète avec 2 sources.

Conséquences : le bloc « sources » envoyé au modèle reste borné par
`SOURCES_BLOCK_MAX_CHARS` (12 000 en Recherche, 24 000 en Réflexion), et `cache_prompt`
n'est pas invalidé (aucun prompt système n'est modifié).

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
   L'ordre de la liste décide qui remplit le quota en premier, et l'ordre de présentation
   au modèle dans `{meta_tools}`.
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
  pro (Mistral, qui a sa propre recherche).
- Le choix des outils reste une décision de modèle : un petit modèle peut omettre un
  outil pertinent (rien n'est lancé) ou en demander un inutile ; `metaSelection()`
  n'interprète pas l'intention, il filtre identifiants et requêtes vides. Un moteur
  autorisé mais jamais choisi par le modèle ne produira donc jamais de source.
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
