# CONVENTIONS — dashboard (observed, as-is, not yet validated)

Header: purpose = coding conventions actually observed in this repo on 2026-12-11.
When to read: before writing new code. Status: **as-is, not yet validated** — a later
guidelines pass should confirm or amend each item.

- PHP 8.4 / Symfony 7, strict types, services autowired; entities in `src/Entity`,
  controllers thin, logique métier en services (`src/…`).
- État clé-valeur applicatif dans l'entité `KeyValue` + enum `KeyValueKey` (pas de tables ad hoc).
- Secrets uniquement via variables d'environnement (noms en `.env.example`-style), jamais en dur.
- UI en français ; messages de commit en français, style « type: description » (ex. `chat: …`, `distill: …`).
- Docker Compose pour dev/prod/e2e/llm ; prod déployé à la main par le propriétaire.
- Tests : PHPUnit ciblé en local, suites complètes en CI (GitHub Actions) ; E2E Playwright dans `e2e/`.
- Docs en français dans `docs/` ; chaque procédure datée/vérifiée ; la conception transverse vit dans `~/Workspace/architecture/` (hors dépôt).
- Git : branches `feat/…`, `explore/…`, `revamp-…` ; ne pas push depuis un agent.
- Prompts du LLM local : suivre `docs/PROMPT_CACHE.md` (system prompt constant par mode, contenu variable en fin de message user, `cache_prompt` explicite) — vérifié par `PromptCacheStabilityTest`.
