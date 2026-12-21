# Plan — Animated weather effects on the `/tablet` dynamic background

- **Timestamp:** 2026-12-21T22:04Z
- **Project root:** `/home/anthony/Workspace/dashboard` (branch `main`, clean worktree — `git status --short` empty)
- **Status:** Implemented — approved by the user, applied as described below
- **Confidence:** Good — all touched files, the data flow, tests and CSS conventions were inspected; only the wind-speed unit assumption (metric) is unverified against the production `.env`.

## 1. Objective and scope

**Desired outcome:** on top of the existing dynamic background (day-period palettes + static weather tint), add small **animated** weather effects on `/tablet`: light rain, heavy rain, snow, storm (with lightning), wind, fog drift, and a "big sun" (animated rays/glow) when the sky is clear during the day.

**How it works today (verified):**
- `symfony/templates/dashboard/stage.html.twig` renders `<main class="tablet-page dashboard-stage" data-daypart data-weather data-mode>` (shared by `/tablet` and `/slideshow`) with a `<div class="weather-background">` layer (stage.html.twig:11-19).
- `symfony/assets/tabletLogic.js` (UMD, pure, Node-testable) exposes `weatherCategory(current)` → `storm|rain|snow|fog|clear|clouds|unknown` and `dayPeriod(nowMs, current)` → `dawn|day|dusk|night`.
- `symfony/assets/dashboard.js` `applyTabletContext()` (dashboard.js:76-95) recomputes and sets `stage.dataset.daypart/weather/mode` on every clock tick (1 s) and after each `/api/weather` refresh (`renderWeather`, dashboard.js:690-692 stores `latestWeather`).
- `symfony/assets/styles/tablet.css` maps `[data-daypart]` → `--tablet-linear`/`--tablet-glow` and `[data-weather]` → `--tablet-weather-layer` (tablet.css:101-141), composited on `.weather-background` (tablet.css:143-149). Existing CSS keyframe animations (`.heat path`, `.tank i`, `.rays`, `.flow`) are disabled under `@media (prefers-reduced-motion: reduce)` (tablet.css:796-811).
- Weather data is the OpenWeather One Call 3.0 response passed through unchanged by `GET /api/weather` (`DashboardController.php:60-71`, `DashboardFeedService.php:40-70`); units are configurable (`metric` default per `.env.example:35`, also `imperial`/`standard`).

**Scope:**
- In scope: effect-token computation in `tabletLogic.js`, `data-fx` attribute plumbing in `dashboard.js` + `stage.html.twig`, a new `.weather-fx` layer with pure-CSS animations in `tablet.css`, unit tests, docs update.
- Non-goals: no canvas, no JS particle engine, no new dependency, no framework (consistent with the constraints of plan `20261221-190215-tablet-graphic-refactor-plan.md`); no server-side change, no new API route, no KeyValue key, no change to the stored `tablet_background` image feature; animations stay hidden in slideshow view (same as `.weather-background` today); no change to `weatherCategory` semantics (backward compatible — existing CSS and tests keep working).

**Acceptance criteria:**
1. With OpenWeather id 300-321 (drizzle) the background shows fine slow rain streaks; id 502/503/504/522 shows dense fast streaks ("grosse pluie"); 500/501 shows moderate rain.
2. id 600-699 shows drifting snowflakes; 200-299 shows heavy rain plus periodic lightning flash; wind speed ≥ threshold adds horizontal wind streaks combinable with rain/snow.
3. id 800 (clear) during `dawn`/`day` shows an animated sun glow/rays; at night nothing animated.
4. All animations are pure CSS, disabled (layers hidden) under `prefers-reduced-motion: reduce`.
5. `node --test tests/Frontend/tablet-logic.test.cjs` passes with new cases; existing tablet E2E expectations (`.weather-background` opacity per phase) still hold.

## 2. Repository context and state

- Root: `/home/anthony/Workspace/dashboard`, branch `main`, worktree clean at planning time.
- Instructions: repo `AGENTS.md` (Symfony 7 / PHP 8.4, Vite assets compiled into `symfony/public/assets/`, run targeted tests only, French UI strings/comments, `snip --` prefix on shell commands). User-level `~/.vibe/AGENTS.md` (delegation, safety, `sync-docs` at end of session).
- Stack relevant here: vanilla JS ES modules + UMD pure-logic file, Twig, plain CSS with custom properties; Node's built-in test runner for frontend unit tests (`docs/TESTING.md:23`).
- Areas inspected: `stage.html.twig`, `tablet.html.twig`, `tabletLogic.js`, `dashboard.js` (context/weather/view-transition parts), `tablet.css` (palettes, layers, phases, reduced motion), `TabletBackgroundController/Service` (out of scope, confirmed independent), `DashboardFeedService`/`DashboardController` weather passthrough, `tests/Frontend/tablet-logic.test.cjs`, `e2e/tests/screens.spec.js`, `docs/TESTING.md`, previous plan `.vibe/plans/20261221-190215-tablet-graphic-refactor-plan.md`.

## 3. Existing implementation (verified facts)

- Effect inputs already reach the browser: `latestWeather.current` contains `weather[0].id`, `sunrise`, `sunset`, `wind.speed` (OpenWeather One Call `current` block), refreshed by polling `/api/weather` (dashboard.js:977, 1024).
- `applyTabletContext()` only touches `dataset.daypart/weather/mode` when the value changed — same pattern to reuse for `dataset.fx`.
- View transitions fade `.weather-background` via `animatePhase` (dashboard.js:410-418) and CSS phase rules (tablet.css:755-763); slideshow view sets `.weather-background { opacity: 0 }` (tablet.css:179-181) with a fallback back to 1 when the slideshow image is unavailable (tablet.css:778-780).
- Test conventions: `tablet-logic.test.cjs` uses `node:test` + `assert/strict`, requires `../../assets/tabletLogic.js`, French test names, boundary-value coverage per OpenWeather id range.

## 4. Recommended technical design

**Approach: token-driven pure-CSS effects layer.** Compute a list of effect tokens in `tabletLogic.js` (pure, testable), expose them as a space-separated `data-fx` attribute on the stage `<main>`, and render all effect layers statically in the Twig template; CSS shows/animates only the layers whose token is present (`[data-fx~='rain'] .fx-rain { … }`). No JS DOM creation, no canvas, no dependency — matches existing architecture (dataset-driven CSS) and the reduced-motion pattern.

**Effect tokens** (new pure function `weatherEffects(current, daypart)` returning `string[]`, order stable, deduplicated):

| OpenWeather `weather[0].id` | Token |
|---|---|
| 200–299 | `storm` |
| 300–399 | `drizzle` (petite pluie) |
| 500, 501, 510, 511, 520, 521, 530, 531 | `rain` |
| 502, 503, 504, 522 | `rain-heavy` (grosse pluie) |
| 600–699 | `snow` |
| 700–799 | `fog` |
| 800 + daypart `dawn`/`day` | `sun` |
| 800 + daypart `dusk`/`night`, 801–804, invalid/missing | (none) |

Plus, independently of the id: `wind` appended when `Number(current?.wind?.speed)` is finite and **≥ 10** (m/s, i.e. ~36 km/h — see assumption below). `wind` composes with any other token (e.g. `['rain', 'wind']`).

Rationale for id-based intensity: OpenWeather encodes intensity in the condition id (500 light → 504 extreme; 520-531 showers with 522 heavy), so "petite pluie / grosse pluie" needs no extra API field. `weatherCategory` stays untouched for the static tint layer.

**Assumption (wind units):** `OPENWEATHERMAP_UNITS` defaults to `metric` (`.env.example:35`), where `wind.speed` is m/s. The browser cannot know the configured units; the threshold constant `WIND_SPEED_THRESHOLD = 10` lives in `tabletLogic.js` next to the function with a comment, so retuning (or converting for imperial) is a one-line change. If production turns out to use `imperial` (mph), the threshold must be converted (~22 mph) — flagged as an open verification item, not a blocker.

**Layer structure (static in Twig, CSS-toggled):**

```html
<div class="weather-fx" aria-hidden="true">
  <div class="fx-drizzle"></div>
  <div class="fx-rain"></div>
  <div class="fx-rain-heavy"></div>
  <div class="fx-snow"></div>
  <div class="fx-storm"></div>
  <div class="fx-fog"></div>
  <div class="fx-wind"></div>
  <div class="fx-sun"></div>
</div>
```

Each `.fx-*` is `display: none` by default; `[data-fx~='token'] .fx-token { display: block; animation: … }`. Techniques per effect (all composited, no layout thrash):
- `drizzle`/`rain`/`rain-heavy`: `repeating-linear-gradient` streaks (same technique as the existing static rain tint, tablet.css:121-125) with `background-position` keyframes falling at different speeds/densities/opacities per intensity.
- `snow`: two `radial-gradient` dot layers animated at different `background-position` speeds plus slight horizontal drift.
- `storm`: heavy-rain streaks + a `::after` white overlay with a long-period opacity keyframe (mostly 0, brief double flash) for lightning.
- `fog`: wide translucent horizontal bands drifting slowly (`background-position-x`).
- `wind`: thin near-horizontal streaks sweeping across, low opacity, fast.
- `sun`: pulsing radial glow + slowly rotating `conic-gradient` rays anchored in a corner (reuses the visual language of the existing `.rays` SVG animation in the solar widget).

**Integration with existing fades:** `.weather-fx` must behave like `.weather-background` during view transitions: add it to the `animatePhase` selector lists (dashboard.js:410-418), the CSS phase rules (tablet.css:755-763), the slideshow-hidden rule (tablet.css:179) and the image-unavailable fallback (tablet.css:778). Under `prefers-reduced-motion: reduce`, hide `.weather-fx` entirely (`display: none`) — the static `--tablet-weather-layer` tint already conveys the weather, and static streak frames would look like artifacts.

**Alternatives rejected:** JS/canvas particle engine (rejected by previous plan constraints, battery/CPU cost on an always-on tablet, untestable in Node); per-effect JS DOM generation (unnecessary — static Twig + attribute selectors suffice); server-side effect computation (weather data already reaches the browser; keeps `tabletLogic.js` the single pure-logic home).

## 5. Ordered implementation steps

1. **`symfony/assets/tabletLogic.js` — add `weatherEffects(current, daypart)`** (pure function, exported in the returned API object next to `weatherCategory`).
   - Inputs: `current` (OpenWeather `current` block or anything), `daypart` (string from `dayPeriod`).
   - Output: `string[]` of tokens per the table in §4; `[]` for missing/malformed input; never throws (same defensive style as `weatherCategory`: `Number.isFinite` guards, no exceptions).
   - Define `const WIND_SPEED_THRESHOLD = 10;` with a comment noting the metric (m/s) assumption.
   - Validation: extend `symfony/tests/Frontend/tablet-logic.test.cjs` (step 5).

2. **`symfony/assets/dashboard.js` — plumb `data-fx` in `applyTabletContext()`** (dashboard.js:76-95).
   - After computing `daypart`/`weather`/`mode`, add: `const fx = TabletLogic.weatherEffects(current, daypart).join(' ');` and `if (stage.dataset.fx !== fx) stage.dataset.fx = fx;` — same change-detection pattern as the existing three datasets.
   - Add `'.weather-fx'` entries to the two `animatePhase` calls (dashboard.js:410-418) mirroring the `.weather-background` entries (same `from`/`to`/`duration`).
   - Impact: none on other consumers; `data-fx` is additive.

3. **`symfony/templates/dashboard/stage.html.twig` — add the layer and default attribute.**
   - On `<main>` (stage.html.twig:11-16): add `data-fx=""` next to `data-weather="unknown"`.
   - After `<div class="weather-background" …>` (stage.html.twig:19): insert the `.weather-fx` block from §4 (eight static child divs, `aria-hidden="true"`).

4. **`symfony/assets/styles/tablet.css` — styles and animations.**
   - `.weather-fx`: `position: absolute; inset: 0; z-index: 0; pointer-events: none; overflow: hidden;` placed after `.weather-background` in the DOM so effects paint above the tint; child `.fx-*` divs `position: absolute; inset: -20% 0; display: none;` (negative inset so animated backgrounds never expose edges).
   - One rule per token: `.dashboard-stage[data-fx~='rain'] .fx-rain { display: block; animation: fx-rain-fall …; }` etc., with `@keyframes` using only `background-position`, `transform`, `opacity`.
   - Mirror `.weather-background` in: slideshow-hidden rule (tablet.css:179-181), phase rules (tablet.css:755-763), image-unavailable fallback (tablet.css:778-780).
   - In `@media (prefers-reduced-motion: reduce)` (tablet.css:796-811): add `.dashboard-stage .weather-fx { display: none; }`.
   - Keep the existing static `[data-weather]` tint rules unchanged — animations complement them.

5. **`symfony/tests/Frontend/tablet-logic.test.cjs` — new test cases** (French names, boundary style of existing tests):
   - Token mapping boundaries: 200/299 → `storm`; 300/321/399 → `drizzle`; 500/501/511/531 → `rain`; 502/503/504/522 → `rain-heavy`; 600/622/699 → `snow`; 700/799 → `fog`; 800 + `'day'` → `['sun']`, 800 + `'night'` → `[]`; 801-804 → `[]`; invalid ids/missing data → `[]`.
   - Wind: `wind.speed` 9.9 → no `wind`; 10 → `wind` appended; combined with rain id → `['rain', 'wind']`; non-numeric/absent `wind` → no token, no throw.
   - Run: `cd symfony && node --test tests/Frontend/tablet-logic.test.cjs` (command verified in `docs/TESTING.md:23`).

6. **Docs.**
   - `docs/TESTING.md` (~line 26): mention `weatherEffects` in the `tablet-logic.test.cjs` description.
   - Update the feature description wherever the dynamic background is documented (check `docs/ARCHITECTURE.md` / `README.md` for the `/tablet` background description; keep facts in one place per repo rule).
   - Load the `sync-docs` skill at the end of the implementation session (code changed) and run `snip -- bash ~/Workspace/architecture/registry/validate.sh` (must print `RESULT: PASS`).

7. **Build & targeted verification (after approval, by the implementer):**
   - `docker compose -f compose.yml exec php php bin/console asset-map:compile` (AGENTS.md requirement after asset changes).
   - `cd symfony && node --test tests/Frontend/tablet-logic.test.cjs` — all pass.
   - Targeted PHP render test if the template changed: `docker compose -f compose.yml exec php php bin/phpunit tests/Controller/HomeControllerTest.php` (covers `/tablet` rendering) — verify it exists and passes.
   - Manual visual check on `http://localhost:8000/tablet` by temporarily forcing `data-fx` values in devtools (e.g. `rain-heavy wind`, `storm`, `sun`) — animations appear, slideshow toggle still fades correctly, reduced-motion emulation hides the layer.
   - Do NOT run full PHPUnit/Playwright suites locally (CI only, per AGENTS.md).

## 6. Acceptance criteria and validation

- Functional: each token produces its visible animation on `/tablet` (criterion list in §1); `data-fx` updates within one clock tick after a weather refresh; combined tokens (rain + wind) show both layers.
- Regression: `weatherCategory`/`dayPeriod` behavior unchanged (existing tests untouched and green); `/slideshow` still hides the weather layers; view-transition fades include the fx layer; `prefers-reduced-motion: reduce` shows no animation.
- Commands (exact, verified from docs/AGENTS.md): `node --test tests/Frontend/tablet-logic.test.cjs` (from `symfony/`), `docker compose -f compose.yml exec php php bin/console asset-map:compile`, targeted `php bin/phpunit tests/Controller/HomeControllerTest.php` via the compose `php` service.
- Not run locally: full PHPUnit suite, Playwright E2E (CI-only per AGENTS.md) — though `e2e/tests/screens.spec.js` phase-opacity assertions on `.weather-background` must keep passing in CI; the fx layer mirrors those rules so no E2E change is expected (optional: add one E2E assertion that `main` carries a `data-fx` attribute).

## 7. Risks, assumptions, and open questions

1. **Wind units assumption (medium impact, low likelihood):** threshold 10 assumes metric m/s. Mitigation: single named constant + comment; verify `OPENWEATHERMAP_UNITS` in the prod secrets at next deploy, convert threshold if imperial.
2. **Performance on the tablet (low likelihood, medium impact):** animations use only composited properties and gradient backgrounds; the device already runs several CSS animations. Mitigation: keep layer count fixed (8 static divs, only active ones displayed), avoid `filter`/`box-shadow` animations; verify visually on the actual tablet.
3. **Lightning flash photosensitivity (low likelihood, high impact):** keep flash subtle (low peak opacity, ≥ 6 s period, single/double brief flash) and fully disabled under reduced motion.
4. **Open question (non-blocking):** should `snow` also distinguish heavy snow (ids 602/622) like rain does? Default: no — single `snow` token for v1; trivial to add later with the same pattern.

## 8. Confidence and handoff

**Confidence: Good.** Every file to be modified was read and the end-to-end data flow (OpenWeather → `/api/weather` → `renderWeather` → `applyTabletContext` → datasets → CSS) was traced; test commands come from `docs/TESTING.md`; the only unverified external fact is the production wind-speed unit (assumption documented, easily tunable).

**Plan artifact:** `.vibe/plans/20261221-220428-tablet-weather-animations-plan.md` (absolute: `/home/anthony/Workspace/dashboard/.vibe/plans/20261221-220428-tablet-weather-animations-plan.md`), saved and verified. No implementation files were changed and implementation has not started.

**Next agent:** read this plan first, confirm the worktree still matches the state described in §2 (branch `main`, no conflicting uncommitted changes in the five touched files), then execute steps 1-7 in order. Do not invent missing decisions; if the wind-units assumption or any cited file/line no longer matches the code, stop and report the mismatch.
