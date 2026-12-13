# Méta-moteurs de recherche du Minichat

Sources de résultats spécialisées, branchées sur le pipeline de recherche des modes
Recherche / Réflexion / Investigation (`ChatResearchService::searchWeb()`), **sans aucun
appel LLM** : elles ne coûtent pas de jetons, seulement de la latence.

Code : `symfony/src/Service/Chat/MetaEngine/`.

## Pourquoi

Les « sources prioritaires » (`chat_priority_engines`, onglet « Sources » du client) ne
sont pas un paramètre du moteur de recherche : le paramètre `engines` de SearXNG ne
connaît que des **noms de moteurs**, pas des domaines. Une entrée `service-public.fr` ne
forçait donc aucune requête vers ce domaine — elle ne faisait que re-trier des résultats
déjà trouvés. D'où l'impression que ces sources ne remontent jamais.

Les méta-moteurs rendent la priorité **effective** en interrogeant le domaine lui-même
(`site:<domaine> <requête>` transmis à SearXNG), ou une API dédiée quand elle existe.

## Les moteurs

| id | Ce qu'il fait | Configuration |
|---|---|---|
| `priority` | une requête restreinte **au premier domaine prioritaire** de l'onglet « Sources » qui ne soit pas déjà couvert par un moteur dédié (ni `wikipedia.org`, ni un domaine `govfr`) | aucune : reprend `chat_priority_engines` |
| `govfr` | sites publics français : `service-public.fr` en premier (puis `legifrance.gouv.fr`, `urssaf.fr`, `impots.gouv.fr`, `ameli.fr`, `data.gouv.fr` — un seul par tour) | code (`GovFrMetaEngine::DOMAINS`) |
| `wikipedia` | API MediaWiki `fr.wikipedia.org` (`action=query&list=search`), 3 résultats | code |

**Un seul domaine par moteur et par tour.** Mesuré le 2026-12-13 : avec trois domaines
par moteur, les deux seuls moteurs généraux de l'instance (`duckduckgo` → CAPTCHA,
`google cse` → « Suspended: too many requests ») saturent, et la recherche générale
elle-même se dégrade. Le quota de sources, lui, est toujours respecté par la registry.

Tous produisent des sources au format habituel `{title, url, content}` : la trame SSE
`links`, la persistance `chat_message.sources` et l'affichage des clients ne changent pas.

## Slots : les méta-moteurs ne noient pas le modèle

Les sources méta **prennent des places dans le quota du niveau**, elles ne s'y ajoutent
pas. Le quota est de 5 sources en Recherche et de 15 en Réflexion/Investigation ; le
budget laissé aux méta-moteurs est `max(1, quota - 1)`, donc **un slot reste toujours
réservé à la recherche web générale** :

> Recherche (5 sources) : Reddit, Wikipédia et un site public répondent → 3 sources méta,
> la recherche générale complète avec 2 sources.

Conséquences : le bloc « sources » envoyé au modèle reste borné par
`SOURCES_BLOCK_MAX_CHARS` (12 000 en Recherche, 24 000 en Réflexion), et `cache_prompt`
n'est pas invalidé (aucun prompt système n'est modifié).

## Coût et latence

- **0 jeton** : aucun appel `/v1/chat/completions` n'est ajouté.
- Les requêtes de domaine partent **en parallèle** (`ChatMiddlewareClient::searchBatch()`)
  avec un timeout de 6 s ; au-delà, le méta-moteur est ignoré pour ce tour.
- Cache 30 min (`cache.app`) sur chaque couple domaine/requête et sur Wikipédia : une
  question proche ne repart pas sur le réseau.
- Un moteur en échec (HTTP, 429, JSON invalide) est journalisé en `warning` et ignoré : la
  recherche générale n'est jamais impactée.

## Activation (admin « Chat IA »)

`/ornithorynque/chat-ia`, section « Méta-moteurs de recherche par mode » : un jeu de cases
par moteur et par mode (Recherche, Réflexion, Investigation, Assistant). Stockage :
`KeyValue` `chat_meta_engines`, effet au prochain échange, sans redémarrage.
Assistant (boucle d'outils) n'utilise pas la recherche web : ses cases sont sans effet.

## Ajouter un moteur

1. Créer une classe dans `src/Service/Chat/MetaEngine/` implémentant
   `ChatMetaEngineInterface` (`id()`, `label()`, `harvest()`).
2. Pour une recherche restreinte à des domaines, réutiliser `SiteScopedSearch::search()`
   (parallélisme, cache et filtrage d'hôte déjà en place).
3. Déclarer l'instance dans la liste ordonnée de
   `App\Service\Chat\MetaEngine\ChatMetaEngineRegistry` (`config/services.yaml`).
   L'ordre de la liste décide qui remplit le quota en premier.
4. Ajouter un cas dans `tests/Service/Chat/MetaEngine/ChatMetaEngineRegistryTest.php`.

## Limites connues

- `site:` n'est pas une syntaxe SearXNG : elle est relayée aux moteurs activés qui la
  supportent. **Vérifié le 2026-12-13** sur l'instance du home-server (79 moteurs
  activés, `GET http://127.0.0.1:8888/config?format=json`) : les seuls moteurs de la
  catégorie `general`/`web` sont `duckduckgo` et `google cse`, il n'existe **aucun** moteur
  de liste `wikipedia` ni `reddit` — d'où l'inutilité d'une préférence par nom de moteur
  pour ces deux sources. `site:` est bien honoré : `site:service-public.fr`,
  `site:legifrance.gouv.fr`, `site:reddit.com` et `site:fr.wikipedia.org` renvoient tous
  des résultats sur le domaine demandé. `SiteScopedSearch::$siteEngines` (variable
  `siteEngines` dans `config/services.yaml`) permet de restreindre les moteurs interrogés ;
  vide = tous, le filtrage d'hôte rendant les autres inoffensifs.
- Le `settings.yml` de l'instance n'est pas versionné (`local-research-searxng.config.paths`
  pointe désormais vers `/opt/local-research-agent/searxng/config` dans le registre) :
  toute modification d'engines y reste invisible sans un `curl /config?format=json`.
- Reddit n'est pas encore couvert : son API exige OAuth et bloque les IP de datacenter,
  donc l'appel doit partir du home-server (route dédiée du research-middleware, même
  modèle que `/shopping`). Voir le plan `.vibe/plans/20261213-153700-factory-meta-moteurs-minichat-plan.md`.
- Les moteurs ne sont pas utilisés en mode Assistant (`ChatToolLoopService`) ni en mode
  pro (Mistral, qui a sa propre recherche).
- **Vérifié le 2026-12-13** : le conteneur de prod `dashboard-prod-php-1` (public-server)
  atteint bien `fr.wikipedia.org` (API MediaWiki) et `www.service-public.fr` en HTTPS — le
  moteur `wikipedia`, qui appelle l'API en direct sans passer par le middleware, est donc
  opérationnel en production.
