# Plan — Suppression des plages horaires en dur de la collecte solaire

- **Date :** 2026-12-20 20:10 (UTC+1)
- **Project root :** `/home/anthony/Workspace/dashboard`
- **Branche :** `main`
- **Statut :** Draft — awaiting user approval

## 1. Objective and scope

Remove the hardcoded sunrise/sunset time table (`SUNRISE_SUNSET_PER_MONTH`) and the
`isSolarProductionPeriod()` gate from the solar collection pipeline. The local
`solar-collector` on home-server already polls the Tuya SP800 inverter directly in LAN
every 2 s, 24/7 (registry `solar-collector`, `architecture/collecteur-solaire.md`), so
the dashboard no longer needs a clock-based window to decide whether to record.

Requested recording behavior (operator decision):

- **Evening:** recording of `solar_stat` history stops at the first `0` W reading.
- **Night:** `0` W readings update only the *current* value (key `solar`), never insert
  `solar_stat` rows — no useless night zeros in the history.
- **Morning:** recording resumes at the first value `> 0` W.

### Non-goals

- No change to the `solar-collector` repo (separate repository, manual deploy on
  home-server). Dashboard-side filtering achieves the requested `solar_stat` behavior;
  the collector keeps pushing `0` W every ~60 s at night, which the dashboard absorbs.
- No astronomical sunrise/sunset computation, no new dependencies.
- No change to the payload format of `POST /api/solar/measurements` (contract preserved).
- No deployment, no commit (manual deploy by the owner, per repo AGENTS.md).

### Acceptance criteria

1. `SUNRISE_SUNSET_PER_MONTH` and `isSolarProductionPeriod()` no longer exist anywhere.
2. `POST /api/solar/measurements` with `ac_power > 0` → `solar_stat` row + current key
   updated, `202 {"status":"recorded"}`.
3. `POST /api/solar/measurements` with `ac_power <= 0` → current key updated
   (`production: 0`), **no** `solar_stat` row, `202 {"status":"current"}`.
4. `available=false` → `markUnavailable()`, `202 {"status":"unavailable"}` (unchanged).
5. The `ignored_outside_production_period` response disappears.
6. Cloud fallback (`SolarService::update()`) applies the same `> 0` rule.
7. `GET /api/solar` and SSE `/api/solar/stream` shapes unchanged (three forms tolerated).

## 2. Repository context and state

- Symfony 7 / PHP 8.4 app in `symfony/`; targeted tests via
  `docker compose -f compose.yml exec php php bin/phpunit <path>` (full suite = CI only).
- Worktree: only pre-existing user deletions of old `.vibe/plans/*.md` files (user-owned,
  do not touch). No modified source files.
- Inspected: `symfony/src/Service/SolarService.php` (full), `symfony/src/Controller/SolarController.php`
  (full), `symfony/src/Service/Solar/SolarDailyEnergy.php` (header), `symfony/src/Entity/SolarStat.php`,
  `symfony/src/Scheduler/ScheduleProvider.php`, `docs/API_BACKEND.md` (solar section),
  `architecture/collecteur-solaire.md`, `interfaces/collectors--dashboard--http-push-tunnel.md`,
  `registry/components.yaml` (entries `dashboard`, `solar-collector`, `mosquitto`, `ha-collector`).
- Not inspected: `solar-collector` repo (out of scope, separate repo).

## 3. Existing implementation (verified facts)

- `SolarService::update()` (`symfony/src/Service/SolarService.php:35-38`) returns early
  with a warning when `isSolarProductionPeriod()` is false — no Tuya Cloud API call
  outside the window. Cloud polling is scheduled every 60 s (`ScheduleProvider.php:66`)
  but disabled in prod via `SOLAR_CLOUD_ENABLED=false`.
- `SUNRISE_SUNSET_PER_MONTH` (`SolarService.php:173-186`): static per-month
  sunrise/sunset hour+minute table. `isSolarProductionPeriod()` (`SolarService.php:234-254`)
  compares server wall-clock against it.
- `SolarController::recordMeasurement()` (`symfony/src/Controller/SolarController.php:118-127`):
  outside the window → `recordCurrentProduction()` + `202 "current"` when
  `available=true`, else `200 "ignored_outside_production_period"`. Inside →
  `recordProduction()` + `202 "recorded"`.
- `recordProduction()` (`SolarService.php:193-211`): merges identical consecutive values
  (advances `ts` of the last row instead of inserting a duplicate), writes `solar_stat`,
  then rewrites the current value under `KeyValueKey::Solar`
  (`SolarStat::currentValueKey()` = `KeyValueKey::Solar`, `SolarStat.php:54-57`).
- `recordCurrentProduction()` (`SolarService.php:213-219`): writes
  `{ts, production: 0}` to `KeyValueKey::Solar`. **Observed bug:** it ignores its
  `$production` argument and hardcodes `0`.
- `markUnavailable()` (`SolarService.php:221-231`): writes `{ts, production: null, available: false}`.
- `SolarDailyEnergy` (`symfony/src/Service/Solar/SolarDailyEnergy.php:11-16`): interval-back
  integration; intervals > `MAX_SAMPLE_INTERVAL_SECONDS` (1800 s) are ignored — the doc
  comment explicitly says the night hole is "laissé par isSolarProductionPeriod()".
- Docs describing the window: `docs/API_BACKEND.md` (~l.1196-1231, ~l.1371-1412),
  `architecture/collecteur-solaire.md` ("l'historique `solar_stat` reste limité à cette
  fenêtre").
- No existing test covers `SolarService::recordProduction` / `recordMeasurement` /
  `SolarController::recordMeasurement`. Existing solar tests:
  `tests/Service/Solar/SolarDailyEnergyTest.php`, `tests/Controller/SolarStreamControllerTest.php`,
  forecast-related tests.

## 4. Recommended technical design

Centralize the zero-filter in a new `SolarService::recordMeasurement(float $acPower): string`
so both the push endpoint and the cloud fallback share one rule:

```php
/** Records a power measurement (W, AC output).
 *  > 0 W: solar_stat history row + current value ("recorded").
 *  <= 0 W: current value only, no history row — night standby ("current"). */
public function recordMeasurement(float $acPower): string
{
    if ($acPower > 0) {
        $this->recordProduction($acPower);
        return 'recorded';
    }
    $this->recordCurrentProduction($acPower);
    return 'current';
}
```

- `recordProduction()` and `recordCurrentProduction()` stay public and unchanged in
  signature; `recordCurrentProduction()` is fixed to use its `$production` argument
  instead of the hardcoded `0` (bug fix, required for honesty of the new call site).
- `SolarController::recordMeasurement()` replaces the whole window block with a single
  call: `$status = $this->solarService->recordMeasurement((float) $payload['ac_power']);`
  then `202 {"status": $status}`. The `available` handling order is preserved
  (`available=false` → `markUnavailable()` before any `ac_power` processing).
- `SolarService::update()` (cloud fallback): remove the `isSolarProductionPeriod()` guard
  and its warning log; replace `$this->recordProduction($production)` with
  `$this->recordMeasurement($production)` so the cloud path also skips night zeros.
- Delete `SUNRISE_SUNSET_PER_MONTH` and `isSolarProductionPeriod()` entirely.

### Why dashboard-side filtering (not collector-side)

The operator's observable requirement is about `solar_stat` history (no night zeros,
stop at first 0 in the evening, resume at first > 0 in the morning). Filtering in the
dashboard achieves exactly that with a single-repo change. Changing the collector would
require the separate `solar-collector` repo plus a manual deploy on home-server — out of
scope. The collector's night `0` W pushes are harmless: they only rewrite the current key.

### Integration impact (accepted, identical to today's window behavior)

With no night rows, `solar_stat` has a night hole again. `SolarDailyEnergy`'s 1800 s guard
ignores the long interval between the last evening `> 0` row and the first morning `> 0`
row (conservative undercount — "mieux vaut sous-compter que inventer"). This is exactly
the situation today with the clock window, so no regression. Only the doc comment of
`SolarDailyEnergy` must be reworded (the hole is now left by the zero-filter, not by a
clock window).

## 5. Ordered implementation steps

1. **`symfony/src/Service/SolarService.php`**
   - Delete `SUNRISE_SUNSET_PER_MONTH` (l.173-186) and `isSolarProductionPeriod()` (l.234-254).
   - Add `recordMeasurement(float $acPower): string` (pseudocode in §4), placed next to
     `recordProduction()`.
   - Fix `recordCurrentProduction()` to write `'production' => $production` instead of `0`.
   - In `update()`: remove the `isSolarProductionPeriod()` guard (l.35-38) and route the
     recorded production through `$this->recordMeasurement($production)`.
   - Validate: `php -l` on the file; new unit test (step 4).

2. **`symfony/src/Controller/SolarController.php`**
   - In `recordMeasurement()`, delete the `isSolarProductionPeriod()` block (l.118-127);
     replace with the single `recordMeasurement()` service call returning the status
     string; respond `202 {"status": <status>}`.
   - `available=false` → `markUnavailable()` branch and all 400/401/503 error branches
     stay byte-identical.
   - Validate: targeted controller behavior covered by step 4 test at service level;
     manual `curl` check optional post-deploy.

3. **`symfony/src/Service/Solar/SolarDailyEnergy.php`**
   - Update the doc comment (l.11-16): night holes are now left by the `> 0` W filter in
     `SolarService::recordMeasurement()`, not by a clock window. No code change.

4. **NEW FILE `symfony/tests/Service/SolarServiceTest.php`**
   - Test `recordMeasurement(452.5)` → `SolarStat` persisted (or last row `ts` advanced on
     duplicate), current key rewritten, returns `'recorded'`.
   - Test `recordMeasurement(0.0)` → **no** `SolarStat` persist, current key rewritten with
     `production: 0`, returns `'current'`. Same for a negative value.
   - Test `recordCurrentProduction(12.5)` writes `production: 12.5` (argument honored).
   - Mock `SolarStatRepository`, `EntityManagerInterface`, `KeyValueRepository`,
     `SerializerInterface`, `Filesystem`, `LoggerInterface`, `CacheInterface` following
     existing test patterns in `tests/Service/`.

5. **Documentation updates (repo maintenance rule: change A → update B)**
   - `docs/API_BACKEND.md`:
     - `POST /api/solar/measurements` response table: remove the
       `ignored_outside_production_period` row; reword `"recorded"` = `ac_power > 0`
       (history + current key) and `"current"` = `ac_power <= 0` (current key only, no
       history row).
     - "Notes Android" of that section: replace the hardcoded-monthly-table sentence with
       the `> 0` W recording rule.
     - `GET /api/solar` section (~l.1208, ~l.1231): reword "fenêtre de production /
       fenêtre solaire" references.
   - `architecture/collecteur-solaire.md`: replace the bullet "Le dashboard reçoit les
     mesures courantes même hors de la fenêtre solaire, mais l'historique `solar_stat`
     reste limité à cette fenêtre" with the new rule (current value updated on every
     valid measurement; `solar_stat` history records only `> 0` W — stops at the first
     `0` W in the evening, resumes at the first `> 0` W in the morning).
   - `interfaces/collectors--dashboard--http-push-tunnel.md`: payload format unchanged;
     verify whether the response-status change warrants a note (contract points to the
     controller as payload reference — likely no edit needed, flag at sync-docs).
   - Run `snip -- bash ~/Workspace/architecture/registry/validate.sh` (must print
     `RESULT: PASS`) after doc/registry touch-ups.

## 6. Acceptance criteria and validation

Ordered validation strategy (to run after approval, targeted only — full suite = CI):

1. `docker compose -f compose.yml exec php php bin/phpunit tests/Service/SolarServiceTest.php`
   → new tests green.
2. `docker compose -f compose.yml exec php php bin/phpunit tests/Service/Solar/ tests/Controller/SolarStreamControllerTest.php`
   → existing solar tests green (no regression).
3. Behavioral check (dev, optional but decisive): push payloads to
   `POST /api/solar/measurements` with the dev `SOLAR_PUSH_TOKEN`:
   - `{"available":true,"ac_power":450}` → `202 recorded`, `solar_stat` row created;
   - `{"available":true,"ac_power":0}` → `202 current`, **no** new `solar_stat` row,
     `GET /api/solar` returns `production: 0`;
   - `{"available":false}` → `202 unavailable`.
4. `grep -rn "isSolarProductionPeriod\|SUNRISE_SUNSET_PER_MONTH" symfony/src` → no match.
5. `snip -- bash ~/Workspace/architecture/registry/validate.sh` → `RESULT: PASS`.

## 7. Risks, assumptions, and open questions

- **Risk (low):** first morning `> 0` row covers a long back-interval that
  `SolarDailyEnergy` ignores (> 1800 s) — conservative undercount of early-morning
  energy, identical to today's window behavior. Mitigation: none needed; accepted.
- **Risk (low):** `recordCurrentProduction()` bug fix changes written value for negative
  inputs (previously always `0`). No caller passes negatives today; new call site only
  passes `<= 0`. Acceptable.
- **Assumption:** the inverter reports `0` W (not `available=false`) at night. If it
  reports unavailable instead, the widget shows "Indisponible" at night — same as today
  outside the window. Either way the `solar_stat` rule holds.
- **Assumption:** dashboard-side filtering is sufficient; the collector is not modified
  (separate repo, manual server deploy). If the operator wants the collector itself to
  stop pushing at night, that is a follow-up in `~/Workspace/solar-collector`.
- **Open question:** none blocking. Default chosen: single `202` response with status
  `recorded`/`current`; the `200 ignored_outside_production_period` case disappears.

## 8. Confidence and handoff

**Good** — all touched files and call sites were read in full; the design is a small,
localized refactor with one new test file. No external dependencies involved. The only
unverified runtime behavior is the inverter's night payload shape (`0` W vs
`available=false`), which does not affect the planned logic.

Plan path: `.vibe/plans/20261220-201055-suppression-plages-horaires-solaire-plan.md`
(`/home/anthony/Workspace/dashboard/.vibe/plans/20261220-201055-suppression-plages-horaires-solaire-plan.md`).
Saved and verified. No implementation files were changed; implementation has not started.

Next agent: read this plan first, verify the repository has not materially changed since
planning (`git status`, re-read the touched hunks), then follow the steps in order. Do not
invent missing decisions; stop and report if a stated blocker or material mismatch is found.
