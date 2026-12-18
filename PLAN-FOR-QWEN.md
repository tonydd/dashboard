# Plan d'implémentation — Prévision solaire journalière assistée par le LLM local

> Plan de remise à un modèle d'implémentation (Qwen local ou équivalent).
> Exécuter les phases A → D dans cet ordre. Chaque phase a un point d'arrêt obligatoire.
> Ne jamais improviser une décision laissée ouverte : s'arrêter et signaler.

## 1. Objectif

Remplacer la prévision solaire actuelle (imprécise, appelée toutes les heures) par une prévision **quotidienne** calculée une fois par jour avant le lever du soleil, qui utilise :

1. la production des jours précédents (intégration de `solar_stat`) ;
2. la même période de l'année précédente ;
3. les prévisions météo déjà disponibles (OpenWeatherMap One Call 3.0) ;
4. le **LLM local uniquement** (llama.cpp derrière `research-middleware`, jamais Mistral).

Comportement final du widget `/tablet` (carte « Solaire ») :

- la puissance instantanée en W continue d'arriver par SSE, **inchangée** ;
- une ligne `Prévision : X,Y kWh aujourd'hui` alimentée par la nouvelle prévision ;
- une ligne `Hier : X,Y kWh` (production totale de la veille).

`forecast.solar` n'est plus appelé toutes les heures : il devient un repli **quotidien** (04:30).

Hors périmètre : courbe horaire de production, re-calcul en cours de journée, backfill historique, suppression de `forecast.solar`, toute dépendance Mistral/cloud, toute refonte de l'ingestion `solar_stat`.

## 2. État actuel

**Cheatsheet dev du repo : `QWEN.MD` (racine).** S'y référer pour la stack, les conventions et les commandes : ne pas les réexpliquer ici.

Faits vérifiés (chemins et lignes contrôlés pendant la planification) :

- `symfony/src/Service/SolarForecastService.php` : appel `https://api.forecast.solar/estimate/...`, stocke des **Wh** par jour dans `KeyValueKey::SolarForecast` (`:103`), kWp estimé par `ceil(maxProduction/1000/0.25)*0.25` (`:246-258`), coordonnées de repli `48.9374463 / 7.8842704` (`:36-39`, `:212-225`).
- `symfony/src/Scheduler/ScheduleProvider.php:55` : `RecurringMessage::cron('25 * * * *', new SolarForecastMessage())` (horaire, à passer en quotidien).
- `symfony/src/Entity/SolarStat.php` : `id`, `ts` (DATETIME), `production` (float, **W**). Aucun index sur `ts`.
- `symfony/src/Service/SolarService.php:205-227` `recordProduction()` : **les valeurs identiques consécutives sont fusionnées** (la ligne existante voit son `ts` avancé au lieu d'insérer un doublon). Une ligne signifie donc « cette valeur était encore courante à `ts` » → l'intégration correcte est un **intervalle arrière** `[ts_précédent, ts]`.
- `SolarService::isSolarProductionPeriod()` (`:186-215`) empêche toute écriture la nuit → trou nocturne entre le dernier point du soir et le premier du matin, à plafonner.
- `symfony/src/Service/DashboardFeedService.php:40` `weather(): ?array` : renvoie la charge utile One Call 3.0 brute (dont `current`, `hourly[]`, `daily[]`) ou `null` ; timeout 8 s.
- `symfony/src/Service/Chat/ChatMiddlewareClient.php:67` : `chat(array $messages, int $maxTokens = 2000, float $temperature = 0.3, ?string $level = null): string` ; `POST {RESEARCH_MIDDLEWARE_URL}/v1/chat/completions`, Bearer `RESEARCH_MIDDLEWARE_TOKEN` ; **timeout codé en dur** `TIMEOUT_SECONDS = 600` (`:20`) ; lève `App\Exception\ChatMiddlewareException` (`REASON_BUSY`, `REASON_UNAVAILABLE`, `REASON_ERROR`).
- Invariant middleware : le profil `local` impose son propre `max_tokens` (4096) et compte le raisonnement dedans → passer `maxTokens: 2048`, `level: null`.
- `symfony/src/Enum/KeyValueKey.php:30` `case SolarForecast = 'solar_forecast';` (Wh, ne pas modifier).
- `symfony/templates/dashboard/tablet.html.twig:57-67` carte solaire ; `symfony/assets/dashboard.js:382-413` `renderSolar()` réécrit `document.querySelector('[data-widget="solar"] strong')`.
- `symfony/src/Controller/DashboardController.php:139` injecte `solarForecast` dans les données des pages.
- `symfony/config/packages/security.yaml:46` `- { path: ^/api, roles: ROLE_VIEWER }`.
- `symfony/config/services.yaml:125-175` : `$appTimezone`, `$solarForecast*`, `$openWeather*`, `$researchMiddleware*` sont déjà dans le bloc `bind` → **aucune** déclaration de service supplémentaire n'est nécessaire (autowire).
- Motif de test avec base réelle : `symfony/tests/Repository/NotificationSchemaTest.php` (boot du kernel, base temporaire créée avec `DriverManager`, schéma via `SchemaTool`, `finally` qui supprime la base). **C'est le motif à copier**, ne pas en inventer un autre.

Hypothèses à confirmer avant la phase A (voir §4 phase A, étape 0) :

- `solar_stat.ts` est stocké en **UTC** (aucun `date.timezone` configuré dans `Docker/php/*`, `new \DateTime()` dans `SolarService`).
- La collecte a commencé vers mars 2025 → la « même période l'an dernier » existe pour la plupart des dates.

## 3. Fichiers concernés

À créer :

| Chemin | Rôle |
|---|---|
| `symfony/src/Service/Solar/SolarDailyEnergy.php` | `solar_stat` → kWh par jour (Paris) |
| `symfony/src/Service/Solar/SolarClearSkyModel.php` | modèle physique ciel clair, pur, sans I/O |
| `symfony/src/Service/Solar/SolarCapacityResolver.php` | résolution kWp (extrait de `SolarForecastService`) |
| `symfony/src/Service/Solar/SolarForecastAdviceService.php` | orchestration : météo → base → LLM → KeyValue |
| `symfony/src/Scheduler/Message/SolarForecastAdviceMessage.php` | message vide |
| `symfony/src/Scheduler/Handler/SolarForecastAdviceHandler.php` | handler Messenger |
| `symfony/src/Command/SolarForecastAdviceCommand.php` | `app:solar:forecast:advice` |
| `symfony/migrations/Version20261216094500.php` | index `idx_solar_stat_ts` |
| `symfony/tests/Service/Solar/SolarDailyEnergyTest.php` | test intégration |
| `symfony/tests/Service/Solar/SolarClearSkyModelTest.php` | test modèle physique |
| `symfony/tests/Service/Solar/SolarForecastAdviceServiceTest.php` | test orchestration |
| `symfony/tests/Controller/SolarForecastAdviceControllerTest.php` | test route |
| `docs/SOLAR_FORECAST.md` | documentation (français) |

À modifier :

| Chemin | Modification |
|---|---|
| `symfony/src/Enum/KeyValueKey.php` | ajouter `case SolarForecastAdvice = 'solar_forecast_advice';` |
| `symfony/src/Entity/SolarStat.php` | ajouter `#[ORM\Index(name: 'idx_solar_stat_ts', columns: ['ts'])]` |
| `symfony/src/Service/SolarForecastService.php` | utiliser `SolarCapacityResolver` (comportement identique) |
| `symfony/src/Service/Chat/ChatMiddlewareClient.php` | paramètre optionnel `?int $timeoutSeconds = null` sur `chat()` |
| `symfony/src/Scheduler/ScheduleProvider.php` | cron 04:30 pour la prévision existante, cron 04:45 pour la nouvelle |
| `symfony/config/packages/messenger.yaml` | routage du nouveau message vers `async` |
| `symfony/src/Controller/SolarController.php` | route `GET /api/solar/forecast/advice` |
| `symfony/src/Controller/DashboardController.php` | injecter `solarForecastAdvice` |
| `symfony/templates/dashboard/tablet.html.twig` | deux lignes `<span>` de détail |
| `symfony/assets/dashboard.js` | rafraîchissement des deux lignes (15 min) |
| `docs/API_BACKEND.md`, `docs/PROMPT_CACHE.md`, `AGENTS.md` | documentation |

## 4. Implémentation

### Phase A — Briques de calcul + tests

**Étape 0 — vérification préalable (à faire, résultat à recopier dans le rapport).**
Lancer la pile de dev (`docker compose up -d`), puis dans MySQL :

```sql
SELECT MIN(ts), MAX(ts), COUNT(*) FROM solar_stat;
SELECT DATE(ts) d, MAX(production) mx, MAX(ts) h FROM solar_stat GROUP BY d ORDER BY d DESC LIMIT 5;
SELECT NOW(), UTC_TIMESTAMP();
```

Règle de décision : le pic de production quotidien doit tomber vers **11-12 h** si `ts` est en UTC (12-13 h heure de Paris). Si le pic tombe sur 13-14 h, `ts` est en heure de Paris. Écrire la conclusion en constante commentée `STORAGE_TIMEZONE` dans `SolarDailyEnergy` et dans `docs/SOLAR_FORECAST.md`. Ne pas utiliser `CONVERT_TZ` avec un nom de fuseau (tables de fuseaux souvent absentes).

**Étape 1 — `symfony/src/Enum/KeyValueKey.php`.**
Ajouter après `SolarForecast` : `case SolarForecastAdvice = 'solar_forecast_advice';`.

**Étape 2 — index `ts`.**
Dans `symfony/src/Entity/SolarStat.php`, ajouter au-dessus de la classe (motif `Unit.php:10`) :
`#[ORM\Index(name: 'idx_solar_stat_ts', columns: ['ts'])]`
Créer `symfony/migrations/Version20261216094500.php` (imiter la structure d'une migration existante, `up()` : `CREATE INDEX idx_solar_stat_ts ON solar_stat (ts)`, `down()` : `DROP INDEX idx_solar_stat_ts ON solar_stat`).

**Étape 3 — `symfony/src/Service/Solar/SolarCapacityResolver.php` (à créer).**
`final readonly class` avec `__construct(SolarStatRepository $solarStats, string $solarForecastKwp)`, constantes `MIN_KWP = 0.5`, `KWP_STEP = 0.25`, méthode `resolve(): array{kwp: float, estimated: bool}` : si `SOLAR_FORECAST_KWP` > 0 → `[valeur, false]`, sinon `max(MIN_KWP, ceil((maxProduction/1000)/KWP_STEP)*KWP_STEP)` → `[valeur, true]`.
Puis dans `SolarForecastService` : supprimer `configuredKwp()`, `estimateKwp()`, `MIN_KWP`, `KWP_STEP` et utiliser ce resolver. **Ne changer ni l'URL appelée, ni les arrondis, ni la forme du payload** (`SolarForecastServiceTest` doit rester vert sans modification).

**Étape 4 — `symfony/src/Service/Solar/SolarDailyEnergy.php` (à créer).**
`final readonly class`, `__construct(Connection $connection, string $appTimezone)`.

- Constantes : `MAX_SAMPLE_INTERVAL_SECONDS = 300`, `MAX_RANGE_DAYS = 40`.
- `dailyTotals(\DateTimeImmutable $from, \DateTimeImmutable $to): array<string, float>` :
  1. Refuser (`InvalidArgumentException`) si `$to - $from > MAX_RANGE_DAYS`.
  2. `$startUtc = ($from)->setTime(0,0)` et `$endUtc = ($to)->modify('+1 day')->setTime(0,0)`, tous deux dans le fuseau de stockage (constante de l'étape 0), puis `format('Y-m-d H:i:s')`.
  3. Une seule requête DBAL : `SELECT ts, production FROM solar_stat WHERE ts >= ? AND ts < ? ORDER BY ts ASC`.
  4. Intégration en PHP (intervalle arrière) — pseudo-code **exact** :
     ```
     $energy = [];  $prev = null;
     foreach ($rows as $row) {
         $ts = new \DateTimeImmutable($row['ts'], $storageTz);   // UTC selon étape 0
         $w  = (float) $row['production'];
         if ($prev !== null) {
             $dt = $ts->getTimestamp() - $prev['ts']->getTimestamp();
             if ($dt > 0 && $dt <= MAX_SAMPLE_INTERVAL_SECONDS) {
                 $day = $prev['ts']->setTimezone($parisTz)->format('Y-m-d');
                 $energy[$day] = ($energy[$day] ?? 0.0) + $w * $dt / 3_600_000;  // W·s → kWh
             }
         }
         $prev = ['ts' => $ts, 'production' => $w];
     }
     ksort($energy); return array_map(fn($v) => round($v, 3), $energy);
     ```
  5. Les journées sans échantillon sont **absentes** du tableau (jamais 0).
- `observedDay(\DateTimeImmutable $day): ?float` : `dailyTotals($day, $day)[$day->format('Y-m-d')] ?? null`.

**Étape 5 — `symfony/src/Service/Solar/SolarClearSkyModel.php` (à créer).**
Pur, sans I/O. `__construct(float $lat, float $lon, float $tilt, int $azimuth)`. Méthode publique `clearSkyKwhPerKwp(\DateTimeImmutable $day): float` et `sunriseSunset(\DateTimeImmutable $day): array` (affichage seulement).
**Squelette de référence — respecter la correspondance pas d'angle / durée, c'est le seul piège réellement dangereux** (`$stepDeg` degrés d'angle horaire correspondent à `$stepDeg / 15` heures) :
```php
$rad = M_PI / 180;
$phi = $lat * $rad; $beta = $tilt * $rad; $gP = $azimuth * $rad;
$n = (int) $day->format('z') + 1;
$g = 2 * M_PI * ($n - 1) / 365;
$delta = 0.006918 - 0.399912*cos($g) + 0.070257*sin($g) - 0.006758*cos(2*$g)
       + 0.000907*sin(2*$g) - 0.002697*cos(3*$g) + 0.00148*sin(3*$g);
$ws = acos(max(-1.0, min(1.0, -tan($phi) * tan($delta))));   // radians
$nE = sin($beta) * sin($gP); $nN = -sin($beta) * cos($gP); $nU = cos($beta);
$steps = max(1, (int) round(($ws / $rad) * 2 / 0.25));       // pas de 0.25° = 1 min
$stepDeg = (($ws / $rad) * 2) / $steps;
$hoursPerStep = $stepDeg / 15;                               // 0.25° → 1/60 h
$poa = 0.0;
for ($i = 0; $i <= $steps; $i++) {
    $w = -$ws + $i * $stepDeg * $rad;                        // angle horaire (rad)
    $sE = -cos($delta) * sin($w);
    $sN = sin($delta) * cos($phi) - cos($delta) * sin($phi) * cos($w);
    $sU = sin($delta) * sin($phi) + cos($delta) * cos($phi) * cos($w);
    if ($sU <= 0.01) { continue; }
    $ghi = 1098 * $sU * exp(-0.057 / $sU);                   // ciel clair, Haurwitz (W/m²)
    $dni = (0.8 * $ghi) / $sU;
    $hd  = 0.2 * $ghi;
    $cosAoi = $sE*$nE + $sN*$nN + $sU*$nU;
    $poa += (($dni * max(0.0, $cosAoi)) + $hd * (1 + cos($beta)) / 2) * $hoursPerStep / 1000;
}
return round($poa, 3);                                       // kWh/m²/jour sur plan incliné
```
Valeurs de référence (lat 48.9374463, inclinaison 35°, azimut 0) obtenues avec ce code : `2026-06-21 → 8.08`, `2026-12-21 → 3.48`, `2026-03-20 → 6.56` kWh/m²/jour. Si le code produit des valeurs 4× plus grandes, la correspondance `$hoursPerStep` a été cassée. Le modèle n'est **pas** censé être absolu : son biais est absorbé par `PR_clear` (étape suivante).

**Étape 6 — tests de la phase A.**
`SolarClearSkyModelTest` : (a) invariant fort — `tilt = 0` doit donner exactement le GHI calculé (même boucle en sommant `$ghi`), écart < 0,5 % ; (b) les trois ancres ci-dessus à ±5 % ; (c) longueur du jour 15.98 h ± 0.05 (21/06) et 8.02 h ± 0.05 (21/12) ; (d) monotonie 15/01 < 20/03 < 21/06.
`SolarDailyEnergyTest` : copier le motif de `NotificationSchemaTest` (base temporaire + `SchemaTool` sur `SolarStat::class`), puis :
- 1000 W toutes les 5 min de 10:00 à 11:00 → `1.0` kWh (±0,02) ;
- fusion de doublons : 800 W à 10:00 puis 800 W à 10:30 → `0.4` kWh ;
- trou de 45 min → intervalle non compté ;
- 0 W le soir puis 0 W le lendemain matin → rien n'est compté la nuit ;
- `from`/`to` espacés de 41 jours → `InvalidArgumentException`.

Commandes (à lancer, résultats attendus « OK ») :
```
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarClearSkyModelTest'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarDailyEnergyTest'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastServiceTest'
```
**Point d'arrêt A** : les trois commandes doivent passer. Sinon corriger (max 2 tentatives par échec) puis s'arrêter et rapporter.

### Phase B — Service d'orchestration, message, commande

**Étape 7 — `ChatMiddlewareClient::chat()`** : ajouter un dernier paramètre `?int $timeoutSeconds = null` et l'utiliser ainsi : `'timeout' => $timeoutSeconds ?? self::TIMEOUT_SECONDS`. Ne rien changer d'autre ; `ChatOfficeCompletionsService` doit continuer de fonctionner sans modification.

**Étape 8 — `symfony/src/Service/Solar/SolarForecastAdviceService.php` (à créer).**
Dépendances injectées (autowire) : `DashboardFeedService $feeds`, `SolarDailyEnergy $energy`, `SolarClearSkyModel $clearSky`, `SolarCapacityResolver $capacity`, `KeyValueRepository $keyValues`, `ChatMiddlewareClient $llm`, `LoggerInterface $logger`, `string $appTimezone`.
Constantes : `HORIZON_DAYS = 4`, `HISTORY_DAYS = 14`, `LLM_TIMEOUT_SECONDS = 300`, `LLM_MAX_TOKENS = 2048`, `FACTOR_MIN = 0.6`, `FACTOR_MAX = 1.4`, `PR_CLEAR_DEFAULT = 0.70`, `PR_CLEAR_MIN = 0.35`, `PR_CLEAR_MAX = 1.00`, `CLOUD_ATTENUATION = 0.75`, `RAIN_ATTENUATION = 0.15`, `CEILING_RATIO = 1.05`.
`update(): void` — déroulé exact :
1. `$now` en fuseau `$appTimezone` ; dates prévues = aujourd'hui … aujourd'hui+3.
2. `$weather = $this->feeds->weather()` ; si `null` → `markUnavailable('weather')` puis `return`.
3. kWp via `$this->capacity->resolve()`.
4. `$history = $this->energy->dailyTotals(today-14, today-1)` ; `$yesterday = $this->energy->observedDay(today-1)` ; `$lastYear = $this->energy->dailyTotals(today-372, today-358)`.
5. `PR_clear` = **maximum** des ratios `observé / clearSky` des jours de `$history` ayant `clearSky ≥ 1.0`, borné `[PR_CLEAR_MIN, PR_CLEAR_MAX]` ; si moins de 5 jours exploitables → `PR_CLEAR_DEFAULT`.
6. Pour chaque date prévue : `clearSky` (modèle), `clouds` = moyenne des `hourly[].clouds` entre `daily[].sunrise` et `daily[].sunset` de ce jour si la fenêtre horaire couvre la journée, sinon `daily[].clouds/100` ; `pop` = `daily[].pop` (0..1) ; `baseline = clearSky * PR_clear * (1 - 0.75*clouds^3) * (1 - 0.15*pop)`.
7. LLM : construire les messages (étape 9), appeler `chat($messages, 2048, 0.1, null, 300)`. Analyser, valider, produire `factors` + `comment`. **Toute** exception → `factors = null`, `llm.ok = false`, `llm.error` = raison courte (jamais le message brut complet).
8. Payload final (voir schéma) puis `$keyValues->setValue(KeyValueKey::SolarForecastAdvice, $payload)`.
9. `kwh = round(baseline * factor, 1)` puis plafond `min($kwh, round(clearSky * CEILING_RATIO, 1))` et plancher `0.0`.
10. Validation LLM **tout-ou-rien** : chaque date attendue présente, valeur numérique dans `[0.6, 1.4]`. Une seule anomalie → `factors = null`, `source = 'baseline_llm_rejected'`, `llm.ok = false`.

Schéma du payload (unités kWh, clés exactes) :
```json
{"ts":"...","available":true,"source":"llm|baseline|baseline_llm_rejected","model":"local",
 "comment":"phrase en français","params":{"kwp":4.25,"tilt":35,"azimuth":0,"prClear":0.72,"historyDays":14},
 "days":[{"date":"2026-12-16","kwh":4.2,"baselineKwh":3.9,"clearSkyKwh":6.9,"clouds":0.72,"pop":0.35,"factor":1.08}],
 "yesterday":{"date":"2026-12-15","kwh":5.4,"clearSkyKwh":6.8},
 "history":[{"date":"2026-12-02","kwh":5.1,"clearSkyKwh":6.6}],
 "lastYear":[{"date":"2025-12-16","kwh":3.8,"clearSkyKwh":6.8}],
 "llm":{"attempted":true,"ok":true,"durationMs":42310,"error":null}}
```
Indisponible : `{"ts":"...","available":false,"source":"none","error":"weather"}` (ne pas réécrire si déjà indisponible).
Aucun secret, aucune URL, aucun token dans le payload. Le handler **ne lève pas** d'exception pour ces dégradations (le transport `async` retenterait un appel LLM de 5 minutes).

**Étape 9 — prompt (texte exact, en français).**
Message `system` **constant** (aucune valeur variable : règle de cache KV de `docs/PROMPT_CACHE.md`) :
```
Tu es un analyste de production photovoltaïque pour une installation résidentielle
située à 48,94 N / 7,88 E (4,25 kWc, inclinaison 35°, azimut 0 = plein sud).
On te donne une prévision de référence calculée par un modèle physique, puis
l'historique de production réelle et la météo prévue. Ta seule tâche est de
fournir un facteur de correction par jour, entre 0.6 et 1.4, à appliquer à la
prévision de référence. Un ciel couvert, de la pluie ou un ciel de neige
justifient un facteur plus bas ; un ciel clair et froid un facteur proche de 1.
Réponds uniquement avec un objet JSON, sans texte autour, sans balise de code.
```
Message `user` (variable, terminé par le contrat) :
```
Date du jour : {Y-m-d}
Jours à prévoir :
| date | référence kWh | ciel clair kWh | nuages % | pluie % |
14 derniers jours (production réelle) :
| date | observé kWh | ciel clair kWh | ratio |
Même période l'an dernier :
| date | observé kWh | ciel clair kWh |        (ou « aucune donnée »)
Format de réponse attendu, pour exactement les dates ci-dessus :
{"facteurs": {"YYYY-MM-DD": 1.05}, "commentaire": "une phrase en français"}
```
Analyse de la réponse : retirer les balises ``` éventuelles, extraire le premier objet `{...}`, `json_decode` ; `commentaire` tronqué à 300 caractères (ne jamais échouer pour ce champ).

**Étape 10 — message, handler, routage, commande.**
- `SolarForecastAdviceMessage` : classe vide (copie de `SolarForecastMessage`).
- `SolarForecastAdviceHandler` : `#[AsMessageHandler]`, `final readonly`, `__invoke` appelle `update()` et rien d'autre.
- `symfony/config/packages/messenger.yaml` (rubrique `routing`) : `App\Scheduler\Message\SolarForecastAdviceMessage: async`.
- `symfony/src/Command/SolarForecastAdviceCommand.php` : `#[AsCommand(name: 'app:solar:forecast:advice')]`, options `--dry-run` (calcule et affiche le JSON sans écrire dans KeyValue) et `--show-prompt` (affiche les deux messages, sans appel LLM). Style de `symfony/src/Command/SolarCommand.php`.

**Étape 11 — test de la phase B** (`SolarForecastAdviceServiceTest`, `MockHttpClient` routant selon l'URL : météo → JSON One Call minimal, middleware → réponse LLM). Cas obligatoires :
1. facteurs valides `{0.9, 1.1, 1.0, 1.2}` → `source = "llm"`, `kwh = round(baseline*factor,1)`, 4 jours ;
2. facteur `2.0` → `source = "baseline_llm_rejected"`, `available = true`, valeurs de base conservées ;
3. réponse LLM en prose → idem avec `llm.error` non vide ;
4. middleware `503` → `source = "baseline"`, `available = true`, aucune exception ;
5. météo `null` → `available = false`, pas de clé `days` ;
6. `kwh ≤ clearSky * 1.05` dans tous les cas.

```
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastAdviceServiceTest'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/console app:solar:forecast:advice --dry-run --show-prompt'
```
**Point d'arrêt B** : test vert + la commande affiche un prompt lisible (aucun secret).

### Phase C — Planification, route, widget

**Étape 12 — `ScheduleProvider.php`** : remplacer `RecurringMessage::cron('25 * * * *', new SolarForecastMessage())` par `RecurringMessage::cron('30 4 * * *', new SolarForecastMessage())` (mettre à jour le commentaire : repli quotidien), et ajouter `RecurringMessage::cron('45 4 * * *', new SolarForecastAdviceMessage())` avec son `use`.

**Étape 13 — `SolarController.php`** : nouvelle route
`#[Route('/forecast/advice', name: 'api_solar_forecast_advice', methods: ['GET'])]` renvoyant `$this->json($keyValueRepository->getValue(KeyValueKey::SolarForecastAdvice) ?? [])`.
`symfony/src/Controller/DashboardController.php` (ligne ~139) : ajouter `'solarForecastAdvice' => $this->keyValues->getValue(KeyValueKey::SolarForecastAdvice) ?? []`.
Test `SolarForecastAdviceControllerTest` : 401 sans session (motif `SolarStreamControllerTest::testStreamRequiresAuthentication`), 200 + clé `days` avec session viewer et KeyValue semé.

**Étape 14 — `tablet.html.twig`** (remplacer le bloc `{% if solarForecast ... %}` des lignes 60-66). Contraintes : **le premier `<strong>` de la carte reste la puissance en W** (le SSE réécrit ce nœud) ; les deux nouvelles valeurs sont des `<span>` avec attributs de données :
```twig
{% set paris = 'Europe/Paris' %}
{% set today = 'now'|date('Y-m-d', paris) %}
{% set yesterday = 'now'|date_modify('-1 day')|date('Y-m-d', paris) %}
{% set advice = solarForecastAdvice|default({}) %}
<p class="widget-detail"><span data-solar-today>{% if advice.available|default(false) and advice.days is defined %}{% for day in advice.days %}{% if day.date == today %}Prévision : {{ day.kwh|number_format(1, ',') }} kWh aujourd'hui{% endif %}{% endfor %}{% elseif solarForecast.daily[today] is defined %}Prévision : {{ (solarForecast.daily[today] / 1000)|number_format(1, ',') }} kWh aujourd'hui{% else %}—{% endif %}</span></p>
<p class="widget-detail"><span data-solar-yesterday>{% if advice.yesterday is defined and advice.yesterday.date == yesterday %}Hier : {{ advice.yesterday.kwh|number_format(1, ',') }} kWh{% else %}Hier : —{% endif %}</span></p>
```
(Ajouter, si `advice.source` est défini et différent de `llm`, une mention discrète `(modèle physique)` en fin de première ligne.)

**Étape 15 — `dashboard.js`** : à côté du bloc SSE solaire, une fonction locale
`renderSolarAdvice(data)` qui écrit **uniquement** le `textContent` de `[data-solar-today]` et `[data-solar-yesterday]` (même libellé que Twig, `kWh` avec `toFixed(1).replace('.', ',')`), et une fonction `refreshSolarAdvice()` qui `fetch('/api/solar/forecast/advice', { credentials: 'same-origin' })`, appelle `renderSolarAdvice`, et en cas d'échec **se contente de `logClientFailure(...)` en conservant la valeur affichée**. Appel immédiat puis `setInterval(refreshSolarAdvice, 15 * 60 * 1000)`. **Interdits** : toucher `setWidgetState`, `setWidgetError('[data-widget="solar"]')`, `solarBorderColor`, `renderSolar`, ou réutiliser `refreshEndpoint()`.

**Étape 16 — vérifications**
```
docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastAdviceControllerTest'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/console lint:twig && php bin/console lint:container'
docker compose run --rm php sh -c 'cd /var/www/html && php bin/console debug:scheduler'
```
Attendu : test vert, lint sans erreur, deux déclencheurs quotidiens (04:30 et 04:45). Puis contrôle manuel de `/tablet` avec des données semées (les deux lignes s'affichent, la puissance en W continue de vivre).
**Point d'arrêt C** avant la documentation.

### Phase D — Documentation

**Étape 17 — `docs/SOLAR_FORECAST.md`** (français) : schéma du flux, formules du modèle de base (avec les ancres de l'étape 5 et l'avertissement « modèle non absolu, biais absorbé par PR_clear »), contrat LLM et modes de dégradation, schéma du payload, planification 04:30/04:45, commande de relance manuelle, fuseau retenu (résultat de l'étape 0).
**Étape 18** — `docs/API_BACKEND.md` : ajouter `GET /api/solar/forecast/advice` (session viewer, unités kWh, payload) et préciser que `GET /api/solar/forecast` n'est plus rafraîchi qu'**une fois par jour à 04:30**. `docs/PROMPT_CACHE.md` : ajouter ce consommateur (system constant, données variables en fin de message user, un appel par jour). `AGENTS.md` : ligne de routage vers `docs/SOLAR_FORECAST.md` + mention de la commande.

## 5. Règles et contraintes

- Tout état applicatif passe par `KeyValue` + `App\Enum\KeyValueKey` : **aucune nouvelle table** (l'index sur `solar_stat` est le seul changement de schéma).
- Textes visibles, commentaires et documentation en **français** ; identifiants, clés et code en anglais.
- **Ne jamais** afficher, logger ou committer un secret : ni `RESEARCH_MIDDLEWARE_TOKEN`, ni `SOLAR_PUSH_TOKEN`, ni aucune valeur de `symfony/.env`. Les payloads LLM ne contiennent ni URL ni token.
- Le `system` prompt du LLM doit rester **constant** (aucune date, aucun chiffre variable) : tout ce qui varie va dans le message `user`, à la fin.
- Ne pas modifier le contrat SSE de la carte solaire : le premier `<strong>` de `[data-widget="solar"]` reste la puissance en W.
- Ne pas changer la forme du payload `KeyValueKey::SolarForecast` (Wh) ni l'URL `forecast.solar`.
- Aucun linter n'est configuré dans ce repo (pas de php-cs-fixer, phpstan, eslint) : ne pas en ajouter.
- **Interdits absolus** : `git reset --hard`, `git clean -fd`, `git checkout -- <fichier>`, `git restore <fichier>`, `git stash drop/clear`, `git push --force`, `rm` sur un fichier du dépôt. En cas d'édition ratée : refaire un `edit`, ou s'arrêter et signaler l'erreur exacte. Jamais de « reset pour repartir propre ».
- **Interdits** aussi : déployer, toucher `scripts/deploy-prod.sh`, se connecter à un serveur, redémarrer les workers de prod, lancer la suite PHPUnit complète ou les tests E2E.
- Un fichier à la fois : terminer et tester une étape avant d'ouvrir la suivante.

## 6. Tests et validation

Toujours ciblé, jamais la suite complète (la CI s'en charge). Depuis la racine du repo ; si `symfony/.env` manque : `cp symfony/.env.example symfony/.env` ; si `symfony/vendor/` manque : `docker compose run --rm php composer install --no-interaction`.

| Étape | Commande | Attendu |
|---|---|---|
| A | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarClearSkyModelTest'` | OK (invariant tilt 0, 3 ancres ±5 %, longueurs de jour) |
| A | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarDailyEnergyTest'` | OK (5 cas de l'étape 6) |
| A | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastServiceTest'` | OK sans modification du test |
| B | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastAdviceServiceTest'` | OK (6 cas de l'étape 11) |
| B | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/console app:solar:forecast:advice --dry-run --show-prompt'` | prompt lisible, JSON valide, aucun secret |
| C | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/phpunit --filter SolarForecastAdviceControllerTest'` | OK (401 anonyme, 200 viewer) |
| C | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/console lint:twig && php bin/console lint:container'` | aucune erreur |
| C | `docker compose run --rm php sh -c 'cd /var/www/html && php bin/console debug:scheduler'` | `SolarForecastMessage` à 04:30, `SolarForecastAdviceMessage` à 04:45 |

Si un test touche réellement la base partagée et échoue faute de schéma :
`docker compose run --rm php sh -c 'cd /var/www/html && php bin/console doctrine:database:create --if-not-exists --env=test && php bin/console doctrine:migrations:migrate --no-interaction --env=test'`.
(`SolarDailyEnergyTest` suit le motif `NotificationSchemaTest` : base temporaire jetable, donc pas besoin de migrer la base de test.)

## 7. Critères d'acceptation

1. `GET /api/solar/forecast/advice` renvoie 401 sans session, 200 + `days` (4 entrées) avec session viewer.
2. Un payload stocké contient `yesterday` quand la veille a des échantillons, et `history` avec au moins 5 entrées après 5 jours de fonctionnement.
3. `source` reflète la réalité : `llm` seulement si **tous** les facteurs sont valides ; `baseline_llm_rejected` si le LLM répond hors bornes ou en prose ; `baseline` s'il est injoignable.
4. Aucune valeur `kwh` négative ni supérieure à `clearSky * 1.05` dans les tests.
5. Le widget affiche `Prévision : X,Y kWh aujourd'hui` et `Hier : X,Y kWh` avec virgule décimale, la puissance en W continuant d'être poussée par SSE.
6. `debug:scheduler` ne montre plus aucun déclenchement horaire pour la prévision solaire.
7. `SolarForecastServiceTest` passe **sans** avoir été modifié après l'extraction de `SolarCapacityResolver`.
8. `git status --porcelain` ne liste que les fichiers des tableaux de la section 3.

## 8. Points de vigilance

- **Correspondance angle/durée** dans le modèle ciel clair : `$stepDeg` degrés d'angle horaire = `$stepDeg / 15` heures. Seul piège qui produit des chiffres 4× faux sans erreur visible — l'invariant « tilt 0 == GHI » et les ancres ±5 % le détectent.
- **Fuseau de `solar_stat`** : si l'étape 0 montre que `ts` est en heure de Paris et non UTC, ne changer **que** la constante `STORAGE_TIMEZONE` ; ne pas toucher au reste du calcul.
- **Intervalle arrière obligatoire** : sommer `production × dt` par jour renverrait des totaux faux (la fusion des doublons déplace le `ts` vers l'avant).
- **`PR_clear`** : maximum des ratios, borné `[0.35, 1.00]`, défaut `0.70` sous 5 jours exploitables. Un `PR_clear` calculé sur une période entièrement nuageuse sous-estimera la prévision : le noter dans la doc, ne pas « corriger » empiriquement dans le code.
- **Handler `async`** : un appel LLM de 300 s dans le worker `scheduler` (séquentiel, triggers ancrés à l'horloge) ferait sauter des ticks d'autres tâches — le routage vers `async` n'est pas optionnel.
- **Validation tout-ou-rien** : ne jamais moyenner, corriger ou clamper un facteur hors bornes en silence.
- **Ne jamais** faire retenter le handler par Messenger sur une indisponibilité LLM (déjà dégradé proprement).
- La collecte peut être muette (collecteur arrêté) : la prévision doit quand même être produite (`baseline`), avec un log d'avertissement sur l'historique manquant.

## 9. Auto-contrôle

1. Après **chaque** étape : relire le fichier écrit (ou `git diff -- <fichier>`) et confronter ligne à ligne au texte de la section 4. Vérifier les noms réels (`KeyValueKey::SolarForecastAdvice`, `App\Exception\ChatMiddlewareException`, `DashboardFeedService::weather()`) — ne rien supposer.
2. En cas d'échec de test : lire le message d'erreur **complet** avant de corriger, maximum 2 tentatives par échec, puis s'arrêter et rapporter l'erreur exacte.
3. Avant de conclure une phase : relancer **toutes** les commandes de la section 6 pour cette phase, même celles déjà passées, et vérifier `git status --porcelain` (aucun fichier hors périmètre).
4. Cocher les 8 critères de la section 7 un par un ; un critère non vérifiable = phase non terminée, à déclarer comme telle avec la raison.
5. Terminer chaque phase par un court rapport : fichiers créés/modifiés, commandes exécutées avec leur résultat, critères remplis, points restants. Ne jamais écrire qu'un test passe sans avoir la sortie correspondante.
