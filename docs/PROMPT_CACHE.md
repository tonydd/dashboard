# Prompts LLM locaux et cache KV — règle de construction

Date : 2026-12-12. Statut : **règle applicable**, vérifiée par un test (voir plus bas).
Public : toute personne qui écrit ou modifie un prompt envoyé au LLM local (llama.cpp / LFM3).

## Pourquoi

Le backend local réemploie le cache KV du **plus long préfixe identique octet pour octet** entre deux
requêtes. Tout contenu qui change tôt dans la séquence invalide tout ce qui le suit : la génération
recalcule alors le prompt entier (≈ 13 ms par jeton sur CPU). À l'inverse, un préfixe stable fait passer
une relance de plusieurs dizaines de secondes à quelques dizaines de millisecondes.

Conséquence directe : **ce qui varie d'une requête à l'autre ne doit pas se trouver dans le prompt
système**, mais après le dernier bloc stable — c'est-à-dire en fin du message `user` courant.

## Les cinq règles

1. **System prompt constant par mode.** Un mode = une constante de prompt. Aucune valeur dépendant du
   tour, de la conversation, de l'horloge ou de l'utilisateur dans le `system`.
2. **Le variable va en fin de message `user`.** Question courante, extraits de sources, tour de
   recherche, règle de longueur, mémoire pertinente : tous en fin du dernier message `user`, avec un
   libellé explicite en majuscules quand l'information doit faire autorité (« LONGUEUR DE RÉPONSE
   IMPÉRATIVE : … », « SOUVENIRS DE CONVERSATIONS PASSÉES (contexte personnel …) : … »).
3. **Ce qui change rarement peut rester dans le `system`**, en le sachant : liste d'outils
   (`{tools}`), sources prioritaires (`{preferred_sources}`), méta-moteurs de recherche
   autorisés (`{meta_tools}`) et quota de sources du niveau (`{meta_slots}`, prompts de
   planification et d'évaluation — 5 en local, 15 pour les niveaux historiques), langue. Un
   changement de configuration admin invalide le cache **une fois** : acceptable.
   Le profil utilisateur reste dans le `system`, derrière la constante du mode
   (`tout consommateur du middleware (complétions office)::buildSynthesis()` comme `build()`/`buildPro()`), mais **sa portée dépend de
   l'appel** (`App\Enum\ChatContextScope`, 2026-12-14) : depuis la consolidation nocturne
   (`ChatDailyProfileService`, 04:30 Europe/Paris) il ne change qu'une fois par nuit, donc il appartient
   au préfixe réutilisé par le cache KV — le remettre en fin de message `user` coûtait sa réévaluation
   (≈ 600 jetons, de l'ordre de plusieurs secondes sur CPU) à chaque tour.
   - `Full` : profil complet + mémoire pertinente — modes conversationnels (`build()`, `buildPro()`,
     réponse finale du mode `assistant`), où la réponse est personnalisée.
   - `Relevant` : **rédacteur** du pipeline de recherche (`ChatLocalPipelineService::buildSynthesis()`,
     clarification, `ChatResearchService::buildSynthesisMessages()`) — uniquement les lignes du profil
     qui partagent un mot significatif avec la question, les requêtes du tour et les titres des sources
     retenues (plafond `ChatMemoryService::PROFILE_RELEVANT_MAX_CHARS`, 800 caractères), et rien du tout
     si aucune ligne ne correspond. Le `system` du rédacteur varie donc d'une question à l'autre : c'est
     accepté parce que la synthèse n'est appelée qu'une fois par message (aucun préfixe à réemployer
     entre deux tours), et cela supprime jusqu'à 2400 caractères de contexte personnel par appel.
   - `None` : **évaluateur de suffisance** (`ChatLocalPipelineService::assess()`) — ni profil ni mémoire.
     Son `system` reste identique d'un tour à l'autre, donc réutilisable par le cache KV, et il juge la
     qualité documentaire des sources, pas la situation de l'utilisateur.
   La mémoire, elle, dépend de la question courante : elle reste en fin du dernier message `user`
   (règle 2). Le job nocturne a lui aussi un `system` constant (aucun placeholder) ; son contenu
   variable (profil courant, condensé de la journée, extraits de conversations demandés
   `{"read": [ids]}`) est dans le message `user`.
4. **`cache_prompt: true` explicite** dans tout payload vers le middleware local
   (`ChatMiddlewareClient::chat()` / `chatStream()`). Ne pas dépendre du défaut du serveur. Un seul
   slot côté backend : pas d'`id_slot`.
5. **Un nouveau mode = une ligne d'inventaire + un test.** Ajouter le mode au tableau de
   `~/Workspace/architecture/docs/audits/kv-cache-appels-inventaire.md` et lui donner un test de
   stabilité du `system`.

## Le bloc de contexte injecté

Un bloc d'instructions permanent, installé côté middleware (son producteur, la
distillation nocturne, a été retiré le 2026-12-15 ; le bloc installé reste
injecté tel quel), est injecté en **tête du message `system`**, avant les
règles du mode, sous la forme d'un bloc délimité :

```
<injected-context version="vN" sha256="…12car…">
…contenu byte-stable…
</injected-context>
<system prompt existant du mode, inchangé>
```

Règles associées :

- **Le bloc est une constante sans placeholder** : une fois écrit, son contenu
  est stable octet pour octet ; tout le dynamique reste en fin du message
  `user` (règles 1 et 2 ci-dessus). Le bloc est donc accepté par le test de
  stabilité comme une constante, sans entrée de liste blanche.
- **Version + empreinte** : le nom du fichier (`context-draft-vN-<sha256>.md`)
  porte version et hash du contenu ; le hash du bloc injecté est l'identifiant
  de l'invalidation KV — un changement de contenu invalide le cache **une
  seule fois** (règle 3), jamais tour par tour.
- **Installation automatique** : le brouillon de la nuit est poussé vers
  home-server puis installé sur `/var/lib/server-home-inference-stack/context/current.md`
  (fail-closed : un brouillon invalide laisse la version en place, la
  précédente restant dans `current.md.bak`). Le middleware relit le fichier au
  changement de mtime ; l'empreinte installée est consultable en lecture seule
  dans la page d'admin « Chat IA » (`GET /context`).
- Rien entre le bloc et le `system` du mode, rien avant le bloc.

## Ce que le test refuse

`symfony/tests/Service/Chat/.php` échoue si :

- une constante de prompt (`*PROMPT*`) contient un placeholder absent de sa liste blanche par fichier
  (`{\w+}`) — en ajouter est donc un choix explicite, à justifier en commentaire ;
- `{turn}`, `{min_turns}` ou `{length_rule}` réapparaissent dans une constante de prompt.

## Mesure à l'exécution

Chaque génération locale journalise son taux de réemploi, lu dans
`usage.prompt_tokens_details.cached_tokens` renvoyé par llama.cpp :

```
llama KV cache: 336/400 prompt tokens reused
```

Une valeur qui ne remonte pas d'un tour à l'autre d'une même conversation signale une divergence du
préfixe. Le champ `cached_tokens` est aussi exposé dans l'événement `usage` du flux SSE
(`ChatMiddlewareClient`), donc disponible côté client.

## Avant de livrer

```bash
# tests ciblés des prompts (docker compose, depuis la racine du dépôt)
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter "PromptCacheStabilityTest|ChatContextBuilderTest|ChatLocalPipelineServiceTest|ChatToolLoopServiceTest"'
```

Mesure réelle, après déploiement (déploiement manuel du propriétaire) :

```bash
# sonde de divergence : index du premier jeton divergent + cached_tokens
python3 ~/Workspace/architecture/docs/audits/kv-cache-divergence.py --send
```

Côté serveur, la valeur qui prouve le réemploi est `usage.prompt_tokens_details.cached_tokens` sur la
deuxième requête d'une même conversation.

## Où est quoi

- Inventaire des appelants et faits mesurés : `~/Workspace/architecture/docs/audits/kv-cache-appels-inventaire.md`
  et `kv-cache-audit-lfm3.md` (ne pas recopier les chiffres ici : une source, un endroit).
- Code concerné : `symfony/src/Service/Chat/` — `ChatContextBuilder` (assemblage, portée des sections
  personnelles via `App\Enum\ChatContextScope`), `ChatMiddlewareClient` (payload), le pipeline local
  (`ChatLocalPipelineService` : une constante de prompt `system` pour l'évaluation — `DEFAULT_ASSESSMENT_PROMPT`,
  identique à tous les tours — et, pour la synthèse, le prompt public de `ChatResearchService`, tous deux
  sans valeur qui varie d'un tour à l'autre), les services de mode
  (`ChatResearchService`, `ChatInvestigationService`, `ChatToolLoopService`,
  `ChatOfficeCompletionsService`, `ChatMemoryService`).
- Autre consommateur du middleware : `symfony/src/Service/Solar/SolarForecastAdviceService`
  (prévision solaire journalière, un appel par jour à 04:45) — `SYSTEM_PROMPT` est une constante de classe
  sans valeur variable (règle de cache KV), les tableaux date/production/météo vont dans le message `user`
  et le contrat JSON de réponse est répété en toute fin du message `user` (l'injection de contexte côté
  middleware ne touche que le premier message `system`). Profil `local`, `level: null`, timeout 300 s ;
  toute dégradation retombe sur la base physique sans réessai (voir `docs/SOLAR_FORECAST.md`).
- Backend et middleware : `~/Workspace/architecture/interfaces/server-home-inference-middleware--llama--searxng--shopping--loopback.md`.
