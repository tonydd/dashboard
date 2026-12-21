# Plan — Complete `/tablet` graphic refactor with dynamic time/weather background

- **Timestamp:** 2026-12-21T19:02:15Z
- **Project root:** `/home/anthony/Workspace/dashboard`
- **Status:** Draft — awaiting user approval
- **Task:** Rebuild `/tablet` to match the two supplied 1280×800 mockups, including their active/evening content variants and equipment animations, and replace the stored tablet image with a CSS background derived from time of day and current weather.
- **Confidence:** Good — current code, data contracts, tests and both mockups were inspected; non-night palettes and daypart thresholds are explicit design assumptions because the mockups only supply a night background.

## 1. Objective and scope

### Desired outcome

At 1280×800, `/tablet` must reproduce the supplied art direction rather than the current card/grid dashboard:

- A full-bleed dark gradient, Outfit typography, no glass cards around the main sections.
- Header: very large `HH:MM` clock and French date on the left; current temperature, condition and humidity on the right.
- Three-column main area: next trains, heating/home rooms, waste collections.
- Six-item status strip: water heater, solar, water, air, SP95-E10/SP98, diesel.
- Footer: one visible `Actus SSF — …` line and the existing Plaque/Four/Caméra pill controls.
- `dawn`/`day` uses the **active equipment** presentation; `dusk`/`night` uses the **evening** presentation.
- The active presentation reproduces the heating, water-tank, solar-rays and solar-flow animations from the mockup. `prefers-reduced-motion: reduce` disables them.
- The background changes with dawn/day/dusk/night and OpenWeather condition. The image stored under `KeyValueKey::TabletBackground` is neither read nor displayed by `/tablet` for now.

### Explicit non-goals

- Do not delete or migrate the stored `tablet_background` value; retain its admin page, service and image endpoint for possible future use, but add a clear notice that `/tablet` currently ignores it.
- Do not add a weather provider, API route, KeyValue key, database table, Messenger message or scheduler job. Reuse the existing browser request to `GET /api/weather`.
- Do not change the slideshow background, authentication, camera/WebRTC behavior, timer storage, auto-slideshow timing, SSE streams or existing polling intervals.
- Do not copy the exported mockup HTML/support scripts into production. Their READMEs explicitly define them as design references.
- Do not hardcode mockup values such as `[Pièce 3]`, times, temperatures, prices or news. Missing real data renders as `—` or an explicit unavailable state.
- Do not introduce canvas, a CSS/JS framework, a package dependency, external background images or a production deployment.

## 2. Repository context and state

- **Branch/state:** `main` at `1acef8c`, tracking `origin/main`; before the plan artifact was created, `git status --short --branch` showed no modified, staged or untracked files.
- **Instructions:** root `AGENTS.md`, `~/.vibe/AGENTS.md`, `docs/CONVENTIONS.md`, `docs/TESTING.md`; no nested `AGENTS.md` was found under `symfony/` or `e2e/` (with `symfony/var` excluded).
- **Stack verified from manifests/configuration:** Symfony 7.4, PHP ≥8.4, Twig, Doctrine ORM 3, AssetMapper/importmap, native browser JavaScript, PHPUnit 11.5, Playwright `^1.55.0`. PHP runs in Compose; frontend Node tests use `node:test`.
- **General development cheatsheet:** `QWEN.MD` at the repository root.
- **Mockups inspected:**
  - `/home/anthony/Téléchargements/Tablet/Soir-html/Main.dc.html` — static evening artboard.
  - `/home/anthony/Téléchargements/Tablet/Équipements actifs-html/Actif.dc.html` — active artboard plus heating/tank/solar animations.
  - Both are 1280×800, use Outfit weights 200/300/500, and share the same night gradient. The two exported WOFF2 subsets were inspected with fontTools: both are variable fonts with `wght` axis 100–900. Their SIL OFL license is in each mockup’s `vendor/google-fonts/LICENSES.txt`.
- **External contract checked:** OpenWeather condition groups were checked against the official documentation at <https://openweathermap.org/api/weather-conditions>. The existing response shape is documented in `docs/API_BACKEND.md:298-565`.
- **Inspected implementation:** `DashboardController`, `DashboardFeedService`, `LocalTransportService`, `WasteCollectionService`, `FuelService`, `HeatingService`, `tablet.html.twig`, `dashboard.js`, the tablet/shared portions of `dashboard.css`, `app.js`, `importmap.php`, relevant PHPUnit/Node/Playwright tests and Compose/CI configuration.
- **Limitations:** no application tests, builds, migrations or server commands were run during planning; production servers and real credentials were not inspected. No secret values are included here.

## 3. Existing implementation

### Verified current flow

1. `GET /tablet` is handled by `DashboardController::tablet()` (`symfony/src/Controller/DashboardController.php:37-45`). Anonymous users receive the login template; authenticated users receive `dashboard/tablet.html.twig` with `dashboardData()` (`:130-150`).
2. `dashboardData()` reads Solar, SolarForecast, SolarForecastAdvice, Thermor, Heating, WaterQuality, AirQuality and Fuel from `KeyValueRepository`, plus settings and `tabletBackgroundUrl`.
3. `tabletBackgroundUrl()` (`:152-161`) uses `TabletBackgroundService`; the template places the resulting `/api/tablet-background/image` URL in an inline `background-image` on `<main class="tablet-page">` (`symfony/templates/dashboard/tablet.html.twig:4-9`). The value is stored in generic `KeyValue` under `KeyValueKey::TabletBackground` (`symfony/src/Enum/KeyValueKey.php:25`).
4. The current template order is clock, timers, six-column status grid, then fuel/waste/trains/news. It does not match the mockup header/main/status/footer hierarchy.
5. `symfony/assets/dashboard.js` currently:
   - renders `HH:MM:SS` and a date including the year (`:34-42`);
   - preserves auto-slideshow, wake lock, timers, camera integration and dialogs;
   - uses solar/heating SSE and all existing polling intervals: thermor 120 s, air quality 24 h, water quality 12 min, fuel 6 h, waste 1 h, trains 120 s, weather 600 s, news 900 s and solar advice 900 s (`:717-726`);
   - renders weather from `data.current`, trains from `departures`, waste from `household`/`recycling`, fuel as an arbitrary associative list, and a three-item news carousel with dots.
6. `GET /api/weather` (`DashboardController.php:57-71`) returns the OpenWeather One Call 3.0 response unchanged after checking `current`. Verified fields include `current.dt`, `current.sunrise`, `current.sunset`, `current.temp`, `current.humidity`, `current.weather[0].id`, `.main`, `.description`, `.icon`, plus `timezone` and `daily[]`. Epoch values are seconds. No backend change is needed.
7. `LocalTransportService::departures()` already returns at most three departures with `scheduled`, `estimated`, `delay`, `platform`, `cancelled`, `noRealtime`, `stale` and `collectedAt` (`symfony/src/Service/LocalTransportService.php:74-105`).
8. Fuel keys are exactly `SP95E10`, `SP98` and `Gazole`, each with a numeric `price`; keys may be absent (`docs/API_BACKEND.md:1533-1573`).
9. Existing coverage includes `DashboardControllerTest`, `ReadApiControllerTest`, `TabletBackgroundControllerTest`, `TabletBackgroundServiceTest`, `tests/Frontend/assets.test.cjs`, `e2e/tests/screens.spec.js`, `heating.spec.js` and `authentication.spec.js`. There are currently no unit tests for `dashboard.js` or the tablet layout logic.

### Design conclusions

- The required weather/time inputs already reach the browser; a server-side background API or persisted weather variant would duplicate state and add failure modes.
- The current generic animated widget borders compete with the mockup’s row-level equipment animations. Keep `data-state` as a state hook, but remove the old tablet border-spin presentation and obsolete solar border-tier code.
- The mockups contain no day/dawn/dusk palette. Those palettes below are proposed extensions; the night palette must remain byte-for-byte equivalent in color stops to the supplied CSS.

## 4. Recommended technical design

### 4.1 Structure and ownership

Use four focused pieces:

- `tablet.html.twig`: semantic header/main/status/footer structure and explicit `data-*` hooks for every dynamic value.
- **NEW FILE** `symfony/assets/styles/tablet.css`: all tablet-specific layout, palettes, typography, animations and responsive rules. Import it from `symfony/assets/app.js`; remove the old tablet block and tablet responsive overrides from `dashboard.css`, while retaining shared dialog/widget/admin styles.
- **NEW FILE** `symfony/assets/tabletLogic.js`: pure, DOM-free context/calendar functions using the same UMD/`globalThis` pattern as `assets/pwaLogic.js`, so Node can `require()` them and the browser can load the file as a side-effect module.
- `dashboard.js`: DOM rendering and orchestration only; import `tabletLogic.js`, call its pure functions, and preserve all existing external hooks.

### 4.2 Dynamic context algorithm

Set these attributes on `<main class="tablet-page">` initially:

```text
data-daypart="night" data-weather="unknown" data-mode="evening"
```

Do not render an inline background image. On each clock tick and after every successful weather refresh, compute the context from `Date.now()` and `latestWeather.current`; mutate attributes only when a value changes.

`tabletLogic.js` must expose pure functions equivalent to:

```text
weatherCategory(current):
  id = numeric current.weather[0].id
  200–299  -> storm
  300–599  -> rain       (drizzle and rain intentionally share one treatment)
  600–699  -> snow
  700–799  -> fog        (OpenWeather “Atmosphere” group)
  800      -> clear
  801–804  -> clouds
  otherwise -> unknown

dayPeriod(nowMs, current):
  fallback = day when current.weather[0].icon ends in “d”,
             night when it ends in “n”, otherwise night
  sunriseMs = numeric current.sunrise * 1000   # upstream epochs are seconds
  sunsetMs  = numeric current.sunset * 1000
  if nowMs/sunriseMs/sunsetMs are not finite or sunriseMs <= 0
     or sunsetMs <= sunriseMs:
    return fallback
  if nowMs < sunriseMs or nowMs >= sunsetMs:      return night
  if nowMs < sunriseMs + 60 * 60 * 1000:          return dawn
  if nowMs >= sunsetMs - 60 * 60 * 1000:          return dusk
  return day

modeForDaypart(period):
  dawn/day   -> active
  dusk/night -> evening

calendarDaysBetween(collectionDateIso, todayDateIso):
  strictly validate both as YYYY-MM-DD calendar dates
  parse both with Date.UTC(year, monthIndex, day)
  return (collectionUtc - todayUtc) / 86400000
```

Use `Date.now()` for continuous boundary changes; do not wait for the next ten-minute weather response to cross sunrise/sunset boundaries. On weather failure, retain the last successful context. Before the first successful response, retain `night` / `unknown` / `evening`, which matches the supplied night art direction and never falls back to the stored image.

### 4.3 Background palettes and weather layers

Implement the background entirely with CSS custom properties and layered gradients on `.tablet-page`; no image request is involved. The base custom property contains the radial glow followed by the 170° linear gradient.

| Daypart | Linear colors (`170deg`, middle stop at 60%) | Radial glow |
|---|---|---|
| `night` | `#0d1424`, `#1c2a44`, `#3a3550` | `ellipse 80% 45% at 60% 108%`, `rgba(226,132,92,.45)` to transparent — exact mockup |
| `dawn` **(proposed)** | `#17213a`, `#45394f`, `#6f4f5c` | warm `rgba(255,174,120,.50)` at `25% 108%` |
| `day` **(proposed)** | `#1f384e`, `#315a6c`, `#4f6f78` | `rgba(255,210,122,.25)` at `75% 0%` |
| `dusk` **(proposed)** | `#171a31`, `#35293f`, `#5c3b4d` | `rgba(226,132,92,.50)` at `60% 108%` |

Overlay the following **proposed** low-opacity weather layer above the base (the mockups do not specify weather variants); `unknown` and `clear` use a transparent layer:

| Weather | CSS treatment |
|---|---|
| `clouds` | Neutral blue-gray vertical scrim, approximately 22–38% opacity. |
| `rain` | Blue-gray scrim plus `repeating-linear-gradient(115deg, transparent 0 18px, rgb(190 215 235 / 7%) 18px 19px)`. |
| `snow` | Cool light diagonal wash, `linear-gradient(135deg, rgb(220 235 245 / 12%), transparent 45%, rgb(220 235 245 / 10%))`, over a dark blue scrim. |
| `storm` | Dark violet/navy scrim, approximately 45–55% opacity. |
| `fog` | Horizontal haze using `repeating-linear-gradient(0deg, rgb(255 255 255 / 5%) 0 12px, transparent 12px 32px)`. |

These are static CSS layers, not a canvas/particle system. A background crossfade is an optional follow-up, not a requirement of this plan.

### 4.4 Exact art direction at 1280×800

Use the mockup values, expressed as multiples of `--tablet-u` so the whole artboard scales without changing its 8:5 ratio:

```css
--tablet-u: min(1vw, 1.6vh, 12.8px);
```

At 1280×800, `--tablet-u` is 12.8px, exactly 1% of the artboard width. It also accounts for the existing height constraint (`width = min(1280px, 100vw, 160vh)`).

- `.tablet-page`: `1280×800`, `box-sizing:border-box`, padding `36px 56px 28px`, flex column with `justify-content:space-between`, white text, `font:300 22px Outfit,sans-serif`.
- Header: flex, space-between, flex-start alignment. Clock `168px`, weight 200, line-height `.95`, letter-spacing `-4px`; date `34px`, weight 200, margin-top `8px`. Weather temperature `96px`, line-height 1; condition `22px`; humidity `16px`.
- Main: three equal columns, gap `64px`. Section headings `14px`, weight 500, letter-spacing `3px`, color `#f2c09a`, padding-bottom `10px`; use sentence-case French in HTML and uppercase via CSS.
- Rows: flex space-between/center with `border-top:1px solid rgba(255,255,255,.18)`. Height is variant-specific because the source artboards differ: `74px` in `active` (the active file’s later `.r` rule overrides its initial 86px) and `86px` in `evening`. Secondary text is block-level `16px #c3cbda`. Normal values are weight 200, `44px`, nowrap; train values use `24px` with the number in `54px`.
- Status strip: flex space-between; labels `16px`, primary values `34px`, weight 200, line-height 1.3. Active water/solar items use flex with gap `14px`.
- Footer: flex space-between/center, gap `24px`; news `16px`. Buttons: height `48px`, padding `0 20px`, radius `24px`, transparent background, `1px solid rgba(255,255,255,.3)`, white `300 19px Outfit`, internal gap `10px`; button labels use `#c3cbda`.
- Global mockup colors: primary text `#fff`, secondary `#c3cbda`, headings `#f2c09a`, active orange `#ffc59a`, heat `#ffab73`, solar `#ffd27a`.

Self-host the two supplied variable WOFF2 subsets under `symfony/public/fonts/` with the OFL license. Copy mockup `1.woff2` (Latin-extended Unicode range) to `outfit-latin-ext.woff2` and mockup `2.woff2` (Latin range) to `outfit-latin.woff2`. Declare `font-family:'Outfit'`, `font-style:normal`, `font-weight:100 900`, `font-display:swap`, preserving each exported Unicode range. Do not rely on Google Fonts at runtime.

### 4.5 Content variants and real-data rendering

| Area | `active` (`dawn`/`day`) | `evening` (`dusk`/`night`) |
|---|---|---|
| Middle section | Heading `Chauffage`; room secondary line shows `en chauffe → {setpoint}` while heating, `consigne atteinte` when temperature ≥ setpoint, otherwise the actual setpoint/humidity. | Heading `À la maison`; secondary line shows `consigne {setpoint} · {humidity} %`, omitting unavailable parts. |
| Water heater | Show the circular tank; animate it only while `heatingState` is true. Show percentage and actual heating/absence status. | No tank animation; show percentage and the existing next-heating-slot/absence information. |
| Solar | Show current power converted from W to kW with French decimal formatting; animate rays/flow only when production > 0. | Show yesterday’s kWh and the existing today forecast/source information; no production animation. |
| Background | Dawn/day palette | Dusk/night palette |

Additional rendering rules:

- **Clock:** `HH:MM` without seconds; date `Lundi 21 décembre` without year, capitalized, using `Europe/Paris` consistently with the rest of the dashboard.
- **Weather:** temperature as `5°`, capitalized condition, `Humidité 95 %`. Keep the right header as a button with `data-widget="weather"` and `data-weather-current`, so the existing forecast dialog still opens.
- **Trains:** preserve all API states. For live data, show destination, estimated time/platform in the secondary line and `floor((Date.parse(train.estimated) - Date.now())/60000)` minutes in the large value (ISO string to milliseconds, then minutes); re-render countdowns every 30 s without refetching. Cancelled trains show `supprimé`; stale/no-realtime trains must not receive a fabricated live countdown. Keep `data-trains-status` for stale/error information, visually hidden during normal operation.
- **Waste:** order `Tri` then `Ordures`; show the formatted collection date and calendar-day difference as `3 j`. Calculate calendar days with UTC date-only arithmetic, not 24-hour millisecond subtraction across DST. Derive “today” as the `Europe/Paris` calendar date with the existing `Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Paris' })` pattern, never the browser-local date. Today is `0 j`; missing dates show `—`.
- **Fuels:** split the current widget into SP95-E10 and Gazole items. SP95-E10 uses `fuel.SP95E10.price` and a secondary `SP98 …` line; Gazole uses `fuel.Gazole.price` and `par litre`. Format prices with three French decimals. Missing keys show `—`; do not drop the whole item.
- **Water/air:** labels `Eau`/`Air`, French numeric score without the current `/10` suffix, and the existing status text.
- **Temperatures:** use `Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 })` plus `°`, so `20.0` becomes `20°`, `13.5` becomes `13,5°`, and `20.4` becomes `20,4°`.
- **Timers:** preserve storage/dialog behavior. Display `MM:SS` below one hour and `H:MM:SS` above it, so the idle mockup value is `00:00`.
- **News:** show one line at a time as `Actus SSF — {title}` with ellipsis for long titles. Preserve the existing six-second rotation among the three latest items and click-to-open dialog, but remove the visible pagination dots and their handlers to match the mockup.
- Keep every real room/departure in the DOM. Standard two/three-row fixtures match the artboard; if exceptional data exceeds the available height, allow only the affected section to scroll vertically rather than clipping data or breaking the page.

### 4.6 Animation invariants

Reproduce the active mockup exactly:

- Heating SVG: `26×34`, three paths, `stroke:#ffab73`, width 2, `stroke-dasharray:14 8`, `up 1.6s linear infinite`, delays `0`, `-.5s`, `-1s`; `@keyframes up { to { stroke-dashoffset:44 } }`.
- Tank: `64×64` circular clipping; inner `160×160` shape at `left:-48px; top:24px`, radius `42%`, `rgba(255,150,90,.8)`, `turn 5s linear infinite`.
- Solar SVG: `64×64`, `stroke:#ffd27a`, width 2.5; rays rotate around `32px 32px` with `turn 14s linear infinite`.
- Solar flow: height `3px`, repeating gradient `#ffd27a 0 8px, transparent 8px 24px`, `go 1s linear infinite` to `background-position:24px 0`.
- `@keyframes turn` rotates to 360°. Animations run only in `active` mode and only for the corresponding real active state. Extend the existing reduced-motion block to set `animation:none` on all four effects and remove any news/background transition.

### 4.7 Compatibility invariants

- Preserve `data-auto-slideshow`, clock/timer/camera hooks, all `data-widget` consumers, SSE event names, polling intervals, dialog IDs, news link behavior and `data-state` values used by tests.
- Replace generic `querySelector('strong')` rendering with explicit hooks such as `data-solar-production`, `data-thermor-status`, `data-fuel-price` and weather-specific targets so hidden active/evening values cannot be overwritten accidentally.
- Keep `TabletBackgroundController`, `TabletBackgroundService`, `KeyValueKey::TabletBackground` and their tests intact. Only remove the `/tablet` read path from `DashboardController`.
- No API schema or database migration is required.

## 5. Ordered implementation steps

1. **Remove the stored-image read from `/tablet`.**
   - **Target:** `symfony/src/Controller/DashboardController.php` and `symfony/templates/dashboard/tablet.html.twig`.
   - Remove the `TabletBackgroundService` constructor dependency, `tabletBackgroundUrl` from `dashboardData()`, the private `tabletBackgroundUrl()` method and the template’s inline `background-image`.
   - **Impact:** `/tablet` no longer requests `/api/tablet-background/image`; the admin endpoint and stored value remain untouched.
   - **Validation:** extend `ReadApiControllerTest` to seed a stored background and assert that `/tablet` contains neither `background-image` nor `tablet-background/image`.

2. **Add pure tablet context/calendar logic.**
   - **Target:** **NEW FILE** `symfony/assets/tabletLogic.js`.
   - Implement `weatherCategory`, `dayPeriod`, `modeForDaypart` and strict date-only `calendarDaysBetween` using the UMD pattern from `pwaLogic.js`.
   - **Validation:** **NEW FILE** `symfony/tests/Frontend/tablet-logic.test.cjs` covers every weather range, missing/invalid data, icon fallback, upstream-seconds to browser-milliseconds conversion, exact dawn/day/dusk/night boundaries, mode mapping and DST-safe day differences.

3. **Rebuild the Twig artboard structure.**
   - **Target:** `symfony/templates/dashboard/tablet.html.twig`.
   - Create header/main/status/footer regions in the mockup order; move timers into the footer; move weather into the header; split fuel; add explicit dynamic-value hooks and the heating/tank/solar SVGs.
   - Initialize `data-daypart="night"`, `data-weather="unknown"`, `data-mode="evening"`; retain all dialogs and compatibility hooks listed above.
   - Render initial server-known values with the same French formats as the JS renderers; never render mockup placeholders as real data.
   - **Validation:** `ReadApiControllerTest` asserts the new regions and existing waste/train hooks; Twig lint passes.

4. **Add the dedicated stylesheet and local font assets.**
   - **Targets:** **NEW FILE** `symfony/assets/styles/tablet.css`; **NEW FILES** `symfony/public/fonts/outfit-latin.woff2`, `outfit-latin-ext.woff2`, `Outfit-OFL.txt`; modify `symfony/assets/app.js` and remove obsolete tablet rules from `symfony/assets/styles/dashboard.css`.
   - Copy the supplied font subsets/license unchanged. Implement §4.4–§4.6, including `--tablet-u`, all palettes/weather selectors, active/evening visibility and reduced motion.
   - Under `(max-width:900px), (orientation:portrait)`, switch to vertical flow with auto height, one-column main sections, a two-column status strip (one column under 480px), wrapping footer controls and no fixed row heights or horizontal overflow. Keep the 1280×800 landscape rendering exact.
   - **Validation:** run `assets.test.cjs`, `lint:twig`, `asset-map:compile`, then the targeted Playwright layout/overflow tests.

5. **Refactor browser rendering and context updates.**
   - **Target:** `symfony/assets/dashboard.js`.
   - Import `tabletLogic.js`; update clock/date formats; compute and apply context on clock ticks and successful weather responses; store latest train data for 30-second countdown rendering.
   - Refactor weather, heating, thermor, solar, fuel, waste, trains and news renderers to the explicit hooks and rules in §4.5. Create SVG elements with `createElementNS`/cloned templates, never HTML string injection.
   - Remove `SOLAR_SPEED_TIERS`, `solarBorderDuration`, `solarBorderColor`, border-color options and news-dot creation. Simplify `setWidgetState` to the remaining state hook; retain `data-state="alert"` for heating and the existing thermor/solar states.
   - On request/stream errors, preserve the last good values/context and show the existing French error status without changing the artboard dimensions.
   - **Validation:** Node logic tests plus targeted Playwright weather/background, solar, heating, timer, news and dialog tests.

6. **Make the retained background admin honest and update documentation.**
   - **Targets:** `symfony/templates/dashboard/tablet_background.html.twig`, the stale reload comment in `symfony/src/Controller/TabletBackgroundController.php`, `docs/API_BACKEND.md`, `docs/TESTING.md`, `QWEN.MD`.
   - State in French on the admin page that the dynamic background currently takes precedence and the saved image is not displayed on `/tablet`. Keep the form/API functional.
   - Update the API note so it no longer claims the image is reloaded on each `/tablet` visit; document the new frontend test coverage and dynamic CSS background in the cheatsheet/testing matrix.
   - **Validation:** existing `TabletBackgroundControllerTest` and `TabletBackgroundServiceTest` still pass; documentation contains no contradictory statement.

7. **Update and extend targeted browser tests.**
   - **Targets:** `e2e/tests/screens.spec.js`, `e2e/tests/heating.spec.js`; retain `authentication.spec.js` as a regression check.
   - Update selectors/formatting for explicit solar/fuel hooks, French temperatures, footer news and the new widget inventory.
   - Mock `/api/weather` and browser time to prove clear/day/active and rain/night/evening contexts, a daypart boundary change without refetch, initial/API-error fallback, and zero requests to `/api/tablet-background/image`.
   - Assert active animation names/durations and `animation:none` under reduced motion. Use Playwright’s clock for news rotation/countdowns rather than real sleeps.
   - Preserve the existing 390×844, 768×1024, 1280×800 and 1920×1080 horizontal-overflow checks and the 1280×800 content-fit checks.

8. **Run only targeted validation and perform a visual comparison.**
   - Execute the commands in §6, inspect the final diff and `git status --porcelain`, and compare `/tablet` manually with both supplied HTML artboards at 1280×800 in active and evening states.
   - Do not run the full PHPUnit or Playwright suites locally; CI owns them. Do not deploy.

## 6. Acceptance criteria and validation

### Functional acceptance criteria

- [ ] At 1280×800 the header, three main columns, six status items and footer match the mockup structure, spacing, colors and Outfit typography; no legacy glass-card grid remains.
- [ ] Dawn/day shows active content; dusk/night shows evening content. Crossings occur at the exact implemented sunrise/sunset ±60-minute boundaries without a weather refetch.
- [ ] OpenWeather IDs select the documented storm/rain/snow/fog/clear/clouds layer; unknown/missing data is safe.
- [ ] A stored tablet background has no effect and produces no image request; weather failure never re-enables it.
- [ ] Heating/tank/solar animations match the supplied durations and only run for real active states; reduced motion disables all of them.
- [ ] Trains, waste, fuels, solar, thermor, water/air, weather, timers and news use real data and the specified French formats, including missing/stale/cancelled cases.
- [ ] Weather/news/timer dialogs, camera toggle, timer storage, SSE updates, polling and auto-slideshow continue to work.
- [ ] No horizontal overflow occurs at the four existing test viewports; exceptional long content is ellipsized or scrollable only inside its own section.

### Commands to run after approval

Prerequisites: for PHPUnit, the dev Compose stack and test database are initialized as described in `AGENTS.md`/`docs/TESTING.md`. The two frontend test files use only Node built-ins and run in `node:22-alpine` with a read-only mount, so they need no npm install. For E2E, run `npm ci` in `e2e/` only if dependencies are absent and `npx playwright install chromium` only if the browser is absent. Playwright’s verified `webServer` configuration starts the dedicated `php-e2e` container on `127.0.0.1:8001` with `compose.yml` + `compose.e2e.yml`; it uses the local MySQL/Valkey services, not the dev PHP server on port 8000. Do not run any of these setup or validation commands during planning.

```bash
# Pure frontend logic and import resolution in a generic Node 22 image (read-only mount)
cd /home/anthony/Workspace/dashboard
snip -- docker run --rm -v /home/anthony/Workspace/dashboard/symfony:/app:ro -w /app node:22-alpine node --test tests/Frontend/tablet-logic.test.cjs tests/Frontend/assets.test.cjs

# Targeted PHPUnit files (separate invocations; expected exit code 0)
cd /home/anthony/Workspace/dashboard
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Controller/DashboardControllerTest.php
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Controller/ReadApiControllerTest.php
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Controller/TabletBackgroundControllerTest.php
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Service/TabletBackgroundServiceTest.php

# Twig/container validation and AssetMapper compilation (expected exit code 0)
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/console lint:twig templates/dashboard/tablet.html.twig templates/dashboard/tablet_background.html.twig
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/console lint:container
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/console asset-map:compile

# Targeted browser files in both configured Chromium projects (expected exit code 0)
cd /home/anthony/Workspace/dashboard/e2e
snip -- npx playwright test tests/screens.spec.js tests/heating.spec.js tests/authentication.spec.js
```

Expected results: all commands exit 0; Node tests cover all mapping boundaries; PHPUnit proves the stored image is ignored without breaking its admin/API; Playwright proves layout, contexts, animations, existing controls and overflow behavior. No full suite is run locally.

### Required implementation self-check

- After each step, reread the modified file or `git diff` and compare it with the exact step above; verify imports, hooks and paths rather than assuming them.
- On a test failure, read the complete error before editing; make at most two correction attempts for the same failure, then stop and report the exact error.
- Before finishing, rerun every command in this section, inspect `git status --porcelain`, and confirm that no file outside the approved scope changed.
- Check every acceptance criterion individually. Report any criterion that could not be verified, especially manual visual fidelity on a physical tablet.
- End with a concise report of files changed, commands and exit codes, criteria met, and remaining risks.

## 7. Risks, assumptions, and open questions

1. **Non-night and weather-specific art direction is an assumption (medium impact/medium likelihood).** Only the night gradient is supplied. The dawn/day/dusk colors and all clouds/rain/snow/storm/fog overlays in §4.3 are concrete proposals and should be approved with this plan; they are not represented as mockup facts.
2. **Daypart thresholds are an assumption (medium impact/low likelihood).** The user did not specify boundaries. This plan uses 60 minutes after sunrise for dawn and 60 minutes before sunset for dusk; active = dawn/day, evening = dusk/night.
3. **News pagination changes visually (low impact/medium likelihood).** Automatic three-item rotation and the dialog remain, but dots/manual slide selection are removed to match the footer. This is intentional and called out for approval.
4. **Exceptional content volume (medium impact/medium likelihood).** Long names/titles or many heating rooms can exceed the fixed artboard. Mitigation: French ellipsis, explicit hooks, section-local vertical scrolling and fixture tests; do not clip data silently.
5. **Weather staleness/failure (medium impact/medium likelihood).** The last good context remains visible; initial fallback is night/unknown. This avoids flapping and never uses the stored image, as requested.
6. **Old kiosk browser capabilities (medium impact/low likelihood).** CSS `min()`, custom properties, variable fonts and SVG CSS animations require a modern Chromium/WebView. Validate on the actual tablet; reduced motion and static gradients remain the fallback.
7. **No automated pixel baseline (low impact/certain).** Structural and computed-style tests cannot prove visual fidelity alone. Manual side-by-side comparison with both source HTML files at 1280×800 is mandatory.

No question blocks implementation. Approval of this plan also approves the explicitly marked palette, threshold and news-dot decisions.

## 8. Confidence and handoff

**Confidence: Good.** The current route, template, JS renderers, CSS, data contracts and tests were traced, both mockups were read in full, font metadata/licensing were inspected, and OpenWeather groups were checked against official documentation. Remaining uncertainty is limited to the explicitly proposed non-night visual design, physical-tablet rendering and real-data edge cases.

- **Plan path (relative):** `.vibe/plans/20261221-190215-tablet-graphic-refactor-plan.md`
- **Plan path (absolute):** `/home/anthony/Workspace/dashboard/.vibe/plans/20261221-190215-tablet-graphic-refactor-plan.md`
- **Save verification:** verified by reading the saved file back in full and checking `git status --short`; only this plan artifact is untracked.
- No application implementation file, test, configuration, product documentation, dependency, database or service was changed during planning; only this plan artifact was created, and implementation has not started.
- The next agent must read this plan first, verify that the branch/worktree and referenced files have not materially changed, then follow the steps in order. It must not invent missing decisions; stop and report any stated blocker or material mismatch. Implementation requires explicit user approval.

## Revision — 2026-12-21T19:26:28Z — Integrated slideshow and animated bidirectional transitions

- **Revision status:** Draft — awaiting user approval; the original plan above is preserved and this revision amends it.
- **Repository state at revision:** project root `/home/anthony/Workspace/dashboard`, branch `main` at `1acef8c`; the only untracked file is this plan artifact. No application code, tests, configuration, dependencies, databases or services have been changed.
- **New requirement:** put the slideshow in the same document as `/tablet` and replace full-page automatic navigation with ordered, animated transitions in both directions.
- **Operator’s clock decision:** the clock stays at the same position. It receives a black border/outline on the slideshow so it remains readable over any image. The weather block may also remain on the slideshow. This revision keeps the complete existing header fixed—clock, date and weather—and fades only the lower tablet regions. The former draggable slideshow clock is therefore not carried over; its stored position is ignored but not deleted.

### R1. Verified current slideshow behavior

1. `DashboardController::slideshow()` (`symfony/src/Controller/DashboardController.php:47-56`) renders `dashboard/slideshow.html.twig` with only `slideshowDurationSeconds`; `/tablet` renders a different template with `dashboardData()`.
2. `symfony/templates/dashboard/slideshow.html.twig` currently contains `<main class="slideshow-page" data-camera-publish data-auto-tablet>`, a full-screen link back to `/tablet`, `.slideshow-image` using `/api/slideshow/image?d=YYYYMMDD`, and a draggable `.slideshow-clock` linking back to `/tablet`.
3. `symfony/assets/dashboard.js:62-72` uses `window.location.replace()` in both directions. `DashboardSettingsService` supplies defaults of 900 s on tablet and 1200 s on slideshow, with the existing 60–86400 s validation. Data attributes carry milliseconds.
4. The current image error handler (`.slideshow-image`, `dashboard.js:74-83`) tries `/api/background` once. `SlideshowImageController` and `SlideshowImageService` provide the primary image with a 24 h server cache, a 15 s upstream timeout/20 s maximum duration and a 10 MiB limit. These backend contracts remain unchanged.
5. Current slideshow CSS (`.slideshow-page`, `.slideshow-target`, `.slideshow-image`, `.slideshow-clock`, `dashboard.css:905-953`) uses the same 8:5 dimensions as the tablet, `object-fit:contain`, a `#dfe5ec` background and an absolutely positioned draggable clock.
6. `camera.js:122-145` treats `[data-camera-publish]` as a headless publisher and automatically acquires the camera. Comments at `camera.js:123-125` and `:283-290` explicitly rely on full-page reloads re-registering/evicting the same client name. This cannot be preserved literally in one document.
7. `dashboard.js:781-867` implements drag positioning in localStorage key `slideshow-datetime-position`. The operator’s fixed-clock decision supersedes this behavior.
8. Both URLs are used beyond navigation: `symfony/public/notification-worker.js:106` sends push overlays only to `/tablet` and `/slideshow`; `notification-overlay.js:1` finds `.tablet-page, .slideshow-page`; `e2e/tests/notifications.spec.js:80-107` verifies overlay persistence; deep links such as `/slideshow?name=Cuisine` affect camera naming and post-login redirects.
9. Existing tests that must change or be added are `e2e/tests/screens.spec.js`, `notifications.spec.js`, `symfony/tests/Frontend/camera-publisher.test.cjs`, `DashboardControllerTest.php`, `DashboardSettingsServiceTest.php` and `AdminControllerTest.php`. No current PHPUnit test covers `SlideshowImageController` or `SlideshowImageService`.

### R2. Amendments to the original plan

- **Background ownership:** original §4.3 placed the weather gradient on `.tablet-page`. It must now be rendered on a dedicated absolute `.weather-background` layer so its opacity can be crossfaded independently with the slideshow image. Daypart/weather custom properties remain on the stage and inherit into that layer.
- **Navigation mechanism:** the original non-goal of unchanged auto-slideshow behavior is narrowed. The stored durations, defaults, validation and user-visible dwell times remain unchanged, but `location.replace()` is replaced by an in-page state machine and History API updates.
- **Template ownership:** original step 3 rebuilt only `tablet.html.twig`. Both routes must now render one shared stage with different initial views; direct `/slideshow` URLs remain valid and return 200 rather than redirecting.
- **Clock:** the fixed header required by the operator replaces the current draggable slideshow clock. Remove the integrated drag initialization, but do not remove or reset the old localStorage value.
- **Persistent content:** original transition wording faded every tablet element except time. The operator subsequently allowed weather to remain; this revision keeps the whole header fixed and fades the main three-column area, status strip, footer and timers only.

### R3. Shared controller and DOM structure

1. **NEW FILE** `symfony/templates/dashboard/stage.html.twig` contains the combined document. Reduce `tablet.html.twig` and `slideshow.html.twig` to thin wrappers extending it, preserving both existing template entry points.
2. Modify `DashboardController::tablet()` and `::slideshow()` so both supply `dashboardData()`, `slideshowDurationSeconds` and an `initialView` of `tablet` or `slideshow`, then render their respective wrapper. Add `slideshowDurationSeconds` to the shared data without changing either settings API.
3. The stage is `<main class="tablet-page dashboard-stage" data-view="{{ initialView }}">` with both millisecond dwell attributes, `data-auto-slideshow` and `data-slideshow-duration`. It also carries the daypart/weather/mode attributes from the original plan. Do **not** put `data-camera-publish` on this shared stage; integrated headless sharing derives from `data-view` and view-change events, not from a permanently present attribute.
4. Create these layers, in order:
   - `.weather-background` at z-index 0, `aria-hidden="true"`, containing the dynamic gradient;
   - `.slideshow-layer` at z-index 1, initially opacity 0 on tablet, with the `#dfe5ec` background, preloaded `.slideshow-image` using `object-fit:contain`, and the full-screen link back to `/tablet`;
   - `.tablet-fade` at z-index 2, containing the original plan’s main grid, status strip, footer and timers;
   - `.stage-header` at z-index 3, outside `.tablet-fade`, containing the fixed clock/date and weather button;
   - dialogs and notification overlays above all stage layers.
5. On slideshow, give the fixed clock a non-layout-affecting black outline: `outline:3px solid #000; outline-offset:8px; border-radius:14px`. Do not move or resize it. Keep weather fixed as permitted and add a dark text shadow only in slideshow for readability over arbitrary images; do not add a second border.
6. Remove the old slideshow CSS block from `dashboard.css` and place the integrated layer styles in `tablet.css`. Remove the obsolete drag code from `dashboard.js`; the fixed header replaces it. Manual links retain real `href`s so direct navigation still works without JavaScript.

### R4. Image readiness and failure behavior

- Start loading the primary `/api/slideshow/image?d=YYYYMMDD` image when the stage initializes, even while its layer has opacity 0; do not use lazy loading. Reuse one in-flight readiness promise and `img.decode()` where available.
- Preserve the current fallback exactly once: primary load/decode failure switches to `/api/background`; fallback failure marks the image unavailable. Do not change either image controller or cache.
- Before any automatic or manual transition to slideshow, await image readiness. If both images fail, abort the transition, keep the current view and URL, release the busy state and schedule the current view’s normal dwell timer again. Never start a fade into an unloaded or broken image.
- A direct initial `/slideshow` request that has no usable image degrades to the current weather background with the fixed header and an active return timer; it must not show a blank page. A later attempt may retry the primary image.

### R5. Transition state machine

Use native `Element.animate()` (Web Animations API), with an immediate fallback when it is unavailable. No dependency is added. Proposed constants, subject to approval with this revision:

```text
CONTENT_FADE_MS = 500
BACKGROUND_FADE_MS = 800
EASING = ease-in-out
```

Expose stable `data-view="tablet|slideshow"` and transitional `data-phase` values so tests can observe ordering.

**Tablet → slideshow:**

1. Guard against a duplicate transition, clear the single dwell timer, set `aria-busy="true"`, disable stage pointer input and close any open tablet dialog.
2. Await image readiness as specified in R4, then dispatch `dashboard:viewwillchange` with `{ view: 'slideshow' }` so the camera reconciles before the first visual phase. An image failure aborts before this event and leaves the camera unchanged.
3. `content-out`: fade `.tablet-fade` from opacity 1 to 0 over 500 ms. `.stage-header`, including clock/date/weather, remains opacity 1 and at the same coordinates.
4. `background-in`: crossfade `.weather-background` from 1 to 0 and `.slideshow-layer` from 0 to 1 over 800 ms. Apply the clock’s black outline at the start of this phase so it is protected as the image appears.
5. Finalize `data-view="slideshow"`, make tablet content inert/hidden, restore input only to slideshow controls, update history and start the slideshow dwell timer.

**Slideshow → tablet:**

1. Guard/clear/busy as above, recompute the current weather context and dispatch `dashboard:viewwillchange` with `{ view: 'tablet' }` before the first visual phase.
2. `background-out`: crossfade `.slideshow-layer` from 1 to 0 and `.weather-background` from 0 to 1 over 800 ms. Remove the clock outline at the start of this phase.
3. `content-in`: fade `.tablet-fade` from 0 to 1 over 500 ms while the header remains fixed and visible.
4. Finalize `data-view="tablet"`, remove slideshow inertness, restore tablet input, update history and start the tablet dwell timer.

Additional rules:

- The header is never included in either opacity animation. Its clock/date/weather remain visible throughout both sequences.
- Use `fill:'forwards'` only during a phase; on completion cancel the temporary animation and let stable CSS classes own the final opacity, avoiding accumulated inline styles.
- Ignore repeated manual/automatic requests while busy. If `popstate` arrives during a transition, queue only the latest requested view and run it after the current sequence; never run overlapping sequences. When a popstate is queued, suppress the current sequence’s own history write so the queued transition alone determines the final URL.
- Automatic transitions use `history.replaceState`, matching the old `location.replace` history behavior. Manual link transitions use `pushState`; `popstate` uses neither. On a non-busy `popstate`, map `location.pathname` (`/tablet` or `/slideshow`) to the target view and run the transition with no history write. Preserve the current query string, including `name` and `facing`, when constructing the target URL.
- Update history at sequence completion. Both `/tablet` and `/slideshow` remain valid direct URLs and service-worker client paths.
- One dwell timer exists at a time. Its full configured duration starts after a transition completes; transition time is not deducted from the 900/1200 s defaults. Initial direct-page dwell starts at initialization. Ordinary widget interaction does not reset dwell, matching current behavior.
- With `prefers-reduced-motion: reduce` or no WAAPI support, perform the same logical state/order changes immediately with no opacity animation. Image readiness, camera changes, history and dwell behavior still apply.

### R6. Camera behavior on one document

Refactor `symfony/assets/camera.js`; merely leaving `data-camera-publish` in the combined DOM would incorrectly auto-start the camera on initial `/tablet` and could overwrite the manual preference.

- Read the stage’s initial `data-view` during `initCameraPublisher()` and listen for a `dashboard:viewwillchange` CustomEvent carrying `{ view }` for subsequent changes. This avoids missing an initial event because `app.js` currently imports `dashboard.js` before `camera.js`. Remove the static integrated-headless detection based on `[data-camera-publish]`.
- Change the existing functions to `activateSharing({ persist = true } = {})` and `stopSharing({ persist = true } = {})`. Guard the current localStorage writes at `camera.js:439` and `:460` with `persist`; view-change handlers must call both with `persist:false`, while the manual toggle click keeps the default `true`. Reconcile the label even when no stream exists.
- Separate `manualSharingEnabled` (tablet toggle/localStorage), `headlessSharingEnabled` (integrated slideshow) and the existing camera-node flag. Actual desired sharing is their logical OR.
- After image readiness, entering slideshow sets headless sharing true and calls acquisition with `persist:false`. This preserves the current slideshow’s automatic camera behavior without writing `camera-sharing-enabled` merely because a hidden tablet toggle exists.
- Returning to tablet sets headless sharing false. If the manual preference is OFF, stop only the headless-acquired stream without changing localStorage; if it is ON, keep a valid existing stream/socket. Reacquire only when `manualSharingEnabled || cameraNode` is true and the current stream is absent or dead. The toggle label always reflects actual state when it becomes visible again.
- Keep one publisher socket across in-page view changes; do not force the old reload-based eviction/re-registration. Update the comments that currently describe that behavior. Camera-node behavior and the WebSocket contract remain unchanged.
- Initial `/tablet` still acquires nothing unless the stored manual choice is ON. Direct initial `/slideshow` auto-shares with `persist:false` even when its image is unavailable, matching the old page-load behavior; the R4 weather degradation does not suppress that direct-load camera behavior. By contrast, an aborted in-page transition never emits the view-change event and never changes camera state. Entering slideshow can therefore temporarily activate a camera whose manual preference is OFF, exactly as the old separate slideshow did; this privacy-sensitive behavior must be covered by tests and called out in documentation.

### R7. Notifications, deep links and other consumers

- Keep both pathnames in `symfony/public/notification-worker.js`; no worker schema change is required. The shared stage retains `tablet-page`, so the existing `.tablet-page, .slideshow-page` selector in `notification-overlay.js` already matches and needs no change.
- Keep overlays outside the fading layers so they behave as they do on the current slideshow and persist in sessionStorage across in-page transitions.
- Preserve `/slideshow?name=…`, `facing=…`, post-login `requestUri` redirects, the admin “Slideshow” link and the camera page’s slideshow link by rendering the shared stage directly on `/slideshow`.
- Update `e2e/tests/notifications.spec.js` to exercise one leg through the in-page transition and assert the same document and overlays survive; retain direct `goto()` coverage for both URLs.

### R8. Ordered changes to the original implementation steps

1. **Controller/shared template:** implement R3 in `DashboardController.php`, **NEW** `stage.html.twig`, and the two existing wrappers. Validation: direct `/tablet` and `/slideshow` return 200 with the correct initial `data-view`; anonymous login and `/slideshow?name=cuisine` redirect tests still pass.
2. **Layers/styles:** implement R3–R4 in `tablet.css`, `app.js` and `dashboard.css`; move the weather gradient off the stage itself. Validation: Twig lint, AssetMapper compile and computed z-index/opacity checks at both stable views.
3. **Image manager:** refactor the current `.slideshow-image` error handler in `dashboard.js` into the single readiness/fallback flow in R4. Validation: primary success, primary failure + fallback success, and double failure tests prove no fade starts without a usable image.
4. **State machine:** replace `dashboard.js:62-72` auto-navigation and integrate the original clock/weather updates with R5. Add pure phase-order helpers to `tabletLogic.js` if useful, following its existing UMD pattern. Validation: Node phase-order/reduced-motion tests and Playwright sequence/history/dwell tests.
5. **Camera:** implement R6 in `camera.js` and extend `camera-publisher.test.cjs` with initial-tablet OFF, slideshow auto-ON without persistence, return-to-manual-OFF, return-to-manual-ON and camera-node regression cases. Validation: targeted frontend tests exit 0 and no view change writes the manual preference unintentionally.
6. **Fixed clock/consumers:** remove obsolete drag code and preserve both worker paths, the existing overlay selector and query strings. Validation: notification worker tests, notifications E2E and deep-link tests pass.
7. **Browser coverage:** extend `screens.spec.js` for phase order, persistent header opacity/position, clock outline, no document reload, auto/manual/popstate history, reduced motion, image failure and both direct routes. Retain all existing overflow viewports for both paths.
8. **Documentation:** update `README.md`, `docs/API_BACKEND.md` settings notes, `docs/LOCAL_SETUP.md`, `docs/TESTING.md`, `QWEN.MD` and camera comments/documentation to describe one document, fixed header/clock, dwell timing and the absence of reload-based camera eviction. Do not change the WebSocket contract.
9. **Final validation:** rerun original §6 exactly as amended by R9 (without duplicate Node/browser sets), inspect the complete diff/status and manually verify both transition directions on the physical tablet. Do not deploy.

### R9. Additional acceptance criteria and commands

- [ ] The same document survives both transitions; no `location.replace`, reload or navigation entry is created for automatic transitions.
- [ ] Tablet → slideshow always orders content fade before background crossfade; reverse always orders background crossfade before content fade.
- [ ] Clock/date/weather stay at identical coordinates and opacity 1 throughout; only the lower tablet regions fade. The clock has a black outline only on slideshow.
- [ ] No transition starts until an image is ready; double failure leaves the current view intact and direct slideshow degrades to weather.
- [ ] Automatic/manual/popstate history, query strings, 900/1200 s dwell settings and reduced motion behave as specified.
- [ ] Camera automatic slideshow sharing does not overwrite the manual preference; initial tablet remains silent when manual sharing is OFF.
- [ ] Push overlays, deep links, admin/camera links and both direct URLs continue working.

Run every original §6 command with these replacements/additions: the four-file Node command below **replaces** the original two-file Node command, the two PHPUnit files are additions, and the expanded Playwright command **replaces** the original three-file browser command. Do not run duplicate Node or browser sets.

```bash
cd /home/anthony/Workspace/dashboard
snip -- docker run --rm -v /home/anthony/Workspace/dashboard/symfony:/app:ro -w /app node:22-alpine node --test tests/Frontend/tablet-logic.test.cjs tests/Frontend/assets.test.cjs tests/Frontend/camera-publisher.test.cjs tests/Frontend/notification-worker.test.cjs
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Service/DashboardSettingsServiceTest.php
snip -- docker compose -f compose.yml exec --workdir /var/www/html php php bin/phpunit tests/Controller/AdminControllerTest.php

cd /home/anthony/Workspace/dashboard/e2e
snip -- npx playwright test tests/screens.spec.js tests/heating.spec.js tests/authentication.spec.js tests/notifications.spec.js
```

For sequence tests, record `data-phase` mutations and computed opacities, and set a window marker to prove the document was not replaced. Use Playwright’s clock for dwell timers and real WAAPI completion for the short 500/800 ms phases; do not add long sleeps. Test reduced motion separately with `page.emulateMedia({ reducedMotion: 'reduce' })`.

### R10. Revision risks and confidence

1. **Camera privacy/behavior (high impact):** slideshow auto-sharing remains intentional but must never persist a manual OFF choice or leave a headless-only stream running after return to tablet.
2. **Fixed clock (medium impact):** draggable positioning is intentionally abandoned per the operator’s choice; old stored coordinates are ignored, not erased.
3. **Header readability (medium impact):** the black clock outline and slideshow-only weather text shadow require visual verification over light and dark images.
4. **Async complexity (medium impact):** image decoding, busy guards and queued `popstate` can race. A single in-flight image promise, one transition at a time and phase-mutation tests are required.
5. **Browser support (medium impact):** WAAPI failure or old WebViews must fall back to immediate logical transitions; reduced motion never traps the page in a busy state.
6. **Push client URL matching (medium impact):** retaining both paths should preserve worker matching, but History API behavior must be proven by the notifications E2E rather than assumed.
7. **Transition durations (low impact):** 500/800 ms are proposed because the operator did not specify timings; approval of this revision approves them.

**Revision confidence: Good.** Both current pages, image flows, camera side effects, settings, notification consumers and tests were traced, and the fixed-clock decision is explicit. Remaining uncertainty is limited to real-browser animation timing, physical-tablet readability and WebRTC behavior, all covered by required validation.

The complete plan remains at `.vibe/plans/20261221-190215-tablet-graphic-refactor-plan.md` (`/home/anthony/Workspace/dashboard/.vibe/plans/20261221-190215-tablet-graphic-refactor-plan.md`). No implementation has started; the next agent must read the original plan and this revision together, recheck the worktree, and stop on any material mismatch.

## Revision — 2026-12-21: equipment animations in evening/night mode

The operator explicitly requested that the equipment animations also remain visible in evening/night mode. This supersedes the mode restriction in original §4.6 only: heating, water-heater and solar icons remain visible in both presentations, while their animations still depend on the corresponding real equipment state (`data-heating` / `data-state`). The solar evening presentation retains its `Solaire hier` content and includes the animated flow. Reduced-motion behavior is unchanged. `e2e/tests/stage-animations.spec.js` covers this behavior.
