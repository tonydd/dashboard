# LLM-assisted solar production forecast (daily) + yesterday's production in the widget

- **Status:** Draft — awaiting user approval
- **Created:** 2026-12-16 15:43 (Europe/Paris), planning session only, no implementation
- **Project root:** `/home/anthony/Workspace/dashboard` (git branch `main`)
- **Component (registry id):** `dashboard` (Symfony 7 / PHP 8.4, prod `dashboard-prod` on public-server, manual deploy)
- **LLM consumer:** `research-middleware` / `local-research-llm` on home-server, reached from prod php through `middleware-bridge` → `research-tunnel`

## 1. Objective and scope

### Desired outcome

A new backend component computes, **once a day before sunrise**, a kWh production forecast for today and the next 3 days, using:

1. the production of the previous days (integration of `solar_stat`, the local collector's W samples);
2. the same period of the previous year (same integration over a window around `today − 365 d`);
3. the weather forecast already available (OpenWeatherMap One Call 3.0 through `DashboardFeedService::weather()`);
4. the **local LLM only** (llama.cpp behind `research-middleware`, no Mistral cloud, per the operator's decision).

The tablet widget keeps showing live watts (unchanged SSE) and additionally displays:

- **today's forecast in kWh** (new value, more accurate than the current `forecast.solar` figure);
- **yesterday's total production in kWh** (new).

`forecast.solar` is **no longer called hourly**: it becomes a once-a-day fallback figure (the operator asked for "not hourly, do the forecast once a day before sunrise").

### Non-goals

- No hourly production curve in the widget (daily kWh only).
- No intraday re-run/adjustment of the forecast (single 04:45 run); a midday re-run is listed as an optional follow-up.
- No Mistral/cloud LLM path for this feature (local only). `MistralApiClient` is left untouched.
- No new external API and no new API key: weather stays OpenWeatherMap One Call 3.0.
- No historical re-computation/backfill of past forecasts, no accuracy dashboard.
- No change to the collector, to MQTT, or to `solar_stat` ingestion/retention.

### Observable acceptance criteria

1. `GET /api/solar/forecast/advice` returns `200` with a payload containing `days[]` (4 entries: today … today+3) and `yesterday` and `history[]`, after the 04:45 run (or after the manual command).
2. The `/tablet` solar widget shows `Prévision : X kWh aujourd'hui` and `Hier : Y kWh`, where X comes from the new payload (not from `forecast.solar`), with one decimal and a French decimal comma.
3. With the local LLM unreachable (503/timeout/invalid JSON), the same payload is still stored with `source: "baseline"`, `available: true`, and the widget shows the baseline number plus a discreet mention that the LLM did not contribute.
4. With the weather API unreachable, the payload stores `available: false` and the widget falls back to the `forecast.solar` daily figure (or shows nothing if that too is missing).
5. The daily kWh computation is validated against synthetic series (constant power, dedupe-merged samples, sampling gap, DST day) in PHPUnit.
6. The scheduler runs both solar forecast messages once a day (04:30 and 04:45), not hourly, and the advice message is handled on the `async` transport so the scheduler tick is not blocked.

## 2. Repository context and state

- **Worktree:** one untracked file only, `.vibe/plans/20261216-145935-mail-sending-mechanic-plan.md` (unrelated, user-owned; must not be touched). Branch `main`, latest commit `932e5aa` ("sunset: retrait du minichat …").
- **Applicable instructions:** `/home/anthony/Workspace/dashboard/AGENTS.md` (French repo: user-facing strings, templates, comments and docs in French; no full suites locally; `KeyValue` for state; LLM system prompt must stay constant; never deploy from an agent) and `~/.vibe/AGENTS.md`.
- **Technologies verified in the repo:** Symfony 7 / PHP 8.4 (`symfony/composer.json` not re-read; framework usage confirmed by code), Doctrine ORM + migrations, Symfony Scheduler + Messenger (Valkey transport), Symfony HttpClient, Twig + Symfony AssetMapper (`asset-map:compile`), PHPUnit, Playwright E2E, Node `node:test` front tests.
- **Wiring verified:** `symfony/config/services.yaml:79` `appTimezone: '%env(string:APP_TIMEZONE)%'` (default `Europe/Paris` in `symfony/.env.example:9`, `compose.yml:15`), `services.yaml:81-96` OpenWeather params, `services.yaml:105-112` `researchMiddlewareUrl`/`researchMiddlewareToken`/`mistralApiKey`/`mistralModel`, `services.yaml:57-61` solar forecast params.
- **Areas inspected:** `SolarForecastService`, `SolarService`, `SolarStat` + repository, `SolarController`, `DashboardController::dashboardData()`, `ScheduleProvider`, solar handlers/messages, `tablet.html.twig` solar widget, `dashboard.js` SSE + `refreshEndpoint()`, `WeatherSnapshotService`, `DashboardFeedService::weather()`, `KeyValueRepository`, `ChatMiddlewareClient::chat()`, `MistralApiClient::chat()`, `security.yaml`, `messenger.yaml`, `SolarForecastServiceTest`, `SolarStreamControllerTest`, `deploy-prod.sh` (migrations at line 117), `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md`, `interfaces/eurooffice-ai-plugin--dashboard--ai-proxy.md`, `interfaces/dashboard--widgets--sse.md`, registry `INDEX.md`.
- **Not verified / explicitly excluded:** no server or production access was used, and the dev compose stack is **not running** (`docker compose ps` empty), so no query was executed against `solar_stat`. The actual data volume, the earliest sample and the stored timezone are therefore **assumptions to confirm in step 0** below. The home-server LLM model currently loaded was not probed at runtime.

## 3. Existing implementation

### 3.1 Current forecast (to be demoted to daily fallback)

- `symfony/src/Service/SolarForecastService.php` — `GET https://api.forecast.solar/estimate/{lat}/{lon}/{tilt}/{azimuth}/{kwp}` (`:29-31`), 20 s timeout, kWp either `SOLAR_FORECAST_KWP` or estimated as `ceil(maxProduction/1000 / 0.25) × 0.25` from `SolarStatRepository::findMaxProduction()` (`:236-258`), coordinates from `OPENWEATHERMAP_LAT/LON` with home fallback `48.9374463 / 7.8842704` (`:36-39`, `:212-225`). Stores **Wh** per day under `KeyValueKey::SolarForecast` (`:103-116`), shape `{ts, available, daily:{Y-m-d: Wh}, peakWatts, peakHour, params}`; `markUnavailable()` writes `{ts, available:false}` (`:259-271`).
- Scheduling: `ScheduleProvider.php:55` `RecurringMessage::cron('25 * * * *', new SolarForecastMessage())` → `SolarForecastHandler` → `update()`.
- Read side: `SolarController::forecast()` route `GET /api/solar/forecast` (`:36-40`), plus `DashboardController::dashboardData()` line `:139` injects `solarForecast` into the Twig data of `/tablet` (and `/status`, `/slideshow` share `dashboardData`).

### 3.2 Production history

- Entity `symfony/src/Entity/SolarStat.php`: `id`, `ts` (`DATETIME_MUTABLE`), `production` (float, **W**, AC output). No index on `ts` (migration `Version20250308163914.php:24`: `PRIMARY KEY(id)` only).
- Ingestion: `SolarController::recordMeasurement()` (`POST /api/solar/measurements`, bearer `SOLAR_PUSH_TOKEN`, `security.yaml:39`) → `SolarService::recordProduction()` (`SolarService.php:205-227`). **Important:** identical consecutive values are *merged* — the existing row's `ts` is moved forward instead of inserting a duplicate (`:207-211`). So a row means "this value was still current at `ts`", and the correct integration is a **backward interval**: each row covers `[previous_ts, ts]` with its own value.
- Writes outside the daylight window are filtered by `SolarService::isSolarProductionPeriod()` (monthly sunrise/sunset table, `:186-215`); a call outside it only refreshes `KeyValueKey::Solar` (`recordCurrentProduction`). Consequence: an overnight gap between the last dusk sample and the first dawn sample — integration must **cap the interval**.
- `SolarStream` pushes `KeyValueKey::Solar` changes to the tablet over SSE (`GET /api/solar/stream`).

### 3.3 Weather

- `DashboardFeedService::weather()` (`symfony/src/Service/DashboardFeedService.php:40-...`): `GET {OPENWEATHERMAP_API_URL}` with `lat, lon, appid, units, lang`, 8 s timeout, returns the decoded One Call 3.0 payload or `null`; called by `WeatherSnapshotService` every 15 min (`ScheduleProvider.php:46`) plus by `/api/weather`.
- `KeyValueKey::Weather` stores **only** `{temperatureCelsius, observedAt}` (`WeatherSnapshotService.php:38-41`) — the daily/hourly forecast arrays are **not** persisted, so the new service must call `DashboardFeedService::weather()` itself (one call per day, negligible quota).

### 3.4 Local LLM path

- `ChatMiddlewareClient::chat(array $messages, int $maxTokens = 2000, float $temperature = 0.3, ?string $level = null): string` (`symfony/src/Service/Chat/ChatMiddlewareClient.php:67`): `POST {RESEARCH_MIDDLEWARE_URL}/v1/chat/completions`, Bearer `RESEARCH_MIDDLEWARE_TOKEN`, payload `{model:'local', messages, max_tokens, temperature, stream:false, cache_prompt:true}`, **timeout hard-coded `self::TIMEOUT_SECONDS = 600`** (`:20`), throws `ChatMiddlewareException` on 409 (busy), 503 (unavailable) or invalid/empty answer.
- Token-budget invariant (middleware contract, 2026-12-15): the home-side profile `local` **overrides** `max_tokens` (4096) and a reasoning backend counts its thinking inside that budget, so no `max_tokens` tuning is required from our side and `level` must stay `null` (default profile `local`).
- When `CONTEXT_INJECTION_ENABLED=true` (home-side), `research-middleware` injects a large context block at the head of the **first system message**: our instructions must survive that, so the JSON contract is restated at the very end of the user message.
- `docs/PROMPT_CACHE.md` rule (AGENTS.md "Règles critiques"): the system prompt of a mode must be constant, everything variable goes at the end of the user message.

### 3.5 Widget rendering

- `symfony/templates/dashboard/tablet.html.twig:57-67` — `<article class="widget" data-widget="solar">` with `<strong>{{ solar.production }} W</strong>` and an existing forecast paragraph `Proposition` = `<p class="widget-detail">Prévision : {{ (solarForecast.daily[today] / 1000)|number_format(1, ',') }} kWh aujourd'hui</p>`.
- `symfony/assets/dashboard.js:382-413` — SSE handler `renderSolar()` targets **`document.querySelector('[data-widget="solar"] strong')`** (first `<strong>` in the widget) and rewrites its `textContent`; it also manages widget state/border colour and error messages.
- `dashboard.js:364-378` — generic `refreshEndpoint(endpoint, selector, render)` helper (fetch + JSON + `setWidgetError`/`clearWidgetError`), used by thermor, air quality, fuel, weather, news… with their own timers.
- The forecast paragraph is currently **server-rendered only**: a tablet left open for days would never refresh it.

## 4. Recommended technical design

### 4.1 Architecture (one new pipeline, three deterministic building blocks + LLM refinement)

```
04:30  SolarForecastMessage        → forecast.solar daily fallback   (unchanged service, new cadence)
04:45  SolarForecastAdviceMessage  → async transport → SolarForecastAdviceService
                                     ├─ SolarDailyEnergy (solar_stat → kWh/day, Paris days)
                                     ├─ SolarClearSkyModel (physics: kWh/m²/day on the tilted plane)
                                     ├─ weather forecast (DashboardFeedService::weather)
                                     ├─ baseline kWh = clearSky × PR_clear × f(clouds) × f(rain)
                                     ├─ ChatMiddlewareClient::chat (factors 0.6–1.4, JSON)
                                     └─ KeyValueKey::SolarForecastAdvice
tablet: Twig first paint from KeyValue  +  GET /api/solar/forecast/advice refreshed every 15 min
```

Rationale: the **deterministic baseline carries the accuracy** (site geometry, real irradiance seasonality, empirical performance ratio, cloud attenuation), and the LLM only applies a **bounded per-day correction factor** derived from the observed history. A small local model can produce a factor reliably; it cannot be trusted to produce absolute kWh, and an out-of-range answer is rejected wholesale instead of being clamped into a plausible-looking lie.

### 4.2 Key decisions (and alternatives rejected)

| Decision | Reason |
|---|---|
| New `KeyValueKey::SolarForecastAdvice` instead of extending `SolarForecast` | `SolarForecast.daily` is in **Wh** (divided by 1000 in Twig); reusing the key with kWh would silently corrupt the existing consumer, and two producers writing one key would race. A separate key keeps forecast.solar's payload byte-identical (rollback = ignore the new key). |
| Clear-sky model computed in PHP, no new external API | The site geometry (48.94 N, tilt 35°, azimuth 0) is already configured; OWM One Call 3.0 gives clouds/pop/uvi but no irradiance. Open-Meteo (free, `shortwave_radiation`) was considered and rejected: a new external dependency, new contract, new failure mode, for a benefit the empirical `PR_clear` already captures. |
| LLM returns **factors**, not kWh | Smaller arithmetic burden for a ≤8B model, natural clamping, and the physics baseline remains the reference. |
| Whole answer rejected if any factor is missing/out of range | Partial application of a malformed answer is indistinguishable from a silent bug. |
| Advice runs on the `async` transport | The scheduler worker is sequential and its cron triggers are anchored to wall-clock: a 2–5 min LLM call inside that worker would skip minute-level ticks (`NotificationSweep`, …). Documented pitfall in `ScheduleProvider.php:34-40`. |
| Local LLM only (operator decision) | No cloud egress of production data, no cost; degraded mode is explicit (`source: baseline`) rather than hidden. |

### 4.3 Data contract — `KeyValueKey::SolarForecastAdvice` (new enum case `solar_forecast_advice`)

All energies are **kWh**, rounded to 1 decimal; ratios are unitless rounded to 2 decimals.

```json
{
  "ts": "2026-12-16T04:45:11+01:00",
  "available": true,
  "source": "llm",                       // "llm" | "baseline" | "baseline_llm_rejected"
  "model": "local",                      // LLM identifier, never a secret
  "comment": "Ciel couvert le matin, éclaircies en fin de journée : production faible mais proche d'hier.",
  "params": { "lat": 48.9374463, "lon": 7.8842704, "kwp": 4.25, "tilt": 35, "azimuth": 0,
              "prClear": 0.82, "historyDays": 14, "llmTimeoutSeconds": 300 },
  "days": [
    { "date": "2026-12-16", "kwh": 4.2, "baselineKwh": 3.9, "clearSkyKwh": 6.9,
      "clouds": 0.72, "pop": 0.35, "factor": 1.08, "confidence": "moyenne" }
  ],
  "yesterday": { "date": "2026-12-15", "kwh": 5.4, "clearSkyKwh": 6.8 },
  "history": [ { "date": "2026-12-02", "kwh": 5.1, "clearSkyKwh": 6.6 } ],
  "lastYear": [ { "date": "2025-12-16", "kwh": 3.8, "clearSkyKwh": 6.8 } ],
  "llm": { "attempted": true, "ok": true, "durationMs": 42310, "error": null }
}
```

`available: false` payload (weather unavailable, or no history at all): `{ts, available:false, source:"none", error:"..."}` — the widget then falls back to `KeyValueKey::SolarForecast` (forecast.solar), as today.

`history` and `lastYear` are carried in the payload so the calibration is auditable and so a future accuracy view can compare `kwh` vs observed without a new table.

### 4.4 Baseline model (exact specification)

Given Paris day `D` (the day whose total we integrate), site `lat φ`, `lon`, panel `tilt β = SOLAR_FORECAST_DECLINATION`, `azimuth γp = SOLAR_FORECAST_AZIMUT` (0 = due south, positive = west), `kwp` (same resolution as today: `SOLAR_FORECAST_KWP` else `estimateKwp()`).

1. **Solar geometry** for day-of-year `n` (Spencer):
   `γ = 2π(n−1)/365`
   `δ = 0.006918 − 0.399912cosγ + 0.070257sinγ − 0.006758cos2γ + 0.000907sin2γ − 0.002697cos3γ + 0.00148sin3γ`
   `ωs = acos(−tanφ·tanδ)` (clamp inside `[−1,1]`; `ωs = 0` for polar night, `π` for midnight sun).
   Sunrise/sunset local time (cosmetic, displayed): `solarNoon ± ωs·12/π` hours, with solar noon `= 12:00 + (15° − lon)·4 min` (equation of time ignored, < 30 min effect on labels only).
2. **15-minute numeric integration over the day** (`k` from `−ωs` to `+ωs`, step `Δω = 15° = π/12`), unit solar vector (east, north, up) with hour angle `ω`:
   `sE = −cosδ·sinω`, `sN = sinδ·cosφ − cosδ·sinφ·cosω`, `sU = sinδ·sinφ + cosδ·cosφ·cosω` (= `cosθz`).
   Skip the step when `sU ≤ 0.01`.
   Clear-sky global horizontal (Haurwitz): `GHI = 1098 · sU · exp(−0.057 / sU)` (W/m²).
   Diffuse fraction fixed at 0.20 for clear sky: `Hb = 0.80·GHI`, `Hd = 0.20·GHI`, `DNI = Hb / sU`.
   Panel normal: `nE = sinβ·sinγp`, `nN = −sinβ·cosγp`, `nU = cosβ`; `cosAOI = sE·nE + sN·nN + sU·nU`.
   `POA = DNI·max(0, cosAOI) + Hd·(1 + cosβ)/2` (isotropic sky).
   `clearSkyKwhPerM2 += POA · 900 / 3_600_000`.
3. `clearSkyKwh = clearSkyKwhPerM2 × kwp` (the panel area is folded into `kwp`/PR; this keeps the model in the same "kWh per kWp installed" space as production and makes `PR_clear` interpretable).
4. **Empirical clear-sky performance ratio** `PR_clear` over the last `historyDays` (14) days with data: for each past day compute `clearSkyKwh` with the same model (needs no historical weather) and `observedKwh` from `SolarDailyEnergy`; ratio `r = observedKwh / clearSkyKwh` for days with `clearSkyKwh ≥ 1.0`; `PR_clear =` **80th percentile** of the ratios, clamped to `[0.35, 1.05]`. Default `0.75` when fewer than 5 usable days.
   (Percentile, not mean: the point is the site's *best-case* efficiency; clouds are applied separately.)
5. **Cloud and rain attenuation** for a forecast day: nominal day-time cloud fraction `c ∈ [0,1]` — from `hourly[]` entries whose `dt` lies between `daily[].sunrise` and `daily[].sunset` (`mean(hourly[].clouds)/100`) when the hourly window covers the day (today/tomorrow), otherwise `daily[].clouds/100`; `pop = daily[].pop` (0..1).
   `baselineKwh = clearSkyKwh × PR_clear × (1 − 0.75·c³) × (1 − 0.15·pop)`, rounded to 0.1 kWh.
6. **LLM correction**: `kwh = round(baselineKwh × factor, 1)`, `factor` from the LLM, clamped by *validation* to `[0.6, 1.4]`; hard ceiling `kwh ≤ clearSkyKwh × 1.05`.

### 4.5 LLM contract (local, one call per day)

- Call: `ChatMiddlewareClient::chat($messages, maxTokens: 2048, temperature: 0.1, level: null)`.
- **System message (constant, French, no variable content — KV-cache rule):** role ("tu es un analyste de production photovoltaïque"), site description (48.94 N / 7.88 E, 4.25 kWc, inclinaison 35°, azimut 0 = sud), the *only* task ("renvoyer un facteur de correction par jour, entre 0.6 et 1.4, appliqué à une prévision de référence"), the note that previous years are scarce, the output format reminder, and "réponds uniquement avec le JSON, sans texte autour".
- **User message (variable, ends with the contract):** compact tables
  - `Date / Prévision de référence (kWh) / Ciel clair (kWh) / Couverture nuageuse (%) / Risque de pluie (%)`
  - `14 derniers jours : date / production observée (kWh) / ciel clair (kWh) / ratio`
  - `Même période l'an dernier : date / production observée (kWh) / ciel clair (kWh)` (empty → "aucune donnée")
  - then the exact contract: `{"facteurs": {"YYYY-MM-DD": 1.05, ...}, "commentaire": "une phrase en français"}` for **exactly** the listed dates.
- **Parsing/validation (all-or-nothing):** strip markdown fences, extract the first `{…}` block, `json_decode`; require every forecast date present, each value numeric and within `[0.6, 1.4]`, `commentaire` a string ≤ 300 chars (truncate, never fail on it). Any violation → `source: "baseline_llm_rejected"`, `llm.ok = false`, `llm.error` = short reason; the baseline numbers are stored unchanged.
- **Failure handling:** `ChatMiddlewareException` (409 busy, 503 down, invalid) or any `Throwable` → log warning, store `baseline`, `available: true`. The handler must **not throw** for these expected degradations (async retries would just repeat a 5-minute call); it returns normally.
- **Timeout:** add an optional `?int $timeoutSeconds = null` parameter to `ChatMiddlewareClient::chat()` (default keeps `self::TIMEOUT_SECONDS = 600`; added symmetrically to `chatStream()`), and pass `300`. This is the only change to an existing class and is backward compatible.

### 4.6 Scheduling

- `ScheduleProvider.php:55`: change `cron('25 * * * *', SolarForecastMessage)` → `cron('30 4 * * *', SolarForecastMessage)` (comment updated: forecast.solar is now the daily fallback, source is called once a day to respect the free quota).
- New `RecurringMessage::cron('45 4 * * *', new SolarForecastAdviceMessage())` — 04:45 is before sunrise all year at this latitude (earliest sunrise ≈ 05:40 in June), after the day boundary, and leaves 15 min for the fallback job.
- `symfony/config/packages/messenger.yaml` routing: add `App\Scheduler\Message\SolarForecastAdviceMessage: async`.
- Operational note (AGENTS.md): after deploying, `docker compose restart messenger scheduler`; the deploy script runs `doctrine:migrations:migrate` (`scripts/deploy-prod.sh:117`), so the new index migration is applied automatically on the next owner-run deploy (never by an agent).

## 5. Ordered implementation steps

Each step is independently validatable. Steps 1→3 can be done in this order only (2 and 3 need 1's helper for real data but can be unit-tested independently).

### Step 0 — Pre-implementation verification (read-only, manual, do first)

Confirm the two assumptions the design depends on. Run against the dev stack (`docker compose -f compose.yml up -d`), not prod:

```sql
SELECT MIN(ts), MAX(ts), COUNT(*) FROM solar_stat;
SELECT DATE(ts) d, COUNT(*) c, MAX(production) mx, HOUR(MAX(ts)) h FROM solar_stat GROUP BY d ORDER BY d DESC LIMIT 5;
SELECT @@global.time_zone, NOW(), UTC_TIMESTAMP();
```

Decision rules:
- `MAX(ts)` close to `NOW()`/`UTC_TIMESTAMP()` tells whether PHP writes UTC (expected: **UTC**, because no `date.timezone` is configured in `Docker/php/*` and `new \DateTime()` in `SolarService::recordProduction()` uses PHP's default). Cross-check with the peak hour: the daily `MAX(production)` should fall around 11–12 h (UTC) in summer / 12–13 h in winter for Paris. Record the finding in a comment of `SolarDailyEnergy` and in `docs/SOLAR_FORECAST.md`.
- `MIN(ts)` (expected ≈ 2025-03) decides whether the "previous year" input is available; if the earliest day is later than `today − 365`, `lastYear` will legitimately be empty and the prompt says so.

If the peak-hour check contradicts the UTC reading, bucket days with `+02:00` instead (constant, see step 1) and document it. **Do not** use MySQL named timezones (`CONVERT_TZ(..., 'UTC', 'Europe/Paris')`) unless the timezone tables are loaded.

### Step 1 — `SolarDailyEnergy` (new service) + index migration

**Target:** **NEW FILE** `symfony/src/Service/Solar/SolarDailyEnergy.php`.

- Constructor: `Connection $connection`, `string $appTimezone`.
- `dailyTotals(\DateTimeImmutable $from, \DateTimeImmutable $to): array<string, float>` — Paris-day → kWh, ascending order, one entry per day in `[$from, $to]` **that has samples** (absent days are omitted, not zero-filled, so the caller can distinguish "no data" from "0 kWh"; the caller decides).
- Implementation: one DBAL query
  `SELECT ts, production FROM solar_stat WHERE ts >= :startUtc AND ts < :endUtc ORDER BY ts ASC`
  where `:startUtc`/`:endUtc` are `[$from 00:00 Paris, $to+1 00:00 Paris]` converted to the storage timezone (UTC per step 0). Then integrate in PHP with the **backward interval** rule that matches `SolarService::recordProduction()`'s dedupe:
  ```
  previous = null
  foreach row (ts, w):
      if previous !== null:
          dt = ts - previous.ts          // seconds
          if dt > 0 && dt <= 300:        // MAX_SAMPLE_INTERVAL_SECONDS
              energy[parisDay(previous.ts)] += previous.w * dt / 3_600_000   // W·s → kWh
      previous = row
  ```
  Declared constants: `MAX_SAMPLE_INTERVAL_SECONDS = 300` (the collector pushes every few seconds; a bigger gap means "unknown", and it also protects against the overnight gap left by `isSolarProductionPeriod()`), `MAX_RANGE_DAYS = 40` (guard: `InvalidArgumentException` above it, so a runaway call cannot scan years of rows).
- Also `observedDay(\DateTimeImmutable $day): ?float` — convenience wrapper for a single day (used by `yesterday`), returning `null` when the day has no samples.
- Missing days are *not* an error: log an info once per missing day in the range.

**NEW FILE:** `symfony/migrations/Version20261216094500.php` — `CREATE INDEX IDX_SOLAR_STAT_TS ON solar_stat (ts)` (`down()` drops it). Justified: range scans over an unindexed `ts` on a table holding years of several-second samples would full-scan; the daily job reads ~14 + ~14 days.

**Validation:** `symfony/tests/Service/Solar/SolarDailyEnergyTest.php` (**NEW**) with an in-memory fixture: insert synthetic `solar_stat` rows via DBAL (follow `symfony/tests/` existing DB setup; if the functional DB setup is unavailable in the repo's unit style, mock `Connection` with a `Result` of rows):
- 1000 W sampled every 5 min from 10:00 to 11:00 → `1.0` kWh (±0.02);
- dedupe-merged case: one row at 10:00 (800 W) then one row at 10:30 (800 W) → 0.4 kWh;
- gap of 45 min → that interval contributes 0;
- a 0 W dusk row followed by a 0 W dawn row next day → nothing counted across the night;
- range > 40 days → `InvalidArgumentException`.

### Step 2 — `SolarClearSkyModel` (new, pure)

**Target:** **NEW FILE** `symfony/src/Service/Solar/SolarClearSkyModel.php`.

- Pure, no dependencies, no I/O: `clearSkyKwhPerKwp(\DateTimeImmutable $day): float` implementing §4.4 items 1–3 exactly (Spencer declination, `ωs`, 15-min isotropic integration, Haurwitz GHI, 20 % diffuse split). Plus `sunriseSunset(\DateTimeImmutable $day): array{0: \DateTimeImmutable, 1: \DateTimeImmutable}` (local labels only).
- Constants: `STEP_SECONDS = 900`, `GSC_HAURWITZ = 1098`, `DIFFUSE_FRACTION = 0.20`, `EXTRA_HORIZON_MARGIN = 0.01`.
- Constructor: `float $lat, float $lon, float $tilt, int $azimuth` (bound from `$openWeatherLat/Lon`, `$solarForecastDeclination`, `$solarForecastAzimuth`); fall back to the home coordinates when lat/lon are 0 (same rule as `SolarForecastService::coordinates()`).
- Keep the geometry in a private `poaIrradiance(float $hourAngle)` helper so a test can probe single steps.

**Validation:** `symfony/tests/Service/Solar/SolarClearSkyModelTest.php` (**NEW**):
- 2026-06-21 vs 2026-12-21 at (48.937, 7.884, tilt 35, azimuth 0): the June value must be at least 3× the December value, June within `[6.0, 9.5]` kWh/m²/day, December within `[1.2, 2.6]` (regression anchors computed from the formula above — recompute them once by hand when writing the test, do not copy blindly);
- a day length in December ≈ 8.4 h ± 0.3 h and in June ≈ 16.0 h ± 0.3 h;
- panel orientation sanity: azimuth 90 (west) at 08:00 solar time gives ≈ 0 POA, at 16:00 gives > 0.

### Step 3 — `SolarForecastAdviceService` (new, orchestrator)

**Target:** **NEW FILE** `symfony/src/Service/Solar/SolarForecastAdviceService.php` (`final readonly`).

- Constructor: `DashboardFeedService $feeds`, `SolarDailyEnergy $energy`, `SolarClearSkyModel $clearSky`, `SolarStatRepository $solarStats`, `KeyValueRepository $keyValues`, `ChatMiddlewareClient $llm`, `LoggerInterface $logger`, `string $appTimezone`, `string $solarForecastKwp`, `int $horizonDays = 4`, `int $historyDays = 14`, `int $llmTimeoutSeconds = 300`.
- `public function update(): void` — full pipeline, never throws for expected degradation:
  1. `$now = new \DateTimeImmutable('now', new \DateTimeZone($this->appTimezone))`; forecast dates = `today … today + horizonDays − 1`.
  2. Weather: `$weather = $this->feeds->weather()`; `null` → `storeUnavailable('weather')` and return.
  3. kWp: same resolution as `SolarForecastService` (`SOLAR_FORECAST_KWP`, else `ceil(max/0.25)*0.25` with a 0.5 floor) — **extract** `configuredKwp()`/`estimateKwp()` into a small shared helper (**NEW FILE** `symfony/src/Service/Solar/SolarCapacityResolver.php`) and make `SolarForecastService` use it, so the two forecasts cannot disagree on the installation size. `minKwp = 0.5`, `kwpStep = 0.25` move there.
  4. History: `history = dailyTotals(today−historyDays, today−1)`, `yesterday = history[today−1] ?? null`, `lastYear = dailyTotals(today−365−7, today−365+7)` (skip the whole call when `today−365 < earliest sample`; the query is cheap and simply returns few days).
  5. Forecast days: for each date, `clearSkyKwhPerKwp`, clouds/pop per §4.4 item 5 (hourly when covered, else daily `clouds`), `PR_clear` per item 4, `baselineKwh`.
  6. LLM: `askFactors($forecastDays, $history, $lastYear, $prClear)` → `?array<string,float>` (null = rejected/unavailable) + `comment`. Prompt building in a private `buildMessages()` returning `[system, user]`, with the system string a `private const` (constant — KV cache).
  7. Assemble the payload of §4.3, rounding, clamping, `source`; `$this->keyValues->setValue(KeyValueKey::SolarForecastAdvice, $payload)`.
- `public function markUnavailable(string $reason): void` — price of idempotence: keep the same shape as `SolarForecastService::markUnavailable()` (`available:false`, `ts`, `source:'none'`, `error`), no overwrite loop if already unavailable.
- Rounding helper `roundKwh()` (1 decimal, `round($v, 1)`), factor helper `roundFactor()` (2 decimals).
- **Do not** call `KeyValueRepository::getValue()` inside the pipeline except in `markUnavailable()`; the payload is fully rebuilt each run (idempotent).

**Validation:** `symfony/tests/Service/Solar/SolarForecastAdviceServiceTest.php` (**NEW**) with `MockHttpClient` routing by URL (dashboard feed URL → OWM JSON fixture; middleware URL → LLM answer), mocked `SolarDailyEnergy`/`SolarStatRepository`/`KeyValueRepository` capturing writes:
- nominal: 4 forecast dates, LLM factors `{0.9, 1.1, 1.0, 1.2}` → `source:"llm"`, `kwh = round(baseline×factor,1)`, clamps applied, payload has `yesterday`, `history`, `lastYear`;
- factor `2.0` → `source:"baseline_llm_rejected"`, `available:true`, baseline numbers kept;
- LLM returns prose only → same as above, `llm.error` non-empty;
- middleware `503` (`MockResponse('', ['http_code'=>503])`) → `source:"baseline"`, `available:true`, no exception;
- weather `null` → `available:false`, `days` absent;
- `kwh` never exceeds `clearSkyKwh × 1.05`.

### Step 4 — Message, handler, routing, command

**Targets:**
- **NEW FILE** `symfony/src/Scheduler/Message/SolarForecastAdviceMessage.php` (empty class, same style as `SolarForecastMessage`).
- **NEW FILE** `symfony/src/Scheduler/Handler/SolarForecastAdviceHandler.php` (`#[AsMessageHandler]`, `final readonly`, `__invoke` → `update()`, no other logic).
- `symfony/config/packages/messenger.yaml`: routing `App\Scheduler\Message\SolarForecastAdviceMessage: async`.
- `symfony/src/Scheduler/ScheduleProvider.php`: hourly → `cron('30 4 * * *')` for `SolarForecastMessage` (update its comment), add `cron('45 4 * * *', new SolarForecastAdviceMessage())` and the `use` statement.
- **NEW FILE** `symfony/src/Command/SolarForecastAdviceCommand.php` — `app:solar:forecast:advice`, options `--dry-run` (compute and print the payload as JSON without writing the KeyValue) and `--show-prompt` (print both messages, no LLM call). Same style as `symfony/src/Command/SolarCommand.php`. It is the operator's tuning loop for the local model.
- `symfony/src/Enum/KeyValueKey.php`: add `case SolarForecastAdvice = 'solar_forecast_advice';` after `SolarForecast` (`:30`).

**Validation:** `php bin/console app:solar:forecast:advice --dry-run --show-prompt` in dev prints a plausible prompt (no secrets, no absolute paths of the host); `php bin/console debug:messenger` lists the new message on the `async` transport; `php bin/console debug:scheduler` shows the two daily triggers.

### Step 5 — HTTP surface

**Target:** `symfony/src/Controller/SolarController.php`.

- Add `#[Route('/forecast/advice', name: 'api_solar_forecast_advice', methods: ['GET'])]` returning `$keyValueRepository->getValue(KeyValueKey::SolarForecastAdvice) ?? []` — same firewall as the other `/api` read endpoints (`ROLE_VIEWER` via `security.yaml:46`), no new access rule.
- `symfony/src/Controller/DashboardController.php:139` — add `'solarForecastAdvice' => $this->keyValues->getValue(KeyValueKey::SolarForecastAdvice) ?? []` next to `solarForecast`.

**Validation:** **NEW** `symfony/tests/Controller/SolarForecastAdviceControllerTest.php` (pattern: `SolarStreamControllerTest` unauthenticated 401 + `ReadApiControllerTest` authenticated 200 with seeded `KeyValue`) — 401 without session, 200 + JSON shape with a viewer session.

### Step 6 — Widget

**Target:** `symfony/templates/dashboard/tablet.html.twig:57-67` (and check `status.html.twig` solar block for the same treatment; keep it minimal there if the forecast line is absent today).

- Keep `<strong>{{ solar.production }} W</strong>` **as the first `<strong>` of the widget** (the SSE handler depends on it).
- Replace the forecast paragraph with two independent lines, using **`<span>`s with data attributes** (never `<strong>`, or `renderSolar()` would overwrite them):
  ```twig
  <p class="widget-detail">
    <span data-solar-today>Prévision : {{ … }}</span>
  </p>
  <p class="widget-detail">
    <span data-solar-yesterday>Hier : {{ … }}</span>
  </p>
  ```
  Values from `solarForecastAdvice` when `available` and the date matches `today`/`yesterday` (`'now'|date('Y-m-d', 'Europe/Paris')` and `'-1 day'`), else from `solarForecast.daily` (Wh → divide by 1000) for today, else `—`. French formatting: `|number_format(1, ',', ' ')`, unit `kWh`.
- When `solarForecastAdvice.source` is not `llm`, append a discreet marker: `<span class="widget-detail-note">(modèle physique)</span>`; when both sources are missing, show nothing (current behaviour).

**Target:** `symfony/assets/dashboard.js` (near the solar SSE block, `:382-413`).
- Add `renderSolarAdvice(data)` updating **only** `[data-solar-today]` / `[data-solar-yesterday]` text (same wording/format as Twig, threshold `source !== 'llm'` → note). It must **not** call `setWidgetState`/`clearWidgetError('[data-widget="solar"]')`, because SSE owns the widget state and error line.
- Poll: a dedicated `const refreshSolarAdvice = async () => { … }` (fetch `/api/solar/forecast/advice`, `credentials:'same-origin'`, `renderSolarAdvice`, failures only `logClientFailure` + a silent keep-previous value), called once at startup and on `setInterval(refreshSolarAdvice, 15 * 60 * 1000)`, registered next to the other `refresh*` calls in the `if (tablet)` block (self-invoking pattern of `refreshThermor()`/`:668`). Do not reuse `refreshEndpoint()` — its widget error handling would fight the SSE stream.
- Do not change `solarBorderColor()`/`solarBorderDuration()`.

**Validation:** reload `/tablet` with dev data seeded in `solar_forecast_advice`: both lines appear with the right numbers/format; simulate the SSE push (a `/api/solar/measurements` POST) and check the `<strong>` still updates and the two spans are untouched; with `available:false` in the advice payload the today line falls back to the `forecast.solar` value.

### Step 7 — Tests, docs, contracts (after steps 1-6 are stable)

- PHPUnit: the four test files of steps 1, 2, 3, 5. Run each individually (never the full suite: CI owns it).
- Docs (**NEW FILE**) `docs/SOLAR_FORECAST.md`: pipeline diagram, the exact baseline formula (§4.4), the LLM contract (§4.5) and its failure modes, the payload schema (§4.3), tuning knobs, the 04:30/04:45 schedule, how to re-run manually, and the measured accuracy feedback loop (compare `days[].kwh` with `yesterday.kwh` the next morning). French.
- `docs/API_BACKEND.md`: add `GET /api/solar/forecast/advice` (auth, payload, units kWh) in the solar API section; amend the `GET /api/solar/forecast` entry to state it is now refreshed **once a day at 04:30** instead of hourly.
- `docs/PROMPT_CACHE.md`: add this consumer to the list (constant system prompt, variable tables at the end of the user message, one call per day).
- `AGENTS.md`: routing-table line for the solar forecast (`docs/SOLAR_FORECAST.md`, `Service/Solar/`, `KeyValueKey::SolarForecastAdvice`) and the new `app:solar:forecast:advice` command in the build/run section.
- Knowledge base (main agent only): `interfaces/dashboard--middleware-bridge--research-middleware--tunnel.md` — record the **second consumer** (daily solar advice, profile `local`, ≤2048 tokens, `level: null`, 300 s timeout, no `/context` dependency) and that it degrades to a physics baseline; `interfaces/dashboard--widgets--sse.md` — add `GET /api/solar/forecast/advice` among the widget data endpoints; registry entry `dashboard` if it lists interfaces; then `registry/validate.sh`.

## 6. Acceptance criteria and validation

### Ordered validation strategy

| # | Check | Command (dev, targeted) | Expected |
|---|---|---|---|
| 1 | Day-integration maths | `docker compose -f compose.yml exec php php bin/phpunit tests/Service/Solar/SolarDailyEnergyTest.php` | all green, 1.0 kWh ±0.02 on the constant-power case |
| 2 | Clear-sky model | `… bin/phpunit tests/Service/Solar/SolarClearSkyModelTest.php` | June/December anchors and day lengths within the ranges |
| 3 | Orchestrator | `… bin/phpunit tests/Service/Solar/SolarForecastAdviceServiceTest.php` | 6 scenarios of step 3 green |
| 4 | Route | `… bin/phpunit tests/Controller/SolarForecastAdviceControllerTest.php` | 401 anonymous / 200 viewer with payload |
| 5 | Scheduling | `… bin/console debug:scheduler` and `… bin/console debug:messenger` | two daily cron triggers; advice message on `async` |
| 6 | No regression on the old forecast | `… bin/phpunit tests/Service/SolarForecastServiceTest.php` | still green after extracting `SolarCapacityResolver` (`tests/Service/NotificationSourcesTest.php` and `ReadApiControllerTest.php` also touch solar data — rerun `ReadApiControllerTest`) |
| 7 | Manual end-to-end (dev, LLM reachable through a tunnel or skipped) | `… bin/console app:solar:forecast:advice --dry-run --show-prompt` then without `--dry-run` | prompt readable French, JSON factors validated, KeyValue written; with the middleware unreachable ⇒ `source:"baseline"` and exit code 0 |
| 8 | Widget | `/tablet` in dev with seeded data | today + yesterday lines, `X,Y kWh`, SSE still updates watts, no widget error state |
| 9 | E2E (CI or manual) | `docker compose -f compose.e2e.yml up -d` then Playwright `e2e/tests/screens.spec.js` | unchanged specs still pass; the solar widget still exposes `data-widget="solar"` |
| 10 | Prod-like sanity after the owner's deploy | `/api/solar/forecast/advice` from a viewer session; logs | payload with `source:"llm"` or a logged, explicit `baseline` reason; no error log spam |

### Functional criteria

- 4 forecast days, `yesterday` present when the day had samples, `history` ≥ 5 entries after 5 days of uptime.
- `source` reflects reality: `llm` only when every factor validated; `baseline_llm_rejected` when the local model answered garbage; `baseline` when it was unreachable.
- No LLM number can exceed the clear-sky ceiling; no negative kWh.
- With `SOLAR_PUSH_TOKEN` ingestion stopped, the pipeline still produces a forecast (baseline only, with a logged warning about missing history).

### Non-regressions to prove explicitly

- `KeyValueKey::SolarForecast` (Wh) payload shape unchanged; `/api/solar/forecast` unchanged; `forecast.solar` still updates, now daily.
- Live watts SSE unaffected (`[data-widget="solar"] strong` contract).
- `SolarForecastServiceTest` green after the `SolarCapacityResolver` extraction (same URLs, same rounding).

## 7. Risks, assumptions, and open questions

| Risk | Impact | Likelihood | Mitigation |
|---|---|---|---|
| Local ≤8B model returns unusable JSON | Forecast falls back to the baseline (still better than today's), feature looks "not intelligent" | Medium | strict validation, all-or-nothing rejection, `--show-prompt`/`--dry-run` tuning loop, 0.6–1.4 factor window keeps output in a narrow band; iterate the prompt with the operator on real logs |
| 300 s LLM call inside a worker | Slow job, possible messenger timeout | Low | routed on `async`; `--time-limit=3600` on that worker; single daily run at 04:45 |
| `solar_stat` timezone assumption wrong (UTC vs Paris) | Daily totals shifted by 1-2 h at the boundaries; yesterday slightly wrong | Medium | step 0 verification with a documented decision rule; a wrong-but-consistent zone only moves the dusk/dawn tails; the code keeps the zone in one constant |
| Row volume of `solar_stat` (millions of rows) | Slow 28-day range read, memory spike | Medium | index migration on `ts`, bounded windows (`MAX_RANGE_DAYS = 40`), streaming/iteration in PHP, one run per day |
| Weather API outage at 04:45 | No forecast for the day | Low | `available:false` + widget falls back to `forecast.solar`; a manual re-run command exists |
| `forecast.solar` free-quota change (daily is safer than hourly) | Fallback disappears | Low | the fallback is secondary; the LLM/baseline path does not depend on it |
| History too short for "same period last year" | The input is empty | Medium (data starts ≈ 2025-03) | prompt states it explicitly; payload carries `lastYear: []`; feature improves automatically with time |
| No historical cloud cover | `PR_clear` calibrated on observed/clear-sky ratios conflates weather and efficiency | Accepted | percentile (P80) instead of mean, so cloudy days don't drag the site efficiency down; a future daily weather archive would improve it (follow-up) |

### Assumptions (state them in the implementation report)

1. `solar_stat.ts` holds UTC wall-clock (verified in step 0; if Paris, flip one constant).
2. The collector keeps pushing every few seconds during daylight, so a 300 s gap cap is generous.
3. `research-middleware` is reachable from `dashboard-prod-php-1` (`RESEARCH_MIDDLEWARE_URL=http://172.17.0.1:8090`) — documented in the tunnel contract; the dev stack will usually **not** reach it, so dev runs exercise the baseline path.
4. `forecast.solar` is kept as a daily fallback (the operator asked to stop the hourly cadence, not to remove it). If it should disappear instead, delete `SolarForecastService`, `SolarForecastMessage`/`Handler`, `GET /api/solar/forecast`, `KeyValueKey::SolarForecast`, `SolarForecastServiceTest`, its scheduler line, its Twig fallback and its `docs/API_BACKEND.md` entry — a clean, separate follow-up, not part of this plan.
5. No secret is logged: only `model`, durations, boolean flags and short error reasons are stored.

### Open questions (non-blocking, defaults chosen)

- Exact wording of the widget lines: default `Prévision : X,Y kWh aujourd'hui` / `Hier : X,Y kWh` (French, existing style).
- LLM horizon: 4 days stored (today + 3), only today shown in the widget; extend later without touching the model.

## 8. Confidence and handoff

- **Confidence: Good.** The whole solar stack (service, scheduling, entity, controller, template, SSE) and the LLM plumbing (middleware client, token-budget invariant, prompt-cache rule, tunnel contract) were read directly. What lowers it to *Good* rather than *High*: no live DB inspection (volume, earliest sample, stored timezone) — hence step 0 as a gate — and the intrinsic uncertainty about the local model's JSON reliability, mitigated by strict validation and the baseline path.
- No application file, test, config or doc was modified; **only this plan file was created**. Implementation has not started.
- **Plan path:** `.vibe/plans/20261216-154300-llm-solar-forecast-plan.md` (absolute `/home/anthony/Workspace/dashboard/.vibe/plans/20261216-154300-llm-solar-forecast-plan.md`), written and read back in this session.
- **For the next agent:** read this plan first, confirm the worktree still matches §2 (branch, only the unrelated untracked plan), run step 0 before writing code, then follow steps 1→7 in order. Never deploy, never touch `main`'s remote, never run the full PHPUnit/E2E suite locally, and restart `messenger`+`scheduler` only in the dev compose stack. If step 0 contradicts an assumption (§7), stop and report instead of improvising.
- **Optional follow-ups (do not implement now):** midday re-run/adjustment; daily weather archive to calibrate on real cloud history; accuracy view comparing `days[].kwh` with observed; removal of `forecast.solar`; a `tests/Frontend` node test for the two render helpers.

## Revision — 2026-12-16 16:05 (hardening for a lower-capability implementer)

Decision: the English plan stays the design reference; execution is handed off to
`PLAN-FOR-QWEN.md` (repo root, French, 4 phases with stop gates), per the repo's
`.vibe/skills/plan-for-qwen` conventions.

Findings that changed the plan:

1. **Clear-sky anchors were wrong in §5 step 2.** A first computation paired a 15°
   hour-angle step with 900 s (4× under-count), a second paired it with 60 s over a
   15-second step (4× over-count). Recomputed at 1-minute steps (Δω = 0.25°, i.e.
   `hoursPerStep = stepDeg / 15`): `2026-06-21 → 8.08 kWh/m²/j` (GHI 8.75),
   `2026-12-21 → 3.48` (GHI 1.34), `2026-03-20 → 6.56`; day lengths 15.98 h / 8.02 h.
   These exact values, plus the invariant "tilt 0 ⇒ POA == GHI", are now the test
   anchors, because this single ratio is the only silent 4× error in the design.
2. **`PR_clear` switched from P80 to max** of the observed/clear-sky ratios, clamped
   `[0.35, 1.00]`, default 0.70 under 5 usable days. Rationale: with no historical
   cloud archive, a percentile over a cloudy fortnight under-states site efficiency and
   then double-penalises clouds; the max is the "best day ≈ clear day" proxy. The model
   is explicitly **not** absolute — its optimism (June 28 kWh vs ~24 observed, December
   12 vs ~6) is absorbed by this empirical ratio, which is why the plan no longer
   claims absolute accuracy from the physics alone.
3. **Test-DB approach resolved** (was an open choice in §5 step 1): copy
   `symfony/tests/Repository/NotificationSchemaTest.php` — boot the kernel, read the
   doctrine params, create a throwaway database, build `solar_stat` via `SchemaTool`.
   No shared test schema, no migration of the test DB.
4. **Entity mapping must declare the new index**, otherwise `doctrine:schema:validate` /
   `SchemaTool` drift appears: `#[ORM\Index(name: 'idx_solar_stat_ts', columns: ['ts'])]`
   in `SolarStat` (repo convention: lowercase index names, cf. `Unit.php:10`).
5. **Exact prompts** (system + user, French, verbatim) and **exact Twig/JS snippets** are
   now specified in the handoff plan; they were previously left to the implementer.
6. §7 assumption 1 (UTC storage) is unchanged but is now gated by an explicit SQL check
   with a decision rule, and §7 assumption 4 (keep `forecast.solar` as the daily
   fallback) is confirmed by the operator's answer.

No implementation file was modified in this revision.
